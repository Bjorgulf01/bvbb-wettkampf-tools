"""
Automatischer Rauchtest der Oberfläche (Task 11) mit Playwright in Chromium, Firefox und WebKit.
Nur Entwicklungswerkzeug, läuft gegen die lokale Vorschau mit erfundenen Daten. Ablauf: tools/ui-smoke/README.md.

Der erste Browser importiert testdata/Testkaderliste_fiktiv.xlsx; die anderen sehen danach dieselbe
Datenbank (Vorschau zeigt 0 neu, 59 vorhanden). Ergebnis: eine Zeile je Prüfung, Exit-Code 1 bei Fehlern.
"""
import os
import re
import sys
import zipfile
import datetime
import zoneinfo

from playwright.sync_api import sync_playwright, expect

BASE = os.environ.get("BASE_URL", "http://web:8080")
ROSTER = os.environ.get("ROSTER_FILE", "/app/testdata/Testkaderliste_fiktiv.xlsx")
OUT = os.environ.get("OUT_DIR", "/tmp/ui-smoke")
HOST = re.match(r"https?://[^/]+", BASE).group(0)
CONTACT_KEYS = ["email1", "email2", "phone_player", "phone_mother", "phone_father", "school", "school_contact",
                "sportmed_note", "antidoping_note", "trainer_info", "birth_date", "shirt_size"]

failures = []


def berlin_today():
    """Heutiges Datum in deutscher Zeit wie im Browser (timezone_id Europe/Berlin), auch kurz nach Mitternacht UTC."""
    return datetime.datetime.now(zoneinfo.ZoneInfo("Europe/Berlin")).date()


def check(name, cond, detail=""):
    print(("PASS  " if cond else "FAIL  ") + name + ("" if cond else f"  ({detail})"))
    if not cond:
        failures.append(name)


class Session:
    """Eigener Browser-Kontext je Person (eigene Cookies), sammelt Konsolenfehler und fremde Anfragen."""

    def __init__(self, browser, bname, person_name):
        self.ctx = browser.new_context(accept_downloads=True, locale="de-DE", timezone_id="Europe/Berlin")
        self.page = self.ctx.new_page()
        self.errors = []
        self.foreign = []
        self.bname = bname
        # Erwartete Fehlerantworten (401 vor der Anmeldung, absichtlich ausgelöste 404, 409 und 422) meldet der
        # Browser als „Failed to load resource“; alles andere (Skriptfehler, CSP-Verstöße) zählt.
        expected = re.compile(r"Failed to load resource: the server responded with a status of (401|404|409|422)\b")
        self.page.on("console", lambda m: self.errors.append(m.text) if m.type == "error" and not expected.search(m.text) else None)
        self.page.on("pageerror", lambda e: self.errors.append(str(e)))
        self.page.on("request", lambda r: self.foreign.append(r.url) if not r.url.startswith(HOST) and not r.url.startswith("blob:") and not r.url.startswith("data:") else None)
        self.page.goto(BASE + "/")
        self.page.get_by_role("button", name=re.compile(re.escape(person_name))).click()
        expect(self.page.locator("#who")).to_contain_text(person_name)

    def open_roster(self):
        with self.page.expect_response(lambda r: "/api/players?" in r.url) as info:
            self.page.locator(".tile", has_text="Kaderliste").click()
        expect(self.page.locator(".count")).to_be_visible()
        return info.value.json()["players"]

    def headers(self):
        """Spaltenköpfe ohne Sortierpfeil."""
        return [re.sub(r"[▲▼]", "", t).strip() for t in self.page.locator("table.roster thead th").all_inner_texts()]

    def table(self):
        """Angezeigte Tabelle: Köpfe und Zeilen als Texte."""
        rows = self.page.locator("table.roster tbody tr").evaluate_all(
            "trs => trs.map((tr) => [...tr.children].map((td) => td.innerText.trim()))")
        return self.headers(), rows

    def filter_labels(self):
        """Filter der Leiste (data-filter der Beschriftung), in ihrer Reihenfolge."""
        return self.page.locator(".filters [data-filter]").evaluate_all("ls => ls.map((l) => l.dataset.filter)")

    def views(self):
        """Reiter der Ansichten (data-view), leer ohne Reiterleiste."""
        return self.page.locator("nav.views button").evaluate_all("bs => bs.map((b) => b.dataset.view)")

    def view(self, key):
        self.page.locator(f'nav.views button[data-view="{key}"]').click()

    def chip(self, key, value):
        self.page.locator(f'.filters [data-filter="{key}"] button[data-value="{value}"]').click()

    def pressed(self, key):
        """Gedrückte Schaltflächen eines Klick-Filters (data-value)."""
        return self.page.locator(f'.filters [data-filter="{key}"] button[aria-pressed="true"]').evaluate_all(
            "bs => bs.map((b) => b.dataset.value)")

    def close(self, label):
        check(f"{self.bname} {label}: keine Fehler in der Konsole", not self.errors, "; ".join(self.errors[:3]))
        check(f"{self.bname} {label}: keine Anfrage an fremde Server", not self.foreign, ", ".join(self.foreign[:3]))
        self.ctx.close()


def xlsx_text(path):
    with zipfile.ZipFile(path) as z:
        names = [n for n in z.namelist() if n.startswith("xl/")]
        return "".join(z.read(n).decode("utf-8", "replace") for n in names if n.endswith(".xml"))


def xlsx_rows(path):
    """Zeilen des ersten Blatts als Texte (SheetJS schreibt Texte direkt in die Zelle oder als sharedStrings)."""
    import html
    with zipfile.ZipFile(path) as z:
        sheet = z.read("xl/worksheets/sheet1.xml").decode("utf-8")
        shared = []
        if "xl/sharedStrings.xml" in z.namelist():
            sst = z.read("xl/sharedStrings.xml").decode("utf-8")
            shared = [html.unescape("".join(re.findall(r"<t[^>]*>([^<]*)</t>", si))) for si in re.findall(r"<si>(.*?)</si>", sst, re.S)]
    out = []
    for row in re.findall(r"<row[^>]*>(.*?)</row>", sheet, re.S):
        cells = []
        for attrs, inner in re.findall(r"<c([^>]*?)(?:/>|>(.*?)</c>)", row, re.S):
            t = re.search(r'\bt="([^"]+)"', attrs)
            v = re.search(r"<v>([^<]*)</v>", inner or "")
            if t and t.group(1) == "s" and v:
                cells.append(shared[int(v.group(1))])
            elif t and t.group(1) == "inlineStr":
                cells.append(html.unescape("".join(re.findall(r"<t[^>]*>([^<]*)</t>", inner))))
            else:
                cells.append(html.unescape(v.group(1)) if v else "")
        out.append(cells)
    return out


# Reine Funktionen aus public/js/roster-view.js, im Seitenkontext geprüft (erfundene Daten).
VIEW_JS = """async () => {
  const m = await import('/js/roster-view.js');
  const rows = (list) => list.map((o, i) => ({ id: i + 1, last_name: 'N' + i, first_name: 'V', ...o }));
  const names = ['Weißkopf', 'Özdemir', 'Müßig', 'Albers', 'Zander'].map((n) => ({ last_name: n }));
  const st = rows(['SK', 'LK', null, 'NK1', 'NK2'].map((s) => ({ roster_status: s })));
  const ak = rows(['O19', 'U09', '', 'U13'].map((a) => ({ ak: a })));
  const by = rows([2016, 2009, null, 2010].map((b) => ({ birth_year: b })));
  const mix = rows([
    { ak: 'U13', roster_status: 'LK', last_name: 'Müßig', birth_year: 2014, active: true },
    { ak: 'U13', roster_status: 'SK', last_name: 'Albers', birth_year: 2013, active: true },
    { ak: 'U15', roster_status: 'LK', last_name: 'Zander', birth_year: null, active: false },
  ]);
  const col = (list, k) => list.map((r) => r[k]);
  return {
    empty: m.EMPTY,
    keys: m.FILTER_KEYS,
    defaults: m.defaultFilters(),
    byName: col(m.sortRows(rows(names), 'last_name', 'asc'), 'last_name'),
    stAsc: col(m.sortRows(st, 'roster_status', 'asc'), 'roster_status'),
    stDesc: col(m.sortRows(st, 'roster_status', 'desc'), 'roster_status'),
    akAsc: col(m.sortRows(ak, 'ak', 'asc'), 'ak'),
    akDesc: col(m.sortRows(ak, 'ak', 'desc'), 'ak'),
    byAsc: col(m.sortRows(by, 'birth_year', 'asc'), 'birth_year'),
    byDesc: col(m.sortRows(by, 'birth_year', 'desc'), 'birth_year'),
    both: col(m.filterRows(mix, { ...m.defaultFilters(), active: '', ak: ['U13'], roster_status: ['LK'] }), 'last_name'),
    noYear: col(m.filterRows(mix, { ...m.defaultFilters(), active: '', birth_year: m.EMPTY }), 'last_name'),
    search: col(m.filterRows(mix, { ...m.defaultFilters(), search: 'müß' }), 'last_name'),
    activeOnly: col(m.filterRows(mix, m.defaultFilters()), 'last_name'),
    ignored: col(m.filterRows(rows([{ last_name: 'A' }]), { ...m.defaultFilters(), ak: ['U13'] }), 'last_name'),
    akMulti: col(m.filterRows(mix, { ...m.defaultFilters(), active: '', ak: ['U13', 'U15'] }), 'last_name').sort(),
    akEmpty: col(m.filterRows([...mix, { id: 9, last_name: 'Ohne', first_name: 'V', ak: '', active: true }],
      { ...m.defaultFilters(), active: '', ak: [m.EMPTY, 'U15'] }), 'last_name').sort(),
    ksAk: col(m.filterRows(mix, { ...m.defaultFilters(), roster_status: ['LK', 'SK'], ak: ['U13'] }), 'last_name').sort(),
    viewsBasis: m.availableViews(['last_name', 'first_name', 'club_name', 'club_short']),
    viewsCoach: m.availableViews(['list_no', 'nuliga_id', 'last_name', 'first_name', 'ak', 'gender', 'roster_status', 'active',
      'club_name', 'club_short', 'state', 'birth_year', 'training_site', 'sportmed_status', 'antidoping_status']),
    contactCols: m.viewColumns('contact', ['phone_mother', 'ak', 'first_name', 'email1', 'last_name']),
    overviewCols: m.viewColumns('overview', ['phone_mother', 'ak', 'first_name', 'club_name', 'last_name']),
    unknownView: m.viewColumns('gibtsnicht', ['phone_mother', 'ak', 'first_name', 'club_name', 'last_name']),
    allCols: m.viewColumns('all', ['phone_mother', 'ak', 'first_name']),
    allNames: m.viewColumns('all', ['list_no', 'nuliga_id', 'last_name', 'first_name', 'ak']),
    sections: m.panelSections(['last_name', 'club_name', 'sportmed_status', 'neues_feld', 'id']).map((s) => [s.title, s.keys]),
    nb: [m.neighborId(rows([{}, {}, {}]), 1, 1), m.neighborId(rows([{}, {}, {}]), 3, 1), m.neighborId(rows([{}, {}, {}]), 9, 1),
      m.neighborId(rows([{}, {}, {}]), 9, -1), m.neighborId(rows([{}, {}, {}]), 1, -1), m.neighborId([], 5, 1)],
    yearOpts: m.filterOptions(mix, 'birth_year'),
    activeOpts: m.filterOptions(mix, 'active'),
    visible: m.visibleFilterKeys([{ id: 1, last_name: 'A', first_name: 'B', club_name: 'X', club_short: '' }]),
    unchanged: (() => { const r = rows(names); const before = r.map((x) => x.last_name); m.sortRows(r, 'last_name', 'desc'); return before.join() === r.map((x) => x.last_name).join(); })(),
  };
}"""


def check_view_module(page, bname):
    try:
        v = page.evaluate(VIEW_JS)
    except Exception as e:
        check(f"{bname} F0: Modul roster-view.js ladbar", False, str(e).splitlines()[0])
        return
    check(f"{bname} F1: Umlaute beim Sortieren (Review Focus 1)", v["byName"] == ["Albers", "Müßig", "Özdemir", "Weißkopf", "Zander"], v["byName"])
    check(f"{bname} F2: Kaderstatus aufsteigend NK1, NK2, LK, SK, leer", v["stAsc"] == ["NK1", "NK2", "LK", "SK", None], v["stAsc"])
    check(f"{bname} F2: Kaderstatus absteigend SK, LK, NK2, NK1, leer", v["stDesc"] == ["SK", "LK", "NK2", "NK1", None], v["stDesc"])
    check(f"{bname} F3: AK U09, U13, O19, leer am Ende", v["akAsc"] == ["U09", "U13", "O19", ""] and v["akDesc"] == ["O19", "U13", "U09", ""], (v["akAsc"], v["akDesc"]))
    check(f"{bname} F3: Jahrgang numerisch, leer am Ende in beiden Richtungen (Review Focus 3)",
          v["byAsc"] == [2009, 2010, 2016, None] and v["byDesc"] == [2016, 2010, 2009, None], (v["byAsc"], v["byDesc"]))
    check(f"{bname} F4: Filter wirken zusammen", v["both"] == ["Müßig"], v["both"])
    check(f"{bname} F4: „(leer)“ findet Spieler ohne Jahrgang", v["noYear"] == ["Zander"], v["noYear"])
    check(f"{bname} F4: Suche „müß“ findet Müßig", v["search"] == ["Müßig"], v["search"])
    check(f"{bname} F4: Standard blendet passive Spieler aus", sorted(v["activeOnly"]) == ["Albers", "Müßig"], v["activeOnly"])
    check(f"{bname} F4: Filter auf fehlenden Schlüssel wird ignoriert", v["ignored"] == ["A"], v["ignored"])
    check(f"{bname} F5: Jahrgang-Optionen numerisch, „(leer)“ am Ende",
          [o["value"] for o in v["yearOpts"]] == ["2013", "2014", v["empty"]] and v["yearOpts"][-1]["label"] == "(leer)", v["yearOpts"])
    check(f"{bname} F5: Status-Optionen aktiv, passiv", [o["label"] for o in v["activeOpts"]] == ["aktiv", "passiv"], v["activeOpts"])
    check(f"{bname} F6: Standardfilter", v["defaults"] == {"search": "", "ak": [], "birth_year": "", "roster_status": [], "club_name": "",
                                                          "gender": "", "active": "true"}, v["defaults"])
    check(f"{bname} F6: Filterschlüssel", v["keys"] == ["ak", "birth_year", "roster_status", "club_name", "gender", "active"], v["keys"])
    check(f"{bname} F6: sichtbare Filter für Basis nur Verein", v["visible"] == ["club_name"], v["visible"])
    check(f"{bname} F6: sortRows ändert die Liste nicht", v["unchanged"])
    check(f"{bname} F15: AK U13 oder U15", v["akMulti"] == ["Albers", "Müßig", "Zander"], v["akMulti"])
    check(f"{bname} F15: „(leer)“ bei AK kombinierbar (Review Focus 4)", v["akEmpty"] == ["Ohne", "Zander"], v["akEmpty"])
    check(f"{bname} F15: Kader LK oder SK und AK U13", v["ksAk"] == ["Albers", "Müßig"], v["ksAk"])
    check(f"{bname} F16: Ansichten für basis ohne Reiter (Review Focus 3)", [x["key"] for x in v["viewsBasis"]] == ["overview"], v["viewsBasis"])
    check(f"{bname} F16: Ansichten für coach", [x["key"] for x in v["viewsCoach"]] == ["overview", "school", "health", "all"], v["viewsCoach"])
    check(f"{bname} F16: Kontakte-Spalten", v["contactCols"] == ["last_name", "first_name", "email1", "phone_mother"], v["contactCols"])
    check(f"{bname} F16: Übersicht-Spalten", v["overviewCols"] == ["last_name", "first_name", "ak", "club_name"], v["overviewCols"])
    check(f"{bname} F16: unbekannte Ansicht wie Übersicht", v["unknownView"] == v["overviewCols"], v["unknownView"])
    check(f"{bname} F16: „Alle Spalten“ mit Name und Vorname vorn", v["allCols"] == ["first_name", "phone_mother", "ak"]
          and v["allNames"] == ["last_name", "first_name", "list_no", "nuliga_id", "ak"], (v["allCols"], v["allNames"]))
    check(f"{bname} F17: Abschnitte ohne leere, Rest in „Weitere Angaben“",
          v["sections"] == [["Stammdaten", ["last_name", "club_name"]], ["Gesundheit", ["sportmed_status"]], ["Weitere Angaben", ["neues_feld"]]], v["sections"])
    check(f"{bname} F18: Nachbarn in der Liste (Review Focus 1)", v["nb"] == [2, None, 1, 3, None, None], v["nb"])


CLUBS_CSV = os.environ.get("CLUBS_FILE", "/app/tests/fixtures/nuliga/vereine-test.csv")

# Reine Funktionen aus public/js/csv.js, im Seitenkontext geprüft (erfundene Vereine, Task 9b).
CSV_JS = """async ([b64, b64bom]) => {
  const m = await import('/js/csv.js');
  const buf = (s) => Uint8Array.from(atob(s), (c) => c.charCodeAt(0)).buffer;
  const text = m.decodeText(buf(b64));
  const table = m.parseCsv(text);
  const head = table[0];
  const mapped = m.mapClubRows(table);
  const dbv = head.indexOf('DBVNr');
  const noDbv = m.mapClubRows(table.map((r) => r.filter((_, i) => i !== dbv)));
  const extra = m.mapClubRows(table.map((r, i) => [...r, i ? 'x' : 'Neue Spalte']));
  const cols = Object.values(m.NULIGA_CLUB_COLUMNS);
  const ja = m.mapClubRows([cols, ['1', '', 'X', '', '', 'aktiv', ' Ja '], ['2', '', 'Y', '', '', 'aktiv', 'Nein']]);
  return {
    sameBom: m.decodeText(buf(b64bom)) === text,
    hasKoep: text.includes('Köpenicker Testclub'), hasWeiss: text.includes('BSV Weißensee Test'),
    cols: head.length, records: table.length,
    semi: mapped.rows[6].name,
    remark: table[8][head.indexOf('Bemerkungen')],
    quoted: m.parseCsv('a;"b ""c"" d";e\\n\\n1;2;3').map((r) => r.join('|')),
    keys: Object.keys(mapped.rows[0]),
    nr07: mapped.rows[2].verein_nr, printNull: mapped.rows[3].print_name, nameEmpty: m.mapClubRows([cols, ['1']]).rows[0].name,
    fed: mapped.rows.map((r) => r.is_federation),
    lines: mapped.lines,
    noDbv: noDbv.missing, noDbvRows: noDbv.rows.length,
    extra: [extra.missing.length, extra.rows.length],
    ja: ja.rows.map((r) => r.is_federation),
  };
}"""


def check_csv_module(page, bname):
    import base64
    raw = open(CLUBS_CSV, "rb").read()
    bom = raw.decode("cp1252").encode("utf-8-sig")
    try:
        v = page.evaluate(CSV_JS, [base64.b64encode(raw).decode(), base64.b64encode(bom).decode()])
    except Exception as e:
        check(f"{bname} C0: Modul csv.js ladbar", False, str(e).splitlines()[0])
        return
    check(f"{bname} C1: Windows-1252 mit Umlauten und ß (Review Focus 1)", v["hasKoep"] and v["hasWeiss"])
    check(f"{bname} C1: UTF-8 mit BOM ergibt denselben Text (Review Focus 1)", v["sameBom"])
    check(f"{bname} C2: 48 Spalten, 13 Vereine plus Kopfzeile, Leerzeile übergangen", v["cols"] == 48 and v["records"] == 14, (v["cols"], v["records"]))
    check(f"{bname} C2: ; in Anführungszeichen", v["semi"] == "Verein; mit Semikolon Test", v["semi"])
    check(f"{bname} C2: Zeilenumbruch in Anführungszeichen", "\n" in v["remark"] and v["remark"].endswith("Registergericht Musterstadt"), v["remark"])
    check(f"{bname} C2: \"\" in Anführungszeichen, leere Zeile übergangen", v["quoted"] == ['a|b "c" d|e', "1|2|3"], v["quoted"])
    check(f"{bname} C3: nur die sieben Spalten", v["keys"] == ["verein_nr", "dbv_nr", "name", "short_name", "print_name", "status", "is_federation"], v["keys"])
    check(f"{bname} C3: VereinNr bleibt Text (07), leere Werte null, Name leer als ''",
          v["nr07"] == "07" and v["printNull"] is None and v["nameEmpty"] == "", (v["nr07"], v["printNull"], v["nameEmpty"]))
    check(f"{bname} C3: Verband nur in der letzten Zeile", v["fed"] == [False] * 12 + [True], v["fed"])
    check(f"{bname} C3: Verband auch bei „ja“", v["ja"] == [True, False], v["ja"])
    check(f"{bname} C3: Zeilennummern wie in Excel (Kopfzeile 1)", v["lines"] == list(range(2, 15)), v["lines"])
    check(f"{bname} C4: fehlende Spalte DBVNr wird gemeldet (Review Focus 5)", v["noDbv"] == ["DBVNr"] and v["noDbvRows"] == 0, v["noDbv"])
    check(f"{bname} C4: zusätzliche Spalte stört nicht", v["extra"] == [0, 13], v["extra"])


def csv_variant(bname, label, fn):
    """Abgewandelte Kopie der Testdatei (Windows-1252), fn ändert den Text."""
    text = open(CLUBS_CSV, "rb").read().decode("cp1252")
    path = os.path.join(OUT, f"{bname}-clubs-{label}.csv")
    with open(path, "wb") as f:
        f.write(fn(text).encode("cp1252"))
    return path


def club_number(s, bname):
    """Vereinsnummer als Pflichtfeld (Turnierabrechnung 2c, Task 1). Erwartet den offenen Reiter „Vereine“."""
    pg = s.page
    nos = {"chromium": "08-0921", "firefox": "08-0922", "webkit": "08-0923"}
    name = "Nummerntest " + bname
    pg.get_by_role("button", name="Verein hinzufügen").click()
    row = pg.locator("table.clubs tbody tr").last
    row.get_by_label("Name", exact=True).fill(name)
    row.get_by_label("Bundesland").select_option("BER")
    number = row.get_by_label("Vereinsnummer")
    msg = pg.locator("p.msg.err")
    pg.get_by_role("button", name="Speichern").click()
    expect(msg).to_contain_text("Vereinsnummer fehlt oder ist ungültig (Format 08-0000).")
    check(f"{bname} VN1: ohne Nummer – Meldung nennt den Verein, Feld markiert",
          name + ": Vereinsnummer" in msg.inner_text() and "bad" in (number.get_attribute("class") or "")
          and number.get_attribute("aria-invalid") == "true", msg.inner_text())
    number.fill("08-0902")
    pg.get_by_role("button", name="Speichern").click()
    expect(msg).to_contain_text("Diese Vereinsnummer ist schon vergeben.")
    check(f"{bname} VN1: vergebene Nummer abgelehnt", True)
    # Zuerst vertippt gespeichert, dann berichtigt: Bis der Import sie bestätigt, bleibt die Nummer ein Eingabefeld.
    for no in (nos[bname].replace("08-09", "08-08"), nos[bname]):
        number.fill(no)
        with pg.expect_response(lambda r: r.url.endswith("/api/clubs") and r.request.method == "GET") as loaded:
            pg.get_by_role("button", name="Speichern").click()
        stored = [c for c in loaded.value.json()["clubs"] if c["name"] == name]
        check(f"{bname} VN1: {no} gespeichert und noch änderbar",
              [(c["member_no"], c["member_no_fixed"]) for c in stored] == [(no, False)], stored)
        index = [c["name"] for c in loaded.value.json()["clubs"]].index(name)
        number = pg.locator("table.clubs tbody tr").nth(index).get_by_label("Vereinsnummer")
        expect(number).to_have_value(no)


def club_import(s, bname, first):
    """Vereinsimport aus nuLiga als Kaderpflege (Task 9b)."""
    pg = s.page
    pg.get_by_role("button", name="Vereine").click()
    expect(pg.locator("table.clubs")).to_be_visible()
    button = pg.get_by_role("button", name="Vereine aus nuLiga importieren")
    # Fehlende Spalte: Abbruch vor dem Senden (Review Focus 5)
    calls = []
    pg.on("request", lambda r: calls.append(r.url) if "/api/clubs/import" in r.url else None)
    path = csv_variant(bname, "no-dbv", lambda t: t.replace(";DBVNr;", ";DBV-Nummer;", 1))
    with pg.expect_file_chooser() as fc:
        button.click()
    fc.value.set_files(path)
    expect(pg.locator(".clubs-import p.msg.err")).to_contain_text("Spalte DBVNr fehlt", timeout=10000)
    check(f"{bname} N1: fehlende Spalte DBVNr – Meldung, nichts gesendet", not calls, calls)

    with pg.expect_file_chooser() as fc:
        button.click()
    with pg.expect_response(lambda r: "/api/clubs/import" in r.url, timeout=20000) as imp:
        fc.value.set_files(CLUBS_CSV)
    body = imp.value.request.post_data or ""
    check(f"{bname} N2: Anfrage ohne Bank- und Adressdaten (kein DE00, kein @)", "DE00" not in body and "@" not in body and "Musterstraße" not in body)
    check(f"{bname} N2: Vorschau mit dry_run", imp.value.request.post_data_json["dry_run"] is True and imp.value.status == 200, imp.value.status)
    panel = pg.locator(".clubs-import .panel")
    expect(panel).to_contain_text("Vorschau Vereinsimport", timeout=20000)
    stats = re.sub(r"\s+", " ", panel.locator(".stats").inner_text())
    want = "9 neu 2 geändert 0 unverändert 2 übersprungen" if first else "0 neu 0 geändert 11 unverändert 2 übersprungen"
    check(f"{bname} N3: Zahlen „{want}“", stats.strip() == want, stats)
    text = panel.inner_text()
    check(f"{bname} N3: übersprungen mit Zeile und Grund", "Zeile 7 (SC Abweichung Test): DBV-Nummer passt nicht zur Vereinsnummer" in text
          and "Zeile 14 (SV Spielberechtigung Test e.V.): Verband, nicht importiert" in text, text)
    check(f"{bname} N3: Warnungen Nummer gebildet und Alias-Konflikt",
          "Zeile 11 (Hobbyliga Testverein): DBV-Nummer aus Vereinsnummer gebildet: 08-0501" in text
          and "Zeile 10 (BC Konflikt Test): Alias „SVBB“ gehört schon einem anderen Verein, nicht übernommen" in text, text)
    if first:
        check(f"{bname} N3: Warnung über den Namen verknüpft", "Zeile 2 (SV Berliner Brauereien): über den Namen mit „SV Berliner Brauereien“ verknüpft" in text, text)
        with pg.expect_response(lambda r: "/api/clubs/import" in r.url and r.request.post_data_json["dry_run"] is False):
            panel.get_by_role("button", name="Übernehmen").click()
        expect(panel).to_contain_text("Vereinsimport übernommen", timeout=20000)
        expect(pg.locator("table.clubs")).to_contain_text("08-0007")
        check(f"{bname} N4: Übernehmen aktualisiert die Vereinsliste", True)
        check(f"{bname} N4: importierte Nummer ist fest, nur noch Text",
              pg.locator("table.clubs tbody tr", has_text="08-0007").get_by_label("Vereinsnummer").count() == 0)
    else:
        panel.get_by_role("button", name="Abbrechen").click()
        expect(panel).to_have_count(0)
    # Umbenennung erscheint als Warnung mit alt → neu (danach Abbrechen, nichts gespeichert)
    path = csv_variant(bname, "renamed", lambda t: t.replace(";BC Bemerkung Test;", ";BC Bemerkung Neu Test;", 1)
                       .replace(";SV Berliner Brauereien;SV Berliner Brauereien (Berlin);", ";SVBB Neu Test;SV Berliner Brauereien (Berlin);", 1))
    with pg.expect_file_chooser() as fc:
        button.click()
    fc.value.set_files(path)
    expect(panel).to_contain_text("Vorschau Vereinsimport", timeout=20000)
    check(f"{bname} N5: Warnung umbenannt mit alt → neu", "umbenannt: BC Bemerkung Test → BC Bemerkung Neu Test" in panel.inner_text(), panel.inner_text())
    check(f"{bname} N5: Umbenennung trennt keine Spieler, alter Name bleibt Alias (Entscheidung Projektinhaber)",
          "verlieren durch den Import ihren Verein" not in panel.inner_text(), panel.inner_text())
    panel.get_by_role("button", name="Abbrechen").click()
    # Hinweis und Filter „ohne Bundesland“
    hint = pg.locator(".clubs-state-hint")
    check(f"{bname} N6: Hinweis „Bei 6 aktiven Vereinen fehlt das Bundesland“", hint.inner_text().startswith("Bei 6 aktiven Vereinen fehlt das Bundesland"), hint.inner_text())
    pg.get_by_label("nur ohne Bundesland").check()
    shown = pg.locator("table.clubs tbody tr:visible")
    names = shown.evaluate_all("trs => trs.map((tr) => tr.querySelector('input').value)")
    check(f"{bname} N6: Filter zeigt genau die aktiven Vereine ohne Bundesland",
          sorted(names) == sorted(["Köpenicker Testclub", "SG Grünau Test", "BSV Weißensee Test", "Verein; mit Semikolon Test",
                                   "BC Bemerkung Test", "BC Konflikt Test"]), names)
    pg.get_by_label("nur ohne Bundesland").uncheck()


HEAD = ["Nummer", "Name", "Vorname", "AK", "m/w", "Kaderstatus", "Status", "Verein", "JG", "Trainer Mail/Verein",
        "Schule /Klasse /Lehrer", "Kontakt Schulbefreiungen (Name&E-Mail)", "Trainingsort", "Alter", "SpoMed",
        "Anti Doping", "email 1 (Hauptadresse)", "email 2", "Spieler", "Mutter", "Vater", ""]


def make_shifted_xlsx(page, bname, drop, extra):
    """Kaderliste mit verschobenen Spalten, im Browser mit SheetJS erzeugt (erfundene Werte)."""
    head = list(HEAD)
    row = [99, "Testfall", "Spalte", "U13", "m", "SK", "aktiv", "BC Potsdam", "2015", "", "", "", "BSP", "", "Befundtext", "", "", "", "", "", "", ""]
    if drop is not None:
        del head[drop]
        del row[drop]
    if extra is not None:
        head.insert(4, extra)
        row.insert(4, "x")
    b64 = page.evaluate("""async ([head, row]) => {
        const X = window.XLSX || await new Promise((res) => { const s = document.createElement('script');
            s.src = 'vendor/xlsx.full.min.js'; s.onload = () => res(window.XLSX); document.head.append(s); });
        const wb = X.utils.book_new();
        X.utils.book_append_sheet(wb, X.utils.aoa_to_sheet([['Testliste'], [], head, row]), 'Kader');
        return X.write(wb, { type: 'base64', bookType: 'xlsx' });
    }""", [head, row])
    import base64
    path = os.path.join(OUT, f"{bname}-shifted-{drop}-{bool(extra)}.xlsx")
    with open(path, "wb") as f:
        f.write(base64.b64decode(b64))
    return path


def admin_fees(s, bname):
    """Task 8: Abschnitt „Eigenanteile und Listen“ in der Verwaltung (admin, Schreibrecht settings.fees)."""
    pg = s.page
    fees = pg.locator("section.fees")
    check(f"{bname} W1: admin – Abschnitt „Eigenanteile und Listen“", fees.count() == 1)
    check(f"{bname} W1: Hinweis „nur für neu angelegte Turniere“",
          fees.get_by_text("Änderungen gelten nur für neu angelegte Turniere.").count() == 1)
    sib = fees.locator('label[data-field="sibling_pct"] input')
    check(f"{bname} W1: Prozentfeld mit inputmode numeric", sib.get_attribute("inputmode") == "numeric")
    sib.fill("80")
    item = f"Testposten {bname}"
    costs = fees.locator('[data-list="cost_items"]')
    costs.locator("input.new").fill(item)
    costs.get_by_role("button", name="Hinzufügen").click()
    with pg.expect_response(lambda r: "/api/settings/fees" in r.url and r.request.method == "PUT") as put:
        fees.get_by_role("button", name="Speichern").click()
    check(f"{bname} W2: Speichern ohne Fehler", put.value.status == 200, put.value.status)
    pg.reload()
    fees = pg.locator("section.fees")
    expect(fees).to_be_visible()
    check(f"{bname} W2: nach Neuladen Geschwisterkind 80",
          fees.locator('label[data-field="sibling_pct"] input').input_value() == "80")
    labels = fees.locator('[data-list="cost_items"] tbody input[type="text"]').evaluate_all("is => is.map((i) => i.value)")
    check(f"{bname} W3: neuer Kostenpunkt am Ende", bool(labels) and labels[-1] == item, labels[-3:])
    last = fees.locator('[data-list="cost_items"] tbody tr').last
    last.locator('input[type="checkbox"]').uncheck()
    with pg.expect_response(lambda r: "/api/settings/fees" in r.url and r.request.method == "PUT"):
        fees.get_by_role("button", name="Speichern").click()
    last = pg.locator('section.fees [data-list="cost_items"] tbody tr').last
    expect(last).to_have_class(re.compile("passive"))
    check(f"{bname} W3: inaktiver Kostenpunkt abgeblendet", True)
    # Reihenfolge: „hoch“ beim letzten Konto schiebt es eine Zeile nach oben (noch nicht gespeichert).
    acc = pg.locator('section.fees [data-list="accounts"] tbody tr')
    before = acc.locator('input[type="text"]').evaluate_all("is => is.map((i) => i.value)")
    acc.last.get_by_role("button", name="hoch").click()
    after = acc.locator('input[type="text"]').evaluate_all("is => is.map((i) => i.value)")
    check(f"{bname} W4: „hoch“ tauscht mit der Zeile darüber", after[-2:] == [before[-1], before[-2]], (before[-2:], after[-2:]))
    pg.reload()


def coaches_read_only(s, bname, who):
    """Task 8: Reiter „Betreuer“ nur lesend (coach, basis)."""
    pg = s.page
    pg.get_by_role("button", name="Betreuer").click()
    expect(pg.locator("table.coaches")).to_be_visible()
    hdr = pg.locator("table.coaches thead th").all_inner_texts()
    check(f"{bname} B1: {who} – Betreuerliste sichtbar", hdr[:5] == ["Name", "Vorname", "aktiv", "Benutzerkonto", "Kaderspieler"], hdr)
    check(f"{bname} B1: {who} – ohne Bearbeiten", pg.get_by_role("button", name="Betreuer hinzufügen").count() == 0
          and pg.locator("table.coaches button").count() == 0)
    check(f"{bname} B1: {who} – Hash #/kader/betreuer", pg.evaluate("location.hash") == "#/kader/betreuer")
    check(f"{bname} B1: {who} – kein Text „null“ auf der Seite", "null" not in pg.locator("#app").inner_text())


def coaches_edit(s, bname):
    """Task 8: kaderpflege legt Betreuer an und verknüpft das Konto „Tina Training“; doppelt verknüpft gibt eine Meldung."""
    pg = s.page
    pg.goto(BASE + "/#/verwaltung")
    expect(pg.locator(".tiles")).to_be_visible()
    check(f"{bname} W5: kaderpflege – kein Abschnitt Eigenanteile", pg.locator("section.fees").count() == 0)
    pg.goto(BASE + "/#/kader/betreuer")
    table = pg.locator("table.coaches")
    expect(table).to_be_visible()

    def add(last, first, user):
        pg.get_by_role("button", name="Betreuer hinzufügen").click()
        dlg = pg.locator("dialog[open]")
        expect(dlg).to_be_visible()  # öffnet nach dem Laden der Spielerauswahl
        check(f"{bname} B2: Hinweis „Keine Kontodaten“", dlg.get_by_text("Keine Kontodaten eintragen, sie liegen in DiGS.").count() == 1)
        opts = dlg.locator('label[data-field="player_id"] select option').all_inner_texts()
        check(f"{bname} B2: Spielerauswahl beginnt mit „keine Verknüpfung“", bool(opts) and opts[0] == "keine Verknüpfung", opts[:2])
        dlg.locator('label[data-field="player_id"] input[type="search"]').fill("Müßig")
        shown = dlg.locator('label[data-field="player_id"] select option:not([hidden])').all_inner_texts()
        check(f"{bname} B2: Suche filtert die Spieler", len(shown) < len(opts) and any("Müßig" in o for o in shown), len(shown))
        dlg.locator('label[data-field="player_id"] input[type="search"]').fill("")
        dlg.locator('label[data-field="last_name"] input').fill(last)
        dlg.locator('label[data-field="first_name"] input').fill(first)
        dlg.locator('label[data-field="user_id"] select').select_option(label=user)
        with pg.expect_response(lambda r: r.url.endswith("/api/coaches") and r.request.method == "POST") as res:
            dlg.get_by_role("button", name="Speichern").click()
        return res.value.status, dlg

    if table.locator("tr", has_text="Tina Training").count() == 0:
        status, _ = add("Training", "Tina", "Tina Training")
        expect(table.locator("tr", has_text="Tina Training")).to_have_count(1)
        check(f"{bname} B3: Betreuer angelegt und mit „Tina Training“ verknüpft", status == 201, status)
    status, dlg = add("Probe", bname, "Tina Training")
    expect(dlg.locator(".msg.err")).to_contain_text("Dieses Benutzerkonto gehört schon zu einem anderen Betreuer.")
    check(f"{bname} B4: doppelt verknüpftes Konto wird gemeldet", status == 422, status)
    dlg.get_by_role("button", name="Abbrechen").click()
    # Bearbeiten: passiv setzen und wieder aktiv, die Zeile bleibt in der Liste.
    row = table.locator("tr", has_text="Tina Training")
    row.get_by_role("button", name="Bearbeiten").click()
    dlg = pg.locator("dialog[open]")
    dlg.locator('label[data-field="active"] input').uncheck()
    with pg.expect_response(lambda r: "/api/coaches/" in r.url and r.request.method == "PUT") as put:
        dlg.get_by_role("button", name="Speichern").click()
    check(f"{bname} B5: Bearbeiten schickt nur geänderte Felder", put.value.request.post_data_json == {"active": False}, put.value.request.post_data_json)
    expect(table.locator("tr.passive", has_text="Tina Training")).to_have_count(1)
    table.locator("tr", has_text="Tina Training").get_by_role("button", name="Bearbeiten").click()
    pg.locator("dialog[open]").locator('label[data-field="active"] input').check()
    with pg.expect_response(lambda r: "/api/coaches/" in r.url and r.request.method == "PUT"):
        pg.locator("dialog[open]").get_by_role("button", name="Speichern").click()
    expect(table.locator("tr.passive", has_text="Tina Training")).to_have_count(0)


MONEY_JS = """async () => {
  const m = await import('/js/money.js');
  const nb = (s) => s.replace(/\\u00a0/g, ' ');
  return {
    parse: ['1.234,56', '12,5', '12.50', '1.234', ' 150 € ', '\\u00a0150\\u00a0€', '0,5', '1.234.567,89',
            '12,345', 'abc', '', '   ', '-5,20', '1.2345', '12,', ',5', '1,234.56'].map((t) => m.parseEuro(t)),
    negative: [m.parseEuro('-5,20', { allowNegative: true }), m.parseEuro('-1.234,00 €', { allowNegative: true })],
    format: [nb(m.formatEuro(123456)), nb(m.formatEuro(4100)), nb(m.formatEuro(-520))],
    term: [m.formatTerm('2026-12-30', '2027-01-02'), m.formatTerm('2026-02-27', '2026-03-01'), m.formatTerm('2026-05-09', '2026-05-09')],
  };
}"""


def check_money_module(page, bname):
    """Review Focus 3: Betragseingabe auf Deutsch; Termin-Anzeige (money.js, ohne DOM)."""
    v = page.evaluate(MONEY_JS)
    check(f"{bname} T1: parseEuro (Review Focus 3)", v["parse"] == [123456, 1250, 1250, 123400, 15000, 15000, 50, 123456789,
                                                              None, None, None, None, None, None, None, None, None], v["parse"])
    check(f"{bname} T1: parseEuro mit allowNegative", v["negative"] == [-520, -123400], v["negative"])
    check(f"{bname} T1: formatEuro", v["format"] == ["1.234,56 €", "41,00 €", "-5,20 €"], v["format"])
    check(f"{bname} T1: formatTerm", v["term"] == ["30.12.2026–02.01.2027", "27.02.–01.03.2026", "09.05.2026"], v["term"])


def new_tournament(pg, title, place, start, end, fee):
    """Dialog „Neues Turnier“ ausfüllen, ohne abzuschicken. Liefert den Dialog."""
    pg.get_by_role("button", name="Neues Turnier").click()
    dlg = pg.locator("dialog[open]")
    for key, value in [("title", title), ("place", place), ("start_date", start), ("end_date", end), ("base_fee", fee)]:
        dlg.locator(f'label[data-field="{key}"] input').fill(value)
    return dlg


MASTER_GONE = ["sibling_pct", "cancel_pct", "guest_pct", "account"]


def master_layout(pg, bname):
    """Task 0b (2b): Stammdaten in festen Reihen, ohne Prozentfelder und Konto."""
    master = pg.locator("section.master")
    gone = [k for k in MASTER_GONE if master.locator(f'label[data-field="{k}"]').count()]
    text = master.inner_text()
    check(f"{bname} T4: Stammdaten ohne Prozentfelder und Konto", not gone
          and not any(t in text for t in ["Geschwisterkind (%)", "Absage (%)", "anderer Landesverband (%)", "Konto"]), (gone, text))
    check(f"{bname} T4: kein Hinweis zu den Sätzen", "aus der Verwaltung übernommen" not in text, text)
    check(f"{bname} T4: Beschriftung „Eigenanteil je Athlet (€)“",
          master.locator('label[data-field="base_fee"]').inner_text().startswith("Eigenanteil je Athlet (€)"))
    box = lambda k: master.locator(f'label[data-field="{k}"]').bounding_box()
    inner = master.evaluate("e => { const c = getComputedStyle(e); return e.clientWidth - parseFloat(c.paddingLeft) - parseFloat(c.paddingRight); }")
    tops = {k: round(box(k)["y"]) for k in ["title", "place", "start_date", "end_date", "base_fee", "info"]}
    check(f"{bname} T4: Maßnahme über die volle Breite und allein in der Zeile",
          box("title")["width"] >= inner - 1 and list(tops.values()).count(tops["title"]) == 1, (box("title")["width"], inner, tops))
    check(f"{bname} T4: Ort allein in der Zeile, unter der Maßnahme",
          box("place")["width"] >= inner - 1 and tops["title"] < tops["place"] < tops["start_date"], tops)
    check(f"{bname} T4: von, bis und Eigenanteil bei 1280 px auf einer Höhe, darunter Hinweise",
          tops["start_date"] == tops["end_date"] == tops["base_fee"] < tops["info"], tops)
    pg.set_viewport_size({"width": 768, "height": 1024})
    over = pg.evaluate("""() => { const m = document.querySelector('section.master');
        return [m.scrollWidth - m.clientWidth, Math.round(m.getBoundingClientRect().right - window.innerWidth),
                document.documentElement.scrollWidth - window.innerWidth]; }""")
    stacked = len({round(box(k)["y"]) for k in ["start_date", "end_date", "base_fee"]}) == 3
    check(f"{bname} T4: 768 px – nichts läuft über den Rand, von/bis/Eigenanteil untereinander",
          all(o <= 0 for o in over) and stacked, (over, stacked))
    pg.set_viewport_size({"width": 1280, "height": 720})


def long_title_and_card_payer(pg, bname):
    """Task 0b (2b): lange Maßnahme ganz gespeichert; Zahler „Kreditkarte (BVBB)“."""
    master = pg.locator("section.master")
    title = (f"Maßnahme mit sehr langem Namen {bname} " + "Lehrgang und Turnier " * 10)[:150]
    master.locator('label[data-field="title"] input').fill(title)
    with pg.expect_response(lambda r: re.search(r"/api/tournaments/\d+$", r.url) and r.request.method == "PUT") as put:
        master.get_by_role("button", name="Stammdaten speichern").click()
    body = put.value.request.post_data_json
    check(f"{bname} T4: Stammdaten speichern schickt keine Sätze und kein Konto",
          put.value.status == 200 and not any(k in body for k in ["sibling_pct", "cancel_pct", "guest_pct", "account"]), body)
    expect(pg.locator("h1.thead")).to_contain_text(title)
    field = pg.locator('section.master label[data-field="title"] input')
    check(f"{bname} T4: Maßnahme mit 150 Zeichen ganz gespeichert und angezeigt",
          field.input_value() == title and title in pg.locator("h1.thead").inner_text(), field.input_value())
    exp = pg.locator("section.expenses")
    exp.locator('label[data-field="cost_item"] select').select_option(label="Verpflegung")
    exp.locator('label[data-field="description"] input').fill("Wasser")
    exp.locator('label[data-field="amount"] input').fill("4,00")
    exp.locator('label[data-field="payer"] select').select_option(label="Kreditkarte (BVBB)")
    with pg.expect_response(lambda r: "/expenses" in r.url and r.request.method == "POST") as res:
        exp.get_by_role("button", name="Ausgabe hinzufügen").click()
    check(f"{bname} T7: Ausgabe mit Kreditkarte gespeichert", res.value.status == 201
          and res.value.request.post_data_json.get("payer_coach_id") is None, (res.value.status, res.value.request.post_data_json))
    erow = exp.locator("tbody tr", has_text="Wasser")
    expect(erow).to_have_count(1)
    check(f"{bname} T7: Ausgabe mit Kreditkarte zeigt „Kreditkarte (BVBB)“", "Kreditkarte (BVBB)" in erow.inner_text(), erow.inner_text())
    app = pg.locator("#app").inner_text()
    check(f"{bname} T7: „Kreditkarte“ nur noch als „Kreditkarte (BVBB)“", re.search(r"Kreditkarte(?! \(BVBB\))", app) is None,
          re.findall(r".{20}Kreditkarte.{12}", app))


def euro_cents(text):
    """„1.234,56 €“ (auch mit geschütztem Leerzeichen oder Minus) in Cent."""
    m = re.search(r"(-?)([\d.]+),(\d{2})", text)
    return None if not m else (-1 if m.group(1) else 1) * (int(m.group(2).replace(".", "")) * 100 + int(m.group(3)))


def settlement_cell(pg, row, col):
    """Zelle der Tabelle „Abrechnung“: row Ausgaben/Einnahmen/Zuschuss, col 1 Gesamt, 2 Berlin, 3 Brandenburg."""
    return pg.locator("section.settlement tbody tr", has_text=row).locator("th, td").nth(col).inner_text().strip()


def tournament_settlement_trainer(pg, bname):
    """Task 4 (2b): sonstige Einnahme, Gesamteinnahmen, Abrechnung. Liefert den Gesamtzuschuss als Text."""
    inc = pg.locator("section.incomes")
    check(f"{bname} T21: Abschnitte Einnahmen, Abrechnung, Erstattungen",
          inc.count() == 1 and pg.locator("section.settlement").count() == 1 and pg.locator("section.reimbursements").count() == 1)
    check(f"{bname} T21: Eigenanteile „aus den Athleten“", "aus den Athleten" in inc.inner_text(), inc.inner_text())
    total = lambda: euro_cents(inc.locator("tr.total").inner_text())
    before = total()
    inc.locator('label[data-field="description"] input').fill("Zuschuss Verein")
    inc.locator('label[data-field="amount"] input').fill("20,00")
    with pg.expect_response(lambda r: "/incomes" in r.url and r.request.method == "POST") as res:
        inc.get_by_role("button", name="Einnahme hinzufügen").click()
    expect(inc.locator("tbody tr", has_text="Zuschuss Verein")).to_have_count(1)
    after = total()
    check(f"{bname} T21: sonstige Einnahme 20,00 € – Gesamteinnahmen steigen um 20,00 €",
          res.value.status == 201 and before is not None and after == before + 2000, (res.value.status, before, after))
    check(f"{bname} T22: Abrechnung Einnahmen = Gesamteinnahmen", euro_cents(settlement_cell(pg, "Einnahmen", 1)) == after,
          settlement_cell(pg, "Einnahmen", 1))
    head = pg.locator("section.settlement thead").inner_text()
    check(f"{bname} T22: Köpfe in der Überschrift (Berlin 1/1)", "Berlin (1/1)" in head and "Brandenburg (0/1)" in head, head)
    return settlement_cell(pg, "Zuschuss", 1)


def bvbb_only(table):
    """Aufteilung ohne zählende Köpfe: „Gesamt“ und „BVBB“ mit denselben Beträgen, keine Länder."""
    head = [h.strip() for h in table.locator("thead th").all_inner_texts()]
    rows = table.locator("tbody tr").evaluate_all("trs => trs.map((tr) => [...tr.querySelectorAll('td')].map((td) => td.innerText.trim()))")
    return head == ["", "Gesamt", "BVBB"] and len(rows) == 3 and all(len(r) == 2 and r[0] == r[1] and "€" in r[0] for r in rows)


def silvester_settlement(pg, bname):
    """Task 4 (2b): Vorschuss ohne Auslagen, fremder Vorschuss gesperrt, nur Absage: den Rest trägt der BVBB."""
    rb = pg.locator("section.reimbursements")
    me = rb.locator("tr", has_text="Training, Tina")
    me.locator("input.advance").fill("100,00")
    with pg.expect_response(lambda r: re.search(r"/coaches/\d+$", r.url) and r.request.method == "PUT") as put:
        me.get_by_role("button", name="Vorschuss speichern").click()
    check(f"{bname} T23: eigener Vorschuss gespeichert", put.value.status == 200 and put.value.request.post_data_json == {"advance_cents": 10000},
          (put.value.status, put.value.request.post_data_json))
    me = pg.locator("section.reimbursements tr", has_text="Training, Tina")
    expect(me).to_contain_text("Rückzahlung an den Verband")
    check(f"{bname} T23: Vorschuss ohne Auslagen – „Rückzahlung an den Verband 100,00 €“",
          re.search(r"Rückzahlung an den Verband\s+100,00\s€", me.inner_text()) is not None, me.inner_text())
    # Zweiter Betreuer: sein Vorschuss ist für Tina nicht bearbeitbar.
    coaches = pg.locator("section.tcoaches")
    coaches.locator("select.pick").select_option(label="Doppelrolle, Theo")
    with pg.expect_response(lambda r: r.url.endswith("/coaches") and r.request.method == "PUT"):
        coaches.get_by_role("button", name="Betreuer hinzufügen").click()
    other = pg.locator("section.reimbursements tr", has_text="Doppelrolle, Theo")
    expect(other).to_have_count(1)
    check(f"{bname} T23: Vorschuss eines anderen Betreuers nicht bearbeitbar",
          other.locator("input").count() == 0 and other.get_by_role("button").count() == 0, other.inner_html())
    # Review Focus 2: nur eine Absage – keine Aufteilung.
    players = pg.evaluate("() => fetch('/api/players').then((r) => r.json())")["players"]
    p = [x for x in players if x.get("state") == "BER" and x.get("active")][0]
    name = f"{p['last_name']}, {p['first_name']}"
    ath = pg.locator("section.athletes")
    ath.locator("select.pick").select_option(label=name)
    with pg.expect_response(lambda r: "/participants" in r.url and r.request.method == "POST"):
        ath.get_by_role("button", name="Hinzufügen").click()
    row = pg.locator("section.athletes tbody tr", has_text=name)
    with pg.expect_response(lambda r: "/participants/" in r.url and r.request.method == "PUT"):
        row.locator("select.case").select_option("cancel")
    expect(pg.locator("section.settlement")).to_contain_text("Den Rest trägt der BVBB")
    check(f"{bname} T24/AD3: nur Absage – Spalten „Gesamt“ und „BVBB“ statt der Aufteilung", bvbb_only(pg.locator("section.settlement table.split")),
          pg.locator("section.settlement table.split").inner_text())


API_JS = "async ([m, p, b]) => { const a = await import('/js/api.js'); return a.api(m, p, b === null ? undefined : b); }"


def call(pg, method, path, body=None):
    """Schnittstelle aus der Seite heraus (gleiches CSRF-Token wie die Oberfläche)."""
    return pg.evaluate(API_JS, [method, path, body])


def visible_buttons(pg):
    return pg.evaluate("() => [...document.querySelectorAll('button')].filter((b) => b.getClientRects().length > 0).map((b) => b.textContent)")


def nb(text):
    return text.replace(" ", " ")


FRIEDRICHSDORF_CARD = [("Unterkunft", 83200), ("Reisekosten", 17560), ("Reisekosten", 18085), ("Reisekosten", 2740),
                       ("Verpflegung", 400), ("Verpflegung", 9660), ("Verpflegung", 10442), ("Verpflegung", 490),
                       ("Verpflegung", 274), ("Verpflegung", 365), ("Verpflegung", 1355), ("Verpflegung", 770)]


def build_friedrichsdorf(pg, players):
    """Abnahmefall Design 9 über die Schnittstelle (admin): 8 BER, 1 BRA, eine Absage; Glimmer verauslagt 5,20 €."""
    coaches = call(pg, "GET", "/api/coaches")["coaches"]
    glimmer = next((c["id"] for c in coaches if c["last_name"] == "Glimmer" and c["first_name"] == "Jost"), None)
    if glimmer is None:
        glimmer = call(pg, "POST", "/api/coaches", {"last_name": "Glimmer", "first_name": "Jost"})["id"]
    tina = next(c["id"] for c in coaches if c["last_name"] == "Training")
    tid = call(pg, "POST", "/api/tournaments", {"title": "A-RLT U11/U13", "place": "Friedrichsdorf", "start_date": "2026-02-27",
                                               "end_date": "2026-03-01", "base_fee_cents": 15000, "account": "Wettkämpfe BER/BRA"})["id"]
    call(pg, "PUT", f"/api/tournaments/{tid}/coaches", {"coach_ids": [tina, glimmer]})
    ber = [p for p in players if p.get("state") == "BER" and p.get("active")]
    bra = [p for p in players if p.get("state") == "BRA" and p.get("active")]
    plan = [(ber[0], {}), (ber[1], {}), (ber[2], {}), (bra[0], {}),
            (ber[3], {"fee_case": "special", "fee_override_cents": 3000, "fee_reason": "nur ein Tag"}),
            (ber[4], {"fee_case": "special", "fee_override_cents": 2250, "fee_reason": "nur ein Tag"}),
            (ber[5], {"fee_case": "special", "fee_override_cents": 7500, "fee_reason": "nachgerückt, nur ein Tag Hotel"}),
            (ber[6], {"fee_case": "special", "fee_override_cents": 7500, "fee_reason": "nachgerückt, nur ein Tag Hotel"}),
            (ber[7], {"fee_case": "cancel", "fee_override_cents": 4100, "fee_reason": "Stornokosten"})]
    for p, extra in plan:
        call(pg, "POST", f"/api/tournaments/{tid}/participants", {"player_id": p["id"], **extra})
    for item, cents in FRIEDRICHSDORF_CARD:
        call(pg, "POST", f"/api/tournaments/{tid}/expenses", {"cost_item": item, "description": item, "amount_cents": cents, "payer_coach_id": None})
    call(pg, "POST", f"/api/tournaments/{tid}/expenses", {"cost_item": "Reisekosten", "description": "Handyticket", "amount_cents": 520, "payer_coach_id": glimmer})
    return tid, [p for p, _ in plan]


PRINT_WORDS = {"abgesagt"}  # feste Begriffe des Ausdrucks (Vermerk), die zufällig auch als Freitext vorkommen
REFERENCE = ["1.458,61 €", "843,50 €", "615,11 €", "1.276,28 €", "182,33 €", "738,06 €", "105,44 €", "538,22 €", "76,89 €"]


def print_view(s, bname):
    """Task 5 (2b): Druckansicht als admin im Abnahmefall Friedrichsdorf. Liefert die ID des Turniers."""
    pg = s.page
    players = call(pg, "GET", "/api/players")["players"]
    tid, used = build_friedrichsdorf(pg, players)
    # Erkennbare private Werte bei einem beteiligten Athleten (Review Focus 5); danach die Liste neu laden.
    year = used[1].get("birth_year") or 2014
    marks = {"sportmed_note": f"Termin 12.12.2026 SpoMedMarke {bname}", "antidoping_note": f"AntiDopingMarke {bname}",
             "email1": f"marke-{bname}@example.org", "phone_player": "0170 5550199", "birth_date": f"{year}-07-19"}
    call(pg, "PUT", f"/api/players/{used[1]['id']}", marks)
    players = call(pg, "GET", "/api/players")["players"]
    check(f"{bname} P3: Marken gespeichert", any(p.get("sportmed_note") == marks["sportmed_note"] for p in players))
    pg.goto(BASE + f"/#/turniere/{tid}")
    expect(pg.locator("section.settlement")).to_be_visible()
    screen = nb(pg.locator("#app").inner_text())
    check(f"{bname} P1: Turnieransicht mit den Referenzwerten", all(v in screen for v in REFERENCE),
          [v for v in REFERENCE if v not in screen])
    pg.get_by_role("button", name="Druckansicht").click()
    expect(pg).to_have_url(re.compile(rf"#/turniere/{tid}/druck$"))
    paper = pg.locator(".print-paper")
    expect(paper).to_be_visible()
    text = nb(paper.inner_text())
    check(f"{bname} P1: Druckansicht mit den Referenzwerten", all(v in text for v in REFERENCE), [v for v in REFERENCE if v not in text])
    check(f"{bname} P1: „Erstattungsbetrag an Glimmer, Jost: 5,20 €“", "Erstattungsbetrag an Glimmer, Jost: 5,20 €" in text, text[-800:])
    check(f"{bname} P2: Kopf, Stammdaten, Konto, Legende",
          all(x in text for x in ["Abrechnung", "Badminton-Verband Berlin-Brandenburg e.V.", "A-RLT U11/U13", "Friedrichsdorf",
                                  "27.02.–01.03.2026", "Wettkämpfe BER/BRA", "LK = Landeskader", "zählend Berlin: 7", "Brandenburg: 1"]), text[:600])
    logo = pg.evaluate("() => fetch('img/bvbb-logo.svg').then((r) => [r.status, r.headers.get('content-type') || ''])")
    check(f"{bname} P2: Logo als Datei", paper.locator('img[src="img/bvbb-logo.svg"]').count() == 1 and logo[0] == 200
          and "svg" in logo[1] and paper.locator("img").evaluate("i => i.complete && i.getBoundingClientRect().width > 0"), logo)
    check(f"{bname} P2: Absage mit Vermerk „abgesagt“ und Fall „Absage“ mit Grund",
          "abgesagt" in text and re.search(r"Absage[^\n]*Stornokosten", text) is not None, text)
    check(f"{bname} P2: Fußzeile mit Version und Ausdruckdatum",
          re.search(r"Turnierabrechnung v\d+\.\d+\.\d+ · Ausdruck vom " + berlin_today().strftime("%d.%m.%Y"), text) is not None, text[-300:])
    # Review Focus 5: nichts Privates
    private = []
    for p in players:
        if p["id"] not in {u["id"] for u in used}:
            continue
        for k in ["email1", "email2", "phone_player", "phone_mother", "phone_father", "sportmed_note", "antidoping_note", "school", "trainer_info"]:
            v = (p.get(k) or "").strip()
            if len(v) >= 4 and v.lower() not in PRINT_WORDS and v in text:
                private.append(k)
        if p.get("birth_date"):
            y, m, d = p["birth_date"].split("-")
            if f"{d}.{m}.{y}" in text:
                private.append("birth_date")
    dates = set(re.findall(r"\b\d{2}\.\d{2}\.\d{4}\b", text)) - {"01.03.2026", berlin_today().strftime("%d.%m.%Y")}
    leaked = [k for k, v in marks.items() if (v if k != "birth_date" else f"19.07.{year}") in text or "Marke" in text]
    check(f"{bname} P3: keine Kontaktdaten, kein Geburtsdatum, kein SpoMed-Text (Review Focus 5)",
          not private and not leaked and "@" not in text and not dates, (private, leaked, dates))
    check(f"{bname} P3: Vermerk „Entwurf, nicht geprüft“ sichtbar", pg.get_by_text("Entwurf, nicht geprüft").first.is_visible())
    check(f"{bname} P4: Dateiname über document.title", pg.title() == "2026-02-27_Friedrichsdorf_A-RLT-U11-U13", pg.title())
    pg.emulate_media(media="print")
    check(f"{bname} P4: Druck – Leiste und Schaltflächen unsichtbar, Vermerk sichtbar",
          not pg.locator(".print-bar").is_visible() and not pg.locator("#bar").is_visible()
          and pg.locator(".draft-mark").is_visible() and not visible_buttons(pg), visible_buttons(pg))
    pg.emulate_media(media="screen")
    # Review Focus 4 und 3 im Ausdruck: Vorschuss größer als Auslagen, dann Zahler kein Betreuer mehr.
    coaches = call(pg, "GET", f"/api/tournaments/{tid}")["tournament"]["coaches"]
    tina = next(c["coach_id"] for c in coaches if c["last_name"] == "Training")
    glimmer = next(c["coach_id"] for c in coaches if c["last_name"] == "Glimmer")
    call(pg, "PUT", f"/api/tournaments/{tid}/coaches/{tina}", {"advance_cents": 10000})
    pg.reload()
    expect(pg.locator(".print-paper")).to_be_visible()
    text = nb(pg.locator(".print-paper").inner_text())
    check(f"{bname} P7: Vorschuss ohne Auslagen – „Rückzahlung an den Verband von Training, Tina: 100,00 €“ (Review Focus 4)",
          "Rückzahlung an den Verband von Training, Tina: 100,00 €" in text and "-100,00" not in text, text[-500:])
    call(pg, "PUT", f"/api/tournaments/{tid}/coaches/{tina}", {"advance_cents": 0})
    call(pg, "PUT", f"/api/tournaments/{tid}/coaches", {"coach_ids": [tina]})
    pg.reload()
    expect(pg.locator(".print-paper")).to_be_visible()
    text = nb(pg.locator(".print-paper").inner_text())
    check(f"{bname} P7: Zahler kein Betreuer mehr – Erstattung bleibt mit Vermerk (Review Focus 3)",
          "Erstattungsbetrag an Glimmer, Jost: 5,20 €" in text and "nicht mehr Betreuer" in text and "davon verauslagt von Glimmer, Jost" in text,
          text[-500:])
    call(pg, "PUT", f"/api/tournaments/{tid}/coaches", {"coach_ids": [tina, glimmer]})
    pg.reload()
    expect(pg.locator(".print-paper")).to_be_visible()
    pg.get_by_role("button", name="Zurück").click()
    expect(pg.locator("section.settlement")).to_be_visible()
    check(f"{bname} P4: nach „Zurück“ alter Titel", pg.title() == "Turnier · BVBB", pg.title())
    # AD3: ohne zählende Köpfe trägt der BVBB den Rest
    nid = call(pg, "POST", "/api/tournaments", {"title": "Nur Absage", "place": "Cottbus", "start_date": "2035-06-01",
                                               "end_date": "2035-06-01", "base_fee_cents": 9000})["id"]
    pg.goto(BASE + f"/#/turniere/{nid}/druck")
    expect(pg.locator(".print-paper")).to_be_visible()
    cells = [c.strip() for c in pg.locator(".print-paper table.split tbody td").all_inner_texts()]
    check(f"{bname} P5: ohne Athleten Berlin und Brandenburg „–“ (Review Focus 2)", cells[1::3] == ["–"] * 3 and cells[2::3] == ["–"] * 3, cells)
    call(pg, "POST", f"/api/tournaments/{nid}/participants", {"player_id": used[0]["id"], "fee_case": "cancel"})
    pg.reload()
    expect(pg.locator(".print-paper")).to_be_visible()
    text = pg.locator(".print-paper").inner_text()
    check(f"{bname} AD3: Druck ohne zählende Köpfe – „Gesamt“ und „BVBB“, keine Länder", bvbb_only(pg.locator(".print-paper table.split"))
          and "Brandenburg:" not in text and "Den Rest trägt der BVBB" in text, text[-900:])
    call(pg, "DELETE", f"/api/tournaments/{nid}")
    return tid


def tournaments_trainer(s, bname):
    """Task 9: Trainer legt ein Turnier an, plant Athleten und Ausgaben. Liefert die ID des Turniers."""
    pg = s.page
    check_money_module(pg, bname)
    tile = pg.locator(".tile", has_text="Turniere")
    check(f"{bname} T2: trainer – Kachel „Turniere“ aktiv", tile.is_enabled())
    tile.click()
    expect(pg.locator(".count")).to_be_visible()
    mine = pg.locator('label[data-filter="mine"] input')
    check(f"{bname} T2: „nur meine“ angehakt und gesperrt", mine.is_checked() and mine.is_disabled())
    year = pg.locator('label[data-filter="year"] select')
    check(f"{bname} T2: Jahresfilter steht auf dem laufenden Jahr", year.input_value() == str(berlin_today().year), year.input_value())

    posts = []
    pg.on("request", lambda r: posts.append(r.url) if r.method == "POST" and r.url.endswith("/api/tournaments") else None)
    dlg = new_tournament(pg, f"A-RLT {bname}", "Friedrichsdorf", "2026-03-01", "2026-02-27", "150,00")
    label = dlg.locator('label[data-field="base_fee"]').inner_text()
    check(f"{bname} T2: Dialog beschriftet „Eigenanteil je Athlet (€)“ wie die Stammdaten (Projektinhaber 03.12.2026)",
          label.startswith("Eigenanteil je Athlet (€)"), label)
    dlg.get_by_role("button", name="Anlegen").click()
    expect(dlg.locator(".msg.err")).to_contain_text("Das Ende liegt vor dem Anfang.")
    check(f"{bname} T3: Ende vor Anfang wird gemeldet (Review Focus 5)", True)
    dlg.locator('label[data-field="start_date"] input').fill("2026-02-27")
    dlg.locator('label[data-field="end_date"] input').fill("2026-03-01")
    dlg.locator('label[data-field="base_fee"] input').fill("12,345")
    dlg.get_by_role("button", name="Anlegen").click()
    expect(dlg.locator(".msg.err")).to_contain_text("Bitte einen Betrag wie 12,50 eingeben.")
    check(f"{bname} T3: „12,345“ wird gemeldet, keine Anfrage (Review Focus 3)", not posts, posts)
    dlg.locator('label[data-field="base_fee"] input').fill("150,00")
    with pg.expect_response(lambda r: r.url.endswith("/api/tournaments") and r.request.method == "POST") as res:
        dlg.get_by_role("button", name="Anlegen").click()
    check(f"{bname} T3: Turnier angelegt", res.value.status == 201, res.value.status)
    tid = res.value.json()["id"]
    expect(pg).to_have_url(re.compile(rf"#/turniere/{tid}$"))
    expect(pg.locator("section.master")).to_be_visible()
    master_layout(pg, bname)
    coaches = pg.locator("section.tcoaches")
    check(f"{bname} T4: Betreuerin Tina eingetragen, ohne „entfernen“ bei sich selbst",
          coaches.locator("tr", has_text="Training, Tina").count() == 1
          and coaches.locator("tr", has_text="Training, Tina").get_by_role("button", name="entfernen").count() == 0)

    # Zwei Athleten aus einem Berliner Verein (Fall „normal“)
    players = pg.evaluate("() => fetch('/api/players').then((r) => r.json())")["players"]
    ber = [p for p in players if p.get("state") == "BER" and p.get("active")][:2]
    names = [f"{p['last_name']}, {p['first_name']}" for p in ber]
    ath = pg.locator("section.athletes")
    for n in names:
        ath.locator("select.pick").select_option(label=n)
        with pg.expect_response(lambda r: "/participants" in r.url and r.request.method == "POST"):
            ath.get_by_role("button", name="Hinzufügen").click()
        expect(ath.locator("tbody tr", has_text=n)).to_have_count(1)
    check(f"{bname} T5: hinzugefügte Athleten sind in der Auswahl ausgeblendet",
          all(ath.locator("select.pick option", has_text=n).count() == 0 for n in names))
    row1 = ath.locator("tbody tr", has_text=names[0])
    row2 = ath.locator("tbody tr", has_text=names[1])
    expect(row1.locator("td.amount")).to_have_text(re.compile(r"^150,00\s€$"))
    with pg.expect_response(lambda r: "/participants/" in r.url and r.request.method == "PUT"):
        row2.locator("select.case").select_option("cancel")
    expect(row2.locator("td.amount")).to_have_text(re.compile(r"^75,00\s€$"))
    check(f"{bname} T5: Absage ergibt 75,00 €", True)
    row2.get_by_role("button", name="Betrag ändern").click()
    row2.locator("input.override-amount").fill("41,00")
    row2.locator("input.override-reason").fill("Stornokosten")
    with pg.expect_response(lambda r: "/participants/" in r.url and r.request.method == "PUT"):
        row2.get_by_role("button", name="Übernehmen").click()
    expect(row2.locator("td.amount")).to_have_text(re.compile(r"^41,00\s€$"))
    check(f"{bname} T5: überschriebener Betrag markiert", "overridden" in (row2.locator("td.amount").get_attribute("class") or "")
          and row2.get_by_role("button", name="zurücksetzen").count() == 1,
          (row2.locator("td.amount").get_attribute("class"), row2.get_by_role("button", name="zurücksetzen").count(), row2.inner_text()))

    # Review Focus 4: Grundbetrag ändern rechnet nur nicht überschriebene neu
    master = pg.locator("section.master")
    master.locator('label[data-field="base_fee"] input').fill("120,00")
    with pg.expect_response(lambda r: r.url.endswith(f"/api/tournaments/{tid}") and r.request.method == "PUT"):
        master.get_by_role("button", name="Stammdaten speichern").click()
    expect(row1.locator("td.amount")).to_have_text(re.compile(r"^120,00\s€$"))
    check(f"{bname} T6: Grundbetrag 120,00 – normal neu, Absage bleibt 41,00 € (Review Focus 4)",
          re.match(r"^41,00\s€$", row2.locator("td.amount").inner_text()) is not None, row2.locator("td.amount").inner_text())

    # Ausgabe mit Zahler „er selbst“
    exp = pg.locator("section.expenses")
    payers = exp.locator('label[data-field="payer"] select option').all_inner_texts()
    check(f"{bname} T7: Zahler nur „Kreditkarte (BVBB)“ und man selbst", payers == ["Kreditkarte (BVBB)", "Training, Tina"], payers)
    exp.locator('label[data-field="cost_item"] select').select_option(label="Reisekosten")
    exp.locator('label[data-field="description"] input').fill("Handyticket")
    exp.locator('label[data-field="amount"] input').fill("5,20")
    exp.locator('label[data-field="payer"] select').select_option(label="Training, Tina")
    with pg.expect_response(lambda r: "/expenses" in r.url and r.request.method == "POST") as res:
        exp.get_by_role("button", name="Ausgabe hinzufügen").click()
    check(f"{bname} T7: Ausgabe gespeichert", res.value.status == 201, res.value.status)
    erow = exp.locator("tbody tr", has_text="Handyticket")
    expect(erow).to_contain_text(re.compile(r"5,20\s€"))
    check(f"{bname} T7: Ausgabe mit Zahler in der Tabelle", "Training, Tina" in erow.inner_text(), erow.inner_text())
    subsidy = tournament_settlement_trainer(pg, bname)

    # Übersicht und Turnier über den Jahreswechsel (Review Focus 5)
    pg.goto(BASE + "/#/turniere")
    row = pg.locator(f'tr[data-id="{tid}"]')
    expect(row).to_be_visible()
    text = row.inner_text()
    check(f"{bname} T2: Zeile mit Termin, Status und Athleten", "27.02.–01.03.2026" in text and "In Abrechnung" in text
          and re.search(r"0 von \d+ bestätigt", text) is not None, text)
    shown = row.locator("td").last.inner_text().strip()
    check(f"{bname} T25: Übersicht zeigt denselben Zuschuss wie die Abrechnung", euro_cents(shown) is not None
          and euro_cents(shown) == euro_cents(subsidy), (shown, subsidy))
    dlg = new_tournament(pg, f"Silvester {bname}", "Cottbus", "2030-12-30", "2031-01-02", "90")
    with pg.expect_response(lambda r: r.url.endswith("/api/tournaments") and r.request.method == "POST") as res:
        dlg.get_by_role("button", name="Anlegen").click()
    sid = res.value.json()["id"]
    expect(pg.locator("section.master")).to_be_visible()
    long_title_and_card_payer(pg, bname)
    silvester_settlement(pg, bname)
    pg.goto(BASE + "/#/turniere")
    year = pg.locator('label[data-filter="year"] select')
    year.select_option("2030")
    expect(pg.locator(f'tr[data-id="{sid}"]')).to_be_visible()
    opts = year.locator("option").evaluate_all("os => os.map((o) => o.value)")
    check(f"{bname} T8: Silvester-Turnier unter 2030, kein Jahr 2031 (Review Focus 5)", "2031" not in opts, opts)
    count = pg.locator(".count").inner_text()
    check(f"{bname} T8: Zählung „n von m Turnieren“", re.fullmatch(r"\d+ von \d+ Turnieren", count) is not None, count)
    pg.locator('label[data-filter="search"] input').fill("Cottbus")
    check(f"{bname} T8: Suche nach Ort", pg.locator(f'tr[data-id="{tid}"]').count() == 0
          and pg.locator(f'tr[data-id="{sid}"]').count() == 1)
    pg.locator(f'tr[data-id="{sid}"]').click()
    expect(pg).to_have_url(re.compile(rf"#/turniere/{sid}$"))
    head = pg.locator(".toolbar", has_text=re.compile("Planung|In Abrechnung")).first
    expect(head).to_be_visible()  # erst lesen, wenn das Turnier geladen ist
    check(f"{bname} T8: künftiges Turnier steht in Planung", "Planung" in head.inner_text(), head.inner_text())
    pg.get_by_role("button", name="Turnier löschen").click()
    with pg.expect_response(lambda r: r.url.endswith(f"/api/tournaments/{sid}") and r.request.method == "DELETE"):
        pg.locator("dialog[open]").get_by_role("button", name="Löschen").click()
    expect(pg.locator(".count")).to_be_visible()
    check(f"{bname} T8: Turnier gelöscht", pg.locator(f'tr[data-id="{sid}"]').count() == 0)
    return tid


def flow_players(pg):
    """Aktive Athleten aus Vereinen mit Nummer: (Berlin, Brandenburg). Fehlen welche (nur im Teillauf), werden sie angelegt."""
    def found():
        clubs = {c["name"]: c for c in call(pg, "GET", "/api/clubs")["clubs"]}
        players = [p for p in call(pg, "GET", "/api/players")["players"] if p.get("active") and clubs.get(p.get("club_name"), {}).get("member_no")]
        return [p for p in players if p.get("state") == "BER"], [p for p in players if p.get("state") == "BRA"]
    ber, bra = found()
    if len(ber) < 8 or not bra:
        for i, club in enumerate(["Berliner SC"] * 8 + ["SC Brandenburg"]):
            call(pg, "POST", "/api/players", {"last_name": f"Ablaufathlet{i}", "first_name": "Kim", "gender": "w", "birth_year": 2014,
                                              "roster_status": "LK", "active": True, "club_name": club})
        ber, bra = found()
    return ber, bra


def flow_setup(pg, bname):
    """Vergangenes Turnier mit Tina und einer Betreuerin ohne Konto, zwei Berliner Athleten und einem Gast (admin)."""
    players = flow_players(pg)[0]
    coaches = call(pg, "GET", "/api/coaches")["coaches"]
    tina = next(c["id"] for c in coaches if c["last_name"] == "Training")
    jana = next((c["id"] for c in coaches if c["last_name"] == "Ablauf"), None) \
        or call(pg, "POST", "/api/coaches", {"last_name": "Ablauf", "first_name": "Jana"})["id"]
    tid = call(pg, "POST", "/api/tournaments", {"title": f"Ablauf-Cup {bname}", "place": "Übungshausen", "start_date": "2026-04-11",
                                               "end_date": "2026-04-12", "base_fee_cents": 6000, "account": "Wettkämpfe BER/BRA"})["id"]
    call(pg, "PUT", f"/api/tournaments/{tid}/coaches", {"coach_ids": [tina, jana]})
    for p in players[:2]:
        call(pg, "POST", f"/api/tournaments/{tid}/participants", {"player_id": p["id"]})
    call(pg, "POST", f"/api/tournaments/{tid}/participants", {"player_id": players[2]["id"], "fee_case": "guest",
                                                              "fee_override_cents": 5000, "fee_reason": "eigener Betrag"})
    return tid, [f"{p['last_name']}, {p['first_name']}" for p in players[:3]]


def flow_texts(pg, bname):
    """Texte ohne DOM: Sperren, Änderungen nach dem Export, fehlende Vereinsnummer."""
    t = pg.evaluate("""async () => {
        const m = await import('/js/tournament-flow.js');
        const row = { kind: 'netxp', name: 'Muster, Kim', old_cents: 6000, new_cents: 6000, old_attended: true, new_attended: true,
          old_club: 'BC Nord', new_club: 'BC Nord', old_member_no: '08-0001', new_member_no: '08-0001' };
        const c = (more) => m.changeText({ ...row, ...more }).replace(/\\u00a0/g, ' ');
        const x = (body, t) => m.exportError({ body }, t);
        return {
          blockers: ['no_submission', 'no_state', 'no_athletes', 'no_coach'].map((b) => m.blockerText(b)),
          frozen: m.blockerText('no_state', 2),
          changes: [c({ new_cents: 3000 }), c({ new_cents: 3000, new_attended: false }), c({ new_cents: null, new_attended: null, new_member_no: null }),
            c({ old_cents: null, old_attended: null, old_member_no: null }), c({ new_member_no: '08-0002' }),
            c({ new_member_no: null, new_club: 'BC Nord' }), c({ kind: 'guests', old_member_no: null, new_member_no: null, new_club: 'TV Süd' })],
          clubs: x({ error: 'member_no_missing', clubs: ['BC Nord'], athletes: [] }),
          athletes: x({ error: 'member_no_missing', clubs: [], athletes: ['Muster, Kim'] }),
          frozenAthletes: x({ error: 'member_no_missing', clubs: [], athletes: ['Muster, Kim'] }, { status: 'checked', revision: 2 }),
        };
    }""")
    check(f"{bname} AB0: Sperren im Wortlaut", t["blockers"] == [
        "Mindestens ein Betreuer muss etwas einreichen.", "Einem Athleten fehlt das Bundesland. Bitte den Verein prüfen.",
        "Es ist kein Athlet eingetragen.", "Es ist kein Betreuer eingetragen."] and "neu hinzufügen" in t["frozen"], t)
    check(f"{bname} AB0: Änderungen nach dem Export", t["changes"] == [
        "Muster, Kim 60,00 € → 30,00 €", "Muster, Kim 60,00 € → 30,00 €, abgesagt", "Muster, Kim 60,00 € → nicht dabei",
        "Muster, Kim nicht dabei → 60,00 €", "Muster, Kim BC Nord (08-0001) → BC Nord (08-0002)",
        "Muster, Kim BC Nord (08-0001) → keinem Verein mit Nummer zugeordnet", "Muster, Kim BC Nord → TV Süd"], t["changes"])
    check(f"{bname} AB0: fehlende Nummer nennt Verein oder Athlet mit Ausweg", "BC Nord" in t["clubs"] and "Muster, Kim" not in t["clubs"]
          and "wieder in Abrechnung" in t["frozenAthletes"] and "neu hinzufügen" in t["frozenAthletes"] and "wieder in Abrechnung" not in t["athletes"]
          and "Muster, Kim" in t["athletes"] and "anderer Landesverband" in t["athletes"], (t["clubs"], t["athletes"]))


def tournament_flow(browser, bname):
    """Bestätigen, prüfen, exportieren (Plan 2c, Task 5): AB1 bis AB8."""
    admin = Session(browser, bname, "Ada Verwaltung")
    tid, names = flow_setup(admin.page, bname)
    flow_texts(admin.page, bname)
    path = f"/api/tournaments/{tid}"
    today = berlin_today().strftime("%d.%m.%Y")

    def open_list(s):
        s.page.goto(BASE + "/#/turniere")
        s.page.locator('label[data-filter="year"] select').select_option("2026")

    def open_flow(s):
        open_list(s)
        expect(s.page.locator(f'tr[data-id="{tid}"]')).to_be_visible()
        s.page.goto(BASE + f"/#/turniere/{tid}")
        expect(s.page.locator("section.flow")).to_be_visible()
        return s.page.locator("section.flow")

    def press(pg, button, part, method="POST"):
        """Klickt und wartet auf die Antwort und die danach neu geladene Ansicht."""
        with pg.expect_response(lambda r: r.url.endswith(path) and r.request.method == "GET"):
            with pg.expect_response(lambda r: part in r.url and r.request.method == method) as res:
                button.click()
        return res.value

    editable = "#app input:not([disabled]), #app select:not([disabled]), #app textarea:not([disabled])"
    texts = lambda flow: flow.locator("button").all_inner_texts()

    # ---- AB1, AB2: Trainerin
    tina = Session(browser, bname, "Tina Training")
    pg = tina.page
    flow = open_flow(tina)
    me, other = flow.locator("tr", has_text="Training, Tina"), flow.locator("tr", has_text="Ablauf, Jana")
    check(f"{bname} AB2: eigene Zeile und fremde Zeile bieten nur Erlaubtes", me.locator("button").all_inner_texts() == [
        "Meine Eingaben sind vollständig", "Reicht nichts ein"] and other.locator("button").all_inner_texts() == ["Reicht nichts ein"]
          and "offen" in me.inner_text(), texts(flow))
    check(f"{bname} AB6: Trainerin ohne Prüf- und Export-Schaltflächen", len(texts(flow)) == 3, texts(flow))
    press(pg, me.get_by_role("button", name="Reicht nichts ein"), "/confirmation", "PUT")
    expect(me).to_contain_text("reicht nichts ein (festgehalten durch Tina Training)")
    press(pg, other.get_by_role("button", name="Reicht nichts ein"), "/confirmation", "PUT")
    expect(flow.locator(".blocker")).to_have_text("Mindestens ein Betreuer muss etwas einreichen.")
    check(f"{bname} AB2: niemand reicht ein – Sperre genannt, Status bleibt", "In Abrechnung" in pg.locator(".toolbar .count").first.inner_text())
    for row in (me, other):
        press(pg, row.get_by_role("button", name="Zurücknehmen"), "/confirmation", "PUT")
        expect(row).to_contain_text("offen")

    # AB8: veraltete Ansicht – die Verwaltung hat Jana schon bestätigt, Tina darf das nicht ersetzen
    jana = next(c["coach_id"] for c in call(pg, "GET", path)["tournament"]["coaches"] if c["last_name"] == "Ablauf")
    call(admin.page, "PUT", f"{path}/coaches/{jana}/confirmation", {"confirmation": "submitted"})
    other.get_by_role("button", name="Reicht nichts ein").click()
    expect(other).to_contain_text(f"bestätigt durch Ada Verwaltung am {today}")
    check(f"{bname} AB8: fremde Bestätigung – Meldung und aktuelle Ansicht", "Stand hat sich geändert" in pg.locator("#flash").inner_text()
          and other.locator("button").count() == 0, (pg.locator("#flash").inner_text(), other.inner_text()))
    # Genau diese eine 403 ist gewollt und zählt nicht als Konsolenfehler (Firefox meldet sie nicht).
    wanted = [e for e in tina.errors if "status of 403" in e]
    check(f"{bname} AB8: nur die eine abgelehnte Anfrage", len(wanted) <= 1, wanted)
    tina.errors = [e for e in tina.errors if e not in wanted]
    call(admin.page, "PUT", f"{path}/coaches/{jana}/confirmation", {"confirmation": None})
    flow = open_flow(tina)
    me, other = flow.locator("tr", has_text="Training, Tina"), flow.locator("tr", has_text="Ablauf, Jana")

    # Nicht gespeicherte Ausgabe: Rückfrage statt stillem Verlust
    pg.locator("section.expenses label[data-field='description'] input").fill("Parkschein")
    me.get_by_role("button", name="Meine Eingaben sind vollständig").click()
    warn = pg.locator("dialog[open]")
    expect(warn).to_contain_text("nicht gespeichert")
    warn.get_by_role("button", name="Abbrechen").click()
    expect(warn).to_have_count(0)
    check(f"{bname} AB2: Warnung vor nicht gespeicherter Ausgabe, Eingabe bleibt",
          pg.locator("section.expenses label[data-field='description'] input").input_value() == "Parkschein" and "offen" in me.inner_text())
    pg.locator("section.expenses label[data-field='description'] input").fill("")

    # AB8: Doppelklick löst nur eine Anfrage aus
    sent = []
    pg.on("request", lambda r: sent.append(r.url) if r.method == "PUT" and r.url.endswith("/confirmation") else None)
    me.get_by_role("button", name="Meine Eingaben sind vollständig").dblclick()
    expect(me).to_contain_text(f"bestätigt am {today}")
    pg.wait_for_timeout(300)
    check(f"{bname} AB8: Doppelklick bestätigt einmal", len(sent) == 1, sent)
    check(f"{bname} AB2: bestätigt – Ausgaben und Vorschuss gesperrt mit Hinweis", pg.locator(".expense-form").count() == 1
          and pg.locator("section.expenses .locked").count() == 1 and pg.locator("input.advance").count() == 0,
          (pg.locator(".expense-form").count(), pg.locator("section.expenses .locked").count()))
    open_list(tina)
    row = pg.locator(f'tr[data-id="{tid}"]')
    expect(row).to_be_visible()
    check(f"{bname} AB1: Übersicht zeigt „1 von 2 bestätigt“", "1 von 2 bestätigt" in row.inner_text(), row.inner_text())

    # ---- AB3: der Letzte bestätigt
    flow = open_flow(tina)
    other = flow.locator("tr", has_text="Ablauf, Jana")
    press(pg, other.get_by_role("button", name="Reicht nichts ein"), "/confirmation", "PUT")
    expect(pg.locator(".toolbar .count").first).to_contain_text("Zur Prüfung")
    check(f"{bname} AB3: zur Prüfung – alles nur lesend, keine Schaltflächen im Ablauf", pg.locator(editable).count() == 0
          and flow.locator("button").count() == 0, (pg.locator(editable).count(), texts(flow)))

    # ---- AB4: Prüfer gibt zurück
    paul = Session(browser, bname, "Paul Prüfer")
    pp = paul.page
    pf = open_flow(paul)
    dlg = pp.locator("dialog[open]")
    posts = []
    pp.on("request", lambda r: posts.append(r.url.rsplit("/", 1)[1]) if r.method == "POST" else None)
    pf.get_by_role("button", name="Zurückgeben").click()
    dlg.get_by_role("button", name="Turnier zurückgeben").click()
    expect(dlg.locator(".msg.err")).to_be_visible()
    dlg.locator("textarea").fill("   ")
    dlg.get_by_role("button", name="Turnier zurückgeben").click()
    check(f"{bname} AB4: ohne Kommentar keine Anfrage", dlg.count() == 1 and not posts, posts)
    comment = "Beleg <b>fehlt</b>\nbitte „Bahn“ prüfen"
    dlg.locator("textarea").fill(comment)
    press(pp, dlg.get_by_role("button", name="Turnier zurückgeben"), "/return")
    expect(pf.locator(".return-comment")).to_be_visible()
    check(f"{bname} AB4: Kommentar steht oben, als Text", pf.locator(".return-comment").inner_text() == "Zurückgegeben: " + comment
          and pp.locator("#app section").first.get_attribute("class") == "panel flow", pf.locator(".return-comment").inner_text())
    check(f"{bname} AB4: Bestätigungen aufgehoben", pf.locator("tr", has_text="offen").count() == 2, pf.inner_text())

    # ---- AB5: Prüfer bestätigt für andere, prüft und öffnet wieder
    press(pp, pf.get_by_role("button", name="Für Tina Training bestätigen"), "/confirmation", "PUT")
    expect(pf.locator("tr", has_text="Training, Tina")).to_contain_text(f"bestätigt durch Paul Prüfer am {today}")
    press(pp, pf.locator("tr", has_text="Ablauf, Jana").get_by_role("button", name="Reicht nichts ein"), "/confirmation", "PUT")
    pf.get_by_role("button", name="Als geprüft markieren").click()
    dlg.get_by_role("button", name="Abbrechen").click()
    expect(dlg).to_have_count(0)
    check(f"{bname} AB5: Abbrechen prüft nicht", "check" not in posts, posts)
    # Hängende Anfrage: Der Dialog bleibt offen, der Fehler ist sichtbar
    held = []
    pp.route("**/check", lambda r: held.append(r))
    pf.get_by_role("button", name="Als geprüft markieren").click()
    dlg.get_by_role("button", name="Geprüft", exact=True).click()
    for _ in range(100):
        if held:
            break
        pp.wait_for_timeout(50)
    pp.keyboard.press("Escape")
    still_open = dlg.count() == 1 and dlg.get_by_role("button", name="Abbrechen").is_disabled()
    held[0].fulfill(status=422, content_type="application/json", body='{"error":"invalid"}')
    expect(dlg.locator(".msg.err")).to_be_visible()
    check(f"{bname} AB8: Esc während der Anfrage schließt nicht, Fehler steht im Dialog", still_open, still_open)
    pp.unroute("**/check")
    dlg.get_by_role("button", name="Abbrechen").click()
    expect(dlg).to_have_count(0)
    posts.clear()
    pf.get_by_role("button", name="Als geprüft markieren").click()
    dlg.get_by_role("button", name="Geprüft", exact=True).dblclick()
    expect(pf.locator(".reviewed")).to_have_text(f"Geprüft durch Paul Prüfer am {today}.")
    check(f"{bname} AB5: geprüft mit Name und Datum, Doppelklick nur eine Anfrage", posts.count("check") == 1
          and pf.get_by_role("button", name="Zurückgeben").count() == 0, posts)
    pf.get_by_role("button", name="Wieder öffnen").click()
    dlg.locator("textarea").fill("Rechnung nachgereicht")
    dlg.get_by_role("button", name="Turnier öffnen").dblclick()
    expect(pf.locator(".return-comment")).to_have_text("Wieder geöffnet: Rechnung nachgereicht")
    check(f"{bname} AB5: wieder geöffnet, in Abrechnung, Doppelklick nur eine Anfrage", "In Abrechnung" in pp.locator(".toolbar .count").first.inner_text()
          and posts.count("reopen") == 1, posts)

    # ---- AB7: Export
    # Während der Anfrage ist der ganze Abschnitt gesperrt (sonst ginge ein zweiter Schritt still verloren)
    waiting = []
    pp.route("**/exports", lambda r: waiting.append(r))
    with pp.expect_download() as dl:
        pf.get_by_role("button", name="Liste für netXP").dblclick()
        for _ in range(100):
            if waiting:
                break
            pp.wait_for_timeout(50)
        blocked = pf.locator("button").evaluate_all("bs => bs.length > 0 && bs.every((b) => b.disabled)")
        pp.unroute("**/exports")
        waiting[0].continue_()
    check(f"{bname} AB8: laufender Export sperrt den Abschnitt, Doppelklick lädt einmal", blocked and len(waiting) == 1, (blocked, len(waiting)))
    expect(pf.locator("button:disabled")).to_have_count(0)
    with open(dl.value.path(), encoding="utf-8", newline="") as f:
        csv = f.read()
    check(f"{bname} AB7: netXP-Datei mit BOM, zwei Athleten, ohne Gast", dl.value.suggested_filename == "netXP_2026-04-11_Übungshausen.csv"
          and csv.startswith("\ufeff") and all(n in csv for n in names[:2]) and names[2] not in csv and csv.count("\r\n") == 3,
          (dl.value.suggested_filename, csv))
    with pp.expect_download() as dl:
        press(pp, pf.get_by_role("button", name="Gastspieler (von Hand abrechnen)"), "/exports")
    with open(dl.value.path(), encoding="utf-8") as f:
        check(f"{bname} AB7: Gastspieler in eigener Datei", names[2] in f.read())
    pf = open_flow(paul)
    check(f"{bname} AB7: ohne Änderung kein Hinweis", pf.locator(".export-changes").count() == 0)
    before = posts.count("exports")
    pf.get_by_role("button", name="Liste für netXP").click()
    expect(dlg).to_contain_text(f"Zuletzt exportiert am {today}. Noch einmal exportieren?")
    dlg.get_by_role("button", name="Abbrechen").click()
    check(f"{bname} AB7: erneuter Export fragt nach", posts.count("exports") == before, posts)
    first = next(p for p in call(admin.page, "GET", path)["tournament"]["participants"] if f"{p['last_name']}, {p['first_name']}" == names[0])
    call(admin.page, "PUT", f"{path}/participants/{first['id']}", {"fee_override_cents": 3000, "fee_reason": "nur ein Tag"})
    pf = open_flow(paul)
    hint = pf.locator(".export-changes")
    expect(hint).to_be_visible()
    check(f"{bname} AB7: Hinweis nennt alten und neuen Betrag", nb(hint.inner_text()) == f"Nach dem netXP-Export geändert: {names[0]} 60,00 € → 30,00 €",
          hint.inner_text())
    for width in (375, 768):  # voller Abschnitt: Schaltflächen je Betreuer, Kommentar, Hinweis, Export
        pp.set_viewport_size({"width": width, "height": 900})
        check(f"{bname} AB8: in Abrechnung kein Überlauf bei {width} px", no_overflow(pp) and pf.locator("td.do button").count() >= 3)
        if bname != "webkit":  # siehe shot() in planning_import
            pf.screenshot(path=os.path.join(OUT, f"{bname}-ablauf-offen-{width}.png"))
    pp.set_viewport_size({"width": 1280, "height": 900})
    pf.get_by_role("button", name="Liste für netXP").click()
    with pp.expect_download():
        press(pp, dlg.get_by_role("button", name="Exportieren"), "/exports")
    expect(pf.locator(".export-changes")).to_have_count(0)
    check(f"{bname} AB7: nach neuem Export kein Hinweis mehr", True)

    # Veralteter Stand: jemand anderes war schneller
    call(admin.page, "PUT", f"{path}/coaches/{call(admin.page, 'GET', path)['tournament']['coaches'][0]['coach_id']}/confirmation", {"confirmation": "submitted"})
    call(admin.page, "PUT", f"{path}/coaches/{call(admin.page, 'GET', path)['tournament']['coaches'][1]['coach_id']}/confirmation", {"confirmation": "submitted"})
    pf.get_by_role("button", name="Für Tina Training bestätigen").click()
    expect(pp.locator(".toolbar .count").first).to_contain_text("Zur Prüfung")
    check(f"{bname} AB8: veraltete Ansicht wird mit Meldung neu geladen", "anderen Status" in pp.locator("#flash").inner_text(), pp.locator("#flash").inner_text())

    # ---- AB8: Breiten
    for width in (375, 768):
        pp.set_viewport_size({"width": width, "height": 900})
        check(f"{bname} AB8: kein Überlauf bei {width} px", no_overflow(pp))
        if bname != "webkit":  # siehe shot() in planning_import
            pf.screenshot(path=os.path.join(OUT, f"{bname}-ablauf-{width}.png"))
    tina.close("ablauf-trainer")
    paul.close("ablauf-pruefer")
    admin.close("ablauf-admin")


def reviewed_print(browser, bname):
    """Ausdruck je Status und dieselben Beträge überall (Plan 2c, Task 6): AD1, AD2 und AD4 im Abnahmefall Friedrichsdorf."""
    admin = Session(browser, bname, "Ada Verwaltung")
    pg = admin.page
    ber, bra = flow_players(pg)
    tid, _ = build_friedrichsdorf(pg, ber + bra)
    path = f"/api/tournaments/{tid}"
    today = berlin_today().strftime("%d.%m.%Y")
    name = "2026-02-27_Friedrichsdorf_A-RLT-U11-U13"
    draft, corrected = "Entwurf, nicht geprüft", f"Korrigierte Fassung 2, ersetzt die Fassung vom {today}"

    def sheet():
        """Druckansicht neu öffnen: Vermerke im Tabellenkopf (steht im Druck auf jeder Seite), Text, Dateiname."""
        pg.goto(BASE + "/#/turniere")
        expect(pg.locator("table.tournaments")).to_be_visible()
        pg.goto(BASE + f"/#/turniere/{tid}/druck")
        expect(pg.locator(".print-paper")).to_be_visible()
        return pg.locator(".print-paper > thead").all_inner_texts(), nb(pg.locator(".print-paper").inner_text()), pg.title()

    def confirm_all():
        for c in call(pg, "GET", path)["tournament"]["coaches"]:
            call(pg, "PUT", f"{path}/coaches/{c['coach_id']}/confirmation", {"confirmation": "submitted"})

    confirm_all()
    marks, text, title = sheet()
    sign = pg.locator(".sign", has_text="sachlich und rechnerisch richtig")
    check(f"{bname} AD1: zur Prüfung – Entwurf, Feld des Prüfers leer", [m.strip() for m in marks] == [draft] and title == name
          and sign.inner_text().strip() == "sachlich und rechnerisch richtig", (marks, title, sign.inner_text()))

    # AD4: Übersicht, Turnier, Ausdruck und netXP-Datei mit denselben Beträgen
    pg.goto(BASE + "/#/turniere")
    pg.locator('label[data-filter="year"] select').select_option("2026")
    shown = nb(pg.locator(f'tr[data-id="{tid}"] td').last.inner_text()).strip()
    pg.goto(BASE + f"/#/turniere/{tid}")
    expect(pg.locator("section.settlement")).to_be_visible()
    screen = nb(pg.locator("#app").inner_text())
    csv = call(pg, "POST", f"{path}/exports", {"kind": "netxp"})["csv"]
    cents = [int(line.split(";")[4].replace(",", "")) for line in csv.strip().split("\r\n")[1:]]
    check(f"{bname} AD4: dieselben Beträge in Übersicht, Turnier, Ausdruck und netXP-Datei", shown == "615,11 €" and all(v in screen and v in text for v in REFERENCE)
          and len(cents) == 9 and sum(cents) == 84350, (shown, [v for v in REFERENCE if v not in screen or v not in text], cents))

    call(pg, "POST", f"{path}/check", {})
    marks, text, title = sheet()
    check(f"{bname} AD1: geprüft – kein Entwurfsvermerk, Name und Datum des Prüfers", draft not in text and "Korrigierte Fassung" not in text and not marks
          and "Ada Verwaltung" in sign.inner_text() and today in sign.inner_text() and title == name, (marks, sign.inner_text(), title))

    call(pg, "POST", f"{path}/reopen", {"comment": "Rechnung nachgereicht"})
    marks, text, title = sheet()
    check(f"{bname} AD2: wieder geöffnet – nur der Entwurfsvermerk", [m.strip() for m in marks] == [draft] and "Korrigierte Fassung" not in text
          and title == name and "Ada Verwaltung" not in text and "nachgereicht" not in text, (marks, title))
    confirm_all()
    call(pg, "POST", f"{path}/check", {})
    marks, text, title = sheet()
    check(f"{bname} AD2: korrigierte Fassung mit Datum der ersetzten, Dateiname mit _Fassung-2", [m.strip() for m in marks] == [corrected]
          and draft not in text and title == name + "_Fassung-2", (marks, title))
    pg.emulate_media(media="print")
    check(f"{bname} AD2: Vermerk im Druck sichtbar, Kopf wiederholt sich", pg.get_by_text(corrected).is_visible()
          and pg.locator(".print-paper > thead").evaluate("e => getComputedStyle(e).display") == "table-header-group")
    pg.emulate_media(media="screen")

    # Zwei verschiedene Prüftage kurz vor Mitternacht UTC: richtiges Feld, Datum in deutscher Zeit
    def two_days(route):
        body = route.fetch().json()
        body["tournament"].update(replaced_checked_at="2026-05-28T22:30:00Z", reviewed_at="2026-06-04T22:30:00Z")
        route.fulfill(json=body)
    pg.route(f"**{path}", two_days)
    marks, text, title = sheet()
    check(f"{bname} AD2: ersetzte Fassung und Prüfung mit eigenem Datum in deutscher Zeit", "vom 29.05.2026" in "".join(marks)
          and "05.06.2026" in sign.inner_text(), (marks, sign.inner_text()))
    pg.unroute(f"**{path}")
    admin.close("ausdruck-geprueft")


def tournament_read_only(s, bname, tid):
    """Task 9: Prüfer sieht das Turnier, alles nur lesend."""
    pg = s.page
    pg.goto(BASE + f"/#/turniere/{tid}")
    expect(pg.locator("section.master")).to_be_visible()
    editable = pg.locator("#app input:not([disabled]), #app select:not([disabled]), #app textarea:not([disabled])").count()
    check(f"{bname} T9: pruefer – Turnier nur lesend", editable == 0
          and pg.get_by_role("button", name="Turnier löschen").count() == 0
          and pg.get_by_role("button", name="Hinzufügen").count() == 0, editable)
    check(f"{bname} T9: pruefer – kein Text „null“ auf der Seite", "null" not in pg.locator("#app").inner_text())
    check(f"{bname} T26: pruefer – Einnahmen, Abrechnung und Erstattungen nur lesend",
          all(pg.locator(f"section.{c}").count() == 1 for c in ["incomes", "settlement", "reimbursements"])
          and pg.get_by_role("button", name="Einnahme hinzufügen").count() == 0
          and pg.get_by_role("button", name="Vorschuss speichern").count() == 0)
    check(f"{bname} T9: pruefer – Athleten und Ausgaben sichtbar",
          pg.locator("section.athletes tbody tr").count() == 2 and pg.locator("section.expenses tbody tr").count() == 1)


def row_name(row):
    """„Name, Vorname“ einer Tabellenzeile."""
    return row.locator("button.name").inner_text() + ", " + row.locator("td.stick2").inner_text()


def panel_read_only(s, bname, who):
    """Seitenleiste ohne Schreibrecht: nur Text, keine Eingaben, kein Speichern (Review Focus 3)."""
    pg = s.page
    side = pg.locator("aside.side")
    pg.locator("table.roster tbody tr").first.click()
    expect(side).to_be_visible()
    check(f"{bname} F23: {who} – Seitenleiste nur lesend", side.locator(".ro").count() > 0 and side.locator("input, select, textarea").count() == 0
          and side.get_by_role("button", name="Speichern").count() == 0, (side.locator(".ro").count(), side.locator("input, select, textarea").count()))
    if who == "basis":
        check(f"{bname} F23: basis – nur Abschnitt Stammdaten", side.locator("h3").all_text_contents() == ["Stammdaten"], side.locator("h3").all_text_contents())
    side.get_by_role("button", name="Schließen").click()
    expect(side).to_be_hidden()


def side_panel(s, bname):
    """Seitenleiste als Kaderpflege: Weiterblättern, Rückfrage, Esc, Neuer Spieler ohne Namen (Review Focus 1 und 2)."""
    pg = s.page
    side = pg.locator("aside.side")
    rows = pg.locator("table.roster tbody tr")
    pg.get_by_role("button", name="Filter zurücksetzen").click()
    lasts = rows.locator("button.name").all_inner_texts()
    j = next(i for i, n in enumerate(lasts) if n != lasts[0])
    rows.nth(j).locator("button.name").click()
    expect(side.locator("h2")).to_have_text(row_name(rows.nth(j)))
    pg.locator('.filters [data-filter="search"] input').fill(lasts[0])
    expect(rows.nth(0).locator("button.name")).to_have_text(lasts[0])
    side.get_by_role("button", name="Nächster").click()
    check(f"{bname} F21: Nächster nach Filterwechsel springt zum ersten", side.locator("h2").inner_text() == row_name(rows.nth(0)),
          (side.locator("h2").inner_text(), row_name(rows.nth(0))))
    pg.locator('.filters [data-filter="search"] input').fill("")
    a, b = row_name(rows.nth(0)), row_name(rows.nth(1))
    rows.nth(0).locator("button.name").click()
    site = side.locator('label[data-field="training_site"] input')
    site.fill("geändert " + bname)
    msgs, puts = [], []
    pg.on("request", lambda r: puts.append(r.url) if r.method == "PUT" and "/api/players/" in r.url else None)
    pg.once("dialog", lambda d: (msgs.append(d.message), d.dismiss()))
    rows.nth(1).locator("button.name").click()
    check(f"{bname} F22: ungespeicherte Änderung – Rückfrage, „Abbrechen“ behält Wert",
          msgs == ["Änderungen verwerfen?"] and side.locator("h2").inner_text() == a and site.input_value() == "geändert " + bname,
          (msgs, side.locator("h2").inner_text(), site.input_value()))
    pg.once("dialog", lambda d: d.accept())
    rows.nth(1).locator("button.name").click()
    expect(side.locator("h2")).to_have_text(b)
    check(f"{bname} F22: „OK“ verwirft und wechselt", not puts, puts)
    side.locator('label[data-field="training_site"] input').fill("noch einmal geändert")
    pg.once("dialog", lambda d: d.accept())
    side.locator('label[data-field="training_site"] input').press("Escape")
    expect(side).to_be_hidden()
    check(f"{bname} F22: Esc schließt (mit Rückfrage bei Änderung)", not puts, puts)
    # Review: ungespeicherte Änderung bei Jahreswechsel und Seitenwechsel, Esc ohne Fokus in der Leiste
    rows.nth(0).locator("button.name").click()
    site = side.locator('label[data-field="training_site"] input')
    site.fill("ungespeichert " + bname)
    year_sel = pg.locator(".ractions select")
    year = year_sel.input_value()
    msgs = []
    pg.once("dialog", lambda d: (msgs.append(d.message), d.dismiss()))
    year_sel.select_option(str(int(year) + 1))
    check(f"{bname} F25: Jahreswechsel mit Änderung fragt, „Abbrechen“ behält Jahr und Wert",
          msgs == ["Änderungen verwerfen?"] and year_sel.input_value() == year and site.input_value() == "ungespeichert " + bname,
          (msgs, year_sel.input_value(), site.input_value()))
    msgs.clear()
    pg.once("dialog", lambda d: (msgs.append(d.message), d.dismiss()))
    pg.get_by_role("button", name="Vereine").click()
    pg.wait_for_timeout(300)
    check(f"{bname} F25: Seitenwechsel mit Änderung fragt, „Abbrechen“ bleibt in der Kaderliste",
          msgs == ["Änderungen verwerfen?"] and pg.evaluate("location.hash") == "#/kader" and site.input_value() == "ungespeichert " + bname,
          (msgs, pg.evaluate("location.hash")))
    pg.locator(".rhead h1").click()
    pg.once("dialog", lambda d: d.accept())
    pg.keyboard.press("Escape")
    expect(side).to_be_hidden()
    check(f"{bname} F27: Esc schließt auch ohne Fokus in der Leiste", True)
    # Tastatur: Fokus beim Öffnen, Weiterblättern und Schließen
    rows.nth(0).locator("button.name").focus()
    pg.keyboard.press("Enter")
    expect(side).to_be_visible()
    active = lambda: pg.evaluate("() => [document.activeElement.tagName, document.activeElement.textContent]")
    check(f"{bname} F26: Öffnen per Tastatur setzt den Fokus auf die Überschrift der Leiste", active() == ["H2", row_name(rows.nth(0))], active())
    side.get_by_role("button", name="Nächster").focus()
    pg.keyboard.press("Enter")
    pg.keyboard.press("Enter")
    check(f"{bname} F26: Nächster zweimal per Tastatur", side.locator("h2").inner_text() == row_name(rows.nth(2))
          and "Nächster" in active()[1], (side.locator("h2").inner_text(), active()))
    side.get_by_role("button", name="Schließen").focus()
    pg.keyboard.press("Enter")
    expect(side).to_be_hidden()
    check(f"{bname} F26: Schließen gibt den Fokus an den Namen in der Tabelle zurück",
          active() == ["BUTTON", rows.nth(2).locator("button.name").inner_text()], active())
    before = pg.locator(".count").inner_text()
    pg.get_by_role("button", name="Neuer Spieler").click()
    expect(side.locator("h2")).to_have_text("Neuer Spieler")
    side.get_by_role("button", name="Speichern").click()
    expect(side.locator("p.msg.err")).to_be_visible()
    check(f"{bname} F24: Neuer Spieler ohne Nachname – Meldung, nichts gespeichert, Leiste offen",
          pg.locator(".count").inner_text() == before and side.is_visible(), (before, pg.locator(".count").inner_text()))
    side.get_by_role("button", name="Schließen").click()
    expect(side).to_be_hidden()


CAL_DIR = "/app/tests/fixtures/calendar"
CAL_YEAR = {"chromium": 2027, "firefox": 2028, "webkit": 2029}


def calendar_file(bname, name, fn=lambda t: t):
    """Kalenderdatei mit eigenem Jahr und eigenen Kennungen je Browser, damit jeder den ganzen Ablauf sieht."""
    i = CAL_YEAR[bname] - 2027
    with open(f"{CAL_DIR}/{name}", encoding="utf-8", newline="") as f:
        text = f.read().replace("2027", str(2027 + i))
    for c in "abABC":
        text = text.replace(c * 8, c * 7 + str(i))
    path = os.path.join(OUT, f"{bname}-{name}")
    with open(path, "w", encoding="utf-8", newline="") as f:
        f.write(fn(text))
    return path


def no_overflow(pg):
    return pg.evaluate("document.documentElement.scrollWidth <= document.documentElement.clientWidth")


def planning_import(s, bname, first):
    """Turnierplanung Task 4: importieren, Dublette entscheiden, von Hand anlegen, Altersklasse ergänzen."""
    pg = s.page
    year = CAL_YEAR[bname]
    tile = pg.locator(".tile", has_text="Turnierplanung")
    check(f"{bname} TP1: lead_coach – Kachel „Turnierplanung“ aktiv", tile.is_enabled())
    tile.click()
    tabs = pg.locator("nav.tabs button")
    expect(tabs).to_have_text(["Turniere importieren", "Turnierplan"])
    expect(pg.locator('nav.tabs button[aria-selected="true"]')).to_have_text("Turniere importieren" if first else "Turnierplan")
    check(f"{bname} TP1: leerer Kalender führt zum Import, sonst zum Turnierplan", True)
    tabs.first.click()
    expect(pg.locator(".cal-source")).to_have_count(2)
    if first:
        check(f"{bname} TP2: Quellen ohne Import „noch kein Import“", pg.locator(".cal-source .last", has_text="noch kein Import").count() == 2)
    check(f"{bname} TP2: Hinweis zu den Turnieren des BVBB", "enthält keine Turniere des BVBB" in pg.locator(".cal-source").first.inner_text())

    field = pg.get_by_label("Kalenderdatei (CSV)")
    box = pg.locator(".cal-import")
    apply = box.get_by_role("button", name="Übernehmen")

    def shot(name):
        """Bild zum Ansehen. Nicht in WebKit: Dort setzt Playwright für das Foto einen Stil ein, den die CSP ablehnt (Konsolenfehler)."""
        if bname != "webkit":
            pg.screenshot(path=os.path.join(OUT, f"{bname}-{name}.png"), full_page=True)

    def upload(path):
        with pg.expect_response(lambda r: "/api/calendar/import" in r.url, timeout=30000) as res:
            field.set_input_files(path)
        return res.value

    def stats():
        return re.sub(r"\s+", " ", box.locator(".stats").inner_text()).strip()

    # Falsche Dateien: verständliche Meldung, keine Vorschau
    bad = {
        "leer": ("", "Die Datei ist leer."),
        "fremd": ("Spalte A;Spalte B\n1;2\n", "Diese Datei ist weder ein DBV-Export noch eine BVBB-Turnierliste."),
        "nummer": (open(calendar_file(bname, "turnierliste.csv"), encoding="utf-8").read().replace("Turnierliste-1", "Turnierliste-2"),
                   "Dieses Format kennt die App noch nicht: BVBB-Turnierliste-2"),
        "spalte": (open(calendar_file(bname, "dbv.csv"), encoding="utf-8").read().replace("End-Datum", "Ende-X", 1), "Es fehlen die Spalten: End-Datum"),
    }
    for key, (text, message) in bad.items():
        path = os.path.join(OUT, f"{bname}-cal-{key}.csv")
        with open(path, "w", encoding="utf-8", newline="") as f:
            f.write(text)
        upload(path)
        expect(box.locator("p.msg.err")).to_contain_text(message)
        check(f"{bname} TP3: Datei „{key}“ – Meldung, keine Vorschau, nichts gespeichert",
              apply.count() == 0 and call(pg, "GET", f"/api/calendar/events?year={year}")["events"] == [])

    # DBV-Export: Vorschau, Filter, übernehmen
    dbv = calendar_file(bname, "dbv.csv")
    res = upload(dbv)
    check(f"{bname} TP4: Vorschau mit dry_run", res.request.post_data_json["dry_run"] is True and res.status == 200, res.status)
    expect(box).to_contain_text("Erkannt: DBV-Export")
    check(f"{bname} TP4: 9 neu, 1 nicht für die Turnierplanung", stats().startswith("9 neu 0 geändert 0 unverändert 0 zu prüfen 1 übersprungen"), stats())
    rows = box.locator("table.cal-items tbody tr")
    check(f"{bname} TP4: alle 10 Zeilen", rows.count() == 10, rows.count())
    box.get_by_role("button", name=re.compile("nicht für die Turnierplanung")).click()
    check(f"{bname} TP4: Filter „nicht für die Turnierplanung“", rows.count() == 1 and "O35" in rows.first.inner_text(), rows.all_inner_texts())
    box.get_by_role("button", name=re.compile("nur neue")).click()
    check(f"{bname} TP4: Filter „nur neue“", rows.count() == 9, rows.count())
    with pg.expect_response(lambda r: "/api/calendar/import" in r.url):
        apply.click()
    expect(box).to_contain_text("Import übernommen")
    expect(pg.locator(".cal-source").first.locator(".last")).to_contain_text("Lena Leitung")
    check(f"{bname} TP4: letzter Import mit Person und Zahl", "9 Turniere" in pg.locator(".cal-source").first.locator(".last").inner_text())

    def open_plan():
        tabs.nth(1).click()
        pg.get_by_label("Jahr").select_option(str(year))
        expect(pg.locator(".count")).to_contain_text(str(year))
        return pg.locator(".cal-event")

    plan = open_plan()
    check(f"{bname} TP5: Turnierplan zeigt 9 Turniere", plan.count() == 9, plan.count())
    text = pg.locator(".cal-list").inner_text()
    check(f"{bname} TP5: Termin, Ort, AK und Meldeschluss", f"30.03.–01.04.{year}" in text and "Musterstadt" in text
          and "U15" in text and f"09.03.{year}" in text, text)

    # Zweite Datei: mögliche Dublette muss entschieden werden
    tabs.first.click()
    liste = calendar_file(bname, "turnierliste.csv")
    upload(liste)
    expect(box).to_contain_text("Erkannt: BVBB-Turnierliste-1, Quelle BEC, Stand 27.12.2026")
    dup = box.locator(".cal-dup")
    check(f"{bname} TP6: Dublette zeigt beide Turniere", dup.count() == 1 and "YONEX Muster Cup" in dup.inner_text()
          and "12. Int. Muster-Cup" in dup.inner_text(), dup.all_inner_texts())
    check(f"{bname} TP6: „Übernehmen“ gesperrt, eine Entscheidung offen", apply.is_disabled() and "1 Entscheidung" in box.locator(".actions").inner_text())
    shot("planung-dublette")
    dup.get_by_role("button", name="ist ein anderes Turnier").click()
    check(f"{bname} TP6: nach der Entscheidung frei", apply.is_enabled())
    dup.get_by_role("button", name="ist dasselbe Turnier").click()
    check(f"{bname} TP6: Entscheidung lässt sich ändern", dup.locator('button[aria-pressed="true"]').all_inner_texts() == ["ist dasselbe Turnier"])
    with pg.expect_response(lambda r: "/api/calendar/import" in r.url) as sent:
        apply.click()
    check(f"{bname} TP6: Entscheidung gesendet", [d["action"] for d in sent.value.request.post_data_json["decisions"]] == ["merge"])
    expect(box).to_contain_text("Import übernommen")
    check(f"{bname} TP6: 5 neu, 1 zusammengeführt", "5 neu" in stats() and "1 zusammengeführt" in stats(), stats())

    # Altersklasse fehlt: U15 ergänzen
    todo = pg.locator(".cal-noclass")
    row = todo.locator("tr", has_text=f"Muster Youth Games {year}")
    expect(row).to_have_count(1)
    row.get_by_role("button", name="Bearbeiten").click()
    dlg = pg.locator("dialog")
    dlg.get_by_label("U15").check()
    with pg.expect_response(lambda r: "/api/calendar/events/" in r.url and r.request.method == "PUT") as put:
        dlg.get_by_role("button", name="Speichern").click()
    check(f"{bname} TP7: nur die Altersklasse gesendet", put.value.request.post_data_json == {"classes": ["U15"]}, put.value.request.post_data)
    expect(todo.locator("tr", has_text=f"Muster Youth Games {year}")).to_have_count(0)
    check(f"{bname} TP7: verschwindet aus „Altersklasse fehlt“", True)

    # Von Hand anlegen, prüfen, löschen
    pg.get_by_role("button", name="Turnier von Hand anlegen").click()
    dlg.get_by_role("button", name="Anlegen").click()
    expect(dlg.locator("p.msg.err")).to_be_visible()
    check(f"{bname} TP8: Pflichtfelder markiert, nichts gespeichert",
          sorted(dlg.locator("[data-field].bad").evaluate_all("ls => ls.map((l) => l.dataset.field)")) == ["classes", "end_date", "start_date", "title"])
    shot("planung-dialog")
    dlg.get_by_label("Name").fill(f"Händisches Üben {year}")
    dlg.get_by_label("von").fill(f"{year}-08-14")
    dlg.get_by_label("bis").fill(f"{year}-08-13")
    dlg.get_by_label("U13").check()
    dlg.get_by_role("button", name="Anlegen").click()
    expect(dlg.locator("p.msg.err")).to_contain_text("Das Ende liegt vor dem Anfang.")
    dlg.get_by_label("von").fill("0027-08-14")
    dlg.get_by_role("button", name="Anlegen").click()
    expect(dlg.locator('[data-field="start_date"]')).to_contain_text("Jahr vierstellig")
    check(f"{bname} TP8: Jahr 0027 wird abgelehnt", True)
    dlg.get_by_label("von").fill(f"{year}-08-14")
    dlg.get_by_label("bis").fill(f"{year}-08-15")
    # Halb ausgefülltes Datum (WebKit unter Linux meldet es nicht, dort nicht prüfbar)
    deadline = dlg.get_by_label("Meldeschluss")
    deadline.focus()
    pg.keyboard.type("12")
    pg.keyboard.press("Tab")
    if deadline.evaluate("i => i.validity.badInput"):
        dlg.get_by_role("button", name="Anlegen").click()
        expect(dlg.locator('[data-field="entry_deadline"]')).to_contain_text("Datum unvollständig")
        check(f"{bname} TP8: unvollständiger Meldeschluss wird gemeldet", True)
    else:
        check(f"{bname} TP8: unvollständiges Datum nur in WebKit nicht prüfbar", bname == "webkit")
    deadline.fill(f"{year}-07-20")
    dlg.get_by_role("button", name="Anlegen").click()
    expect(dlg).to_have_count(0)
    plan = open_plan()
    check(f"{bname} TP8: 9 + 5 + 1 Turniere, das O19-Turnier der Liste beginnt ausgeblendet", plan.count() == 14, plan.count())
    check(f"{bname} TP8: abgesagtes Turnier gekennzeichnet", "abgesagt" in plan.filter(has_text=f"Muster Junior {year}").inner_text())
    plan.filter(has_text="12. Int. Muster-Cup").get_by_role("button", name="Bearbeiten").click()
    check(f"{bname} TP8: importiertes Turnier ohne „Löschen“", dlg.get_by_role("button", name="Löschen").count() == 0)
    dlg.get_by_role("button", name="Abbrechen").click()
    plan.filter(has_text="Händisches Üben").get_by_role("button", name="Bearbeiten").click()
    pg.once("dialog", lambda d: d.accept())
    dlg.get_by_role("button", name="Löschen").click()
    expect(plan).to_have_count(13)
    check(f"{bname} TP8: von Hand angelegtes Turnier gelöscht", True)

    # Kalender ändert sich zwischen Vorschau und Übernehmen: nichts gespeichert, neue Vorschau mit Rückfrage
    def manual(title, day, y=year):
        return call(pg, "POST", "/api/calendar/events", {"title": title, "start_date": f"{y}-09-{day}", "end_date": f"{y}-09-{day + 2}", "classes": ["U15"]})["id"]

    def total():
        return len(call(pg, "GET", f"/api/calendar/events?year={year}")["events"])

    tabs.first.click()
    head, line = open(liste, encoding="utf-8").read().splitlines()[:2]
    late = os.path.join(OUT, f"{bname}-cal-late.csv")
    with open(late, "w", encoding="utf-8") as f:
        f.write(head + "\n" + "".join(
            line.replace("YONEX Muster Cup", name).replace(f"30.03.{year};01.04.{year}", f"{day}.09.{year};{day + 2}.09.{year}")
            .replace("-000000000001", f"-0000000000{nr}") + "\n"
            for name, day, nr in (("Später Cup A", 10, 97), ("Später Cup B", 10, 98), ("Später Cup C", 20, 99))))
    made = [manual("Paralleler Cup X", 10)]
    upload(late)
    expect(dup).to_have_count(2)
    dup.nth(0).get_by_role("button", name="ist dasselbe Turnier").click()
    second = dup.nth(1).get_by_role("button", name="ist dasselbe Turnier")
    check(f"{bname} TP13: ein Turnier der App nur für eine Zeile, mit Begründung", second.is_disabled() and "schon Zeile 2 zugeordnet" in dup.nth(1).inner_text(),
          dup.nth(1).inner_text())
    dup.nth(1).get_by_role("button", name="ist ein anderes Turnier").click()
    pg.set_viewport_size({"width": 390, "height": 900})
    check(f"{bname} TP10: Dubletten bei 390 px ohne Überlauf", no_overflow(pg))
    pg.set_viewport_size({"width": 1280, "height": 900})
    made += [manual("Paralleler Cup Y", 10), manual("Paralleler Cup Z", 20)]
    before = total()
    apply.click()
    expect(box.locator("p.warn").first).to_contain_text("Nichts gespeichert: Der Kalender hat sich inzwischen geändert.")
    check(f"{bname} TP13: nichts gespeichert", total() == before)
    expect(dup).to_have_count(3)
    check(f"{bname} TP13: Zuordnung bleibt, „anderes Turnier“ gilt bei neuem Verdacht nicht weiter",
          dup.locator('button[aria-pressed="true"]').all_inner_texts() == ["ist dasselbe Turnier"] and "Noch 2 Entscheidungen offen" in box.locator(".actions").inner_text(),
          box.locator(".actions").inner_text())

    # Während des Speicherns ist alles gesperrt; bei abgebrochener Verbindung steht nicht „nichts gespeichert“ da
    for n in (1, 2):
        dup.nth(n).get_by_role("button", name="ist ein anderes Turnier").click()
    held = []
    pg.route("**/api/calendar/import", lambda r: held.append(r))
    apply.click()
    pg.wait_for_timeout(300)
    check(f"{bname} TP14: beim Speichern ist alles gesperrt", len(held) == 1 and field.is_disabled() and box.locator("button:enabled:not(.chip)").count() == 0,
          box.locator("button:enabled:not(.chip)").all_inner_texts())
    held[0].abort()
    expect(box.locator(".cal-apply-error")).to_contain_text("Unklar, ob gespeichert wurde")
    pg.unroute("**/api/calendar/import")
    s.errors[:] = [e for e in s.errors if "api/calendar/import" not in e and "ERR_FAILED" not in e and "Load failed" not in e]  # absichtlich abgebrochen
    check(f"{bname} TP14: danach wieder bedienbar", apply.is_enabled() and field.is_enabled())
    box.get_by_role("button", name="Abbrechen").click()

    # Langsame Antwort eines früher gewählten Jahres darf die spätere Auswahl nicht überschreiben
    made.append(manual("Ferner Cup", 10, year + 10))
    open_plan()
    pg.route(f"**/api/calendar/events?year={year + 10}", lambda r: held.append(r))
    pg.get_by_label("Jahr").select_option(str(year + 10))
    pg.wait_for_timeout(200)
    with pg.expect_response(lambda r: r.url.endswith(f"year={year}")):
        pg.get_by_label("Jahr").select_option(str(year))
    held[-1].continue_()
    pg.unroute(f"**/api/calendar/events?year={year + 10}")
    pg.wait_for_timeout(500)
    check(f"{bname} TP5: späte Antwort eines anderen Jahres wird verworfen",
          f"im Jahr {year}" in pg.locator(".count").inner_text() and "Ferner Cup" not in pg.locator(".cal-list").inner_text(), pg.locator(".count").inner_text())
    pg.set_viewport_size({"width": 390, "height": 900})
    check(f"{bname} TP10: Turnierplan bei 390 px ohne Überlauf", no_overflow(pg))
    pg.get_by_role("button", name="Turnier von Hand anlegen").click()
    check(f"{bname} TP10: Dialog bei 390 px ohne Überlauf", dlg.evaluate("d => d.scrollWidth <= d.clientWidth"))
    dlg.get_by_role("button", name="Abbrechen").click()
    pg.set_viewport_size({"width": 1280, "height": 900})
    for event_id in made:
        call(pg, "DELETE", f"/api/calendar/events/{event_id}")
    tabs.first.click()

    # Zweiter Import derselben Datei ändert nichts
    upload(dbv)
    check(f"{bname} TP9: gleiche Datei noch einmal – 9 unverändert", stats().startswith("0 neu 0 geändert 9 unverändert 0 zu prüfen"), stats())
    for width in (768, 390):
        pg.set_viewport_size({"width": width, "height": 900})
        check(f"{bname} TP10: Import bei {width} px ohne Überlauf", no_overflow(pg))
    shot("planung-390")
    pg.set_viewport_size({"width": 1280, "height": 900})
    box.get_by_role("button", name="Abbrechen").click()
    check(f"{bname} TP9: „Abbrechen“ schließt die Vorschau", box.locator(".panel").count() == 0)
    shot("planung")


def planning_players(browser, bname):
    """Erfundene Athleten für --nur-planung (im ganzen Lauf kommen sie aus der Testkaderliste)."""
    s = Session(browser, bname, "Karl Kaderpflege")
    if not call(s.page, "GET", "/api/players?active=all")["players"]:
        for i, year in enumerate([2000, 2010, 2011, 2012, 2013, 2014, 2015, 2016, 2017, 2018, 2019]):
            call(s.page, "POST", "/api/players", {"last_name": f"Übungsathlet{i:02d}", "first_name": "Kim", "gender": "w" if i % 2 else "m",
                                                  "birth_year": year, "roster_status": "LK", "active": True})
    s.close("planung-spieler")


def planning_list(s, bname):
    """Turnierplanung Task 8: filtern, bewerten, vormerken."""
    pg = s.page
    year = CAL_YEAR[bname]
    nord, mitte = "1. Muster-RLT Nord", "1. Muster-RLT Mitte"
    cards = pg.locator(".cal-event")
    card = lambda title: cards.filter(has=pg.locator("h3", has_text=title))
    titles = lambda: cards.locator("h3").all_inner_texts()
    fit = lambda title: re.sub(r"\s+", " ", card(title).locator(".cal-fit").inner_text()).strip()
    listed = lambda query="": {e["title"]: e for e in call(pg, "GET", f"/api/calendar/events?year={year}{query}")["events"]}
    shown_fit = lambda e: str(e["fit_own"]) + (f" +{e['fit_up']}" if e["fit_up"] else "")
    prio = lambda title, n: card(title).get_by_role("button", name=re.compile(f"^Priorität {n},"))
    chip = lambda group, name: pg.get_by_role("group", name=group).get_by_role("button", name=re.compile(name))
    organizer = lambda name: pg.get_by_role("group", name="Veranstalter").get_by_label(re.compile(name))

    def change(action, part="/api/calendar/events/"):
        """Speichern abwarten, danach die neu geladene Liste."""
        with pg.expect_response(lambda r: f"/api/calendar/events?year={year}" in r.url):
            with pg.expect_response(lambda r: part in r.url and r.request.method in ("PUT", "DELETE")) as res:
                action()
        return res.value

    def reload():
        pg.reload()
        expect(pg.locator(".cal-list")).to_be_visible()
        if pg.get_by_label("Jahr").input_value() != str(year):
            with pg.expect_response(lambda r: f"year={year}" in r.url):
                pg.get_by_label("Jahr").select_option(str(year))
        expect(pg.locator(".count")).to_contain_text(str(year))

    pg.locator("nav.tabs button").nth(1).click()
    expect(pg.locator(".cal-list")).to_be_visible()
    if pg.get_by_label("Jahr").input_value() != str(year):
        pg.get_by_label("Jahr").select_option(str(year))
    expect(pg.locator(".count")).to_contain_text(str(year))
    expect(cards).to_have_count(13)

    # Texte zum Meldeschluss, ohne Seite geprüft
    texts = pg.evaluate("""async () => { const { deadlineText } = await import('/js/planning-list.js'); const t = new Date(2027, 0, 10, 23, 30);
        return ['2027-02-01', '2027-01-31', '2027-01-11', '2027-01-10', '2027-01-09', null].map((d) => Object.values(deadlineText(d, t))); }""")
    check(f"{bname} TL9: Meldeschluss ab 21 Tagen vorher hervorgehoben", texts == [
        ["Meldeschluss 01.02.2027", False], ["Meldeschluss 31.01.2027, noch 21 Tage", True], ["Meldeschluss 11.01.2027, morgen", True],
        ["Meldeschluss 10.01.2027, heute", True], ["Meldeschluss 09.01.2027 (vorbei)", False], ["Meldeschluss offen", False]], texts)

    # Filter Altersklasse: Liste und Zahl der Athleten
    everything = listed()
    check(f"{bname} TL1: passende Athleten wie vom Server", fit(nord) == shown_fit(everything[f"{nord} U13/U15"]), fit(nord))
    with pg.expect_response(lambda r: "ak=U13" in r.url):
        chip("Altersklasse", "^U13").click()
    u13 = listed("&ak=U13")
    expect(cards).to_have_count(len(u13))
    check(f"{bname} TL1: Filter U13 – nur Turniere mit U13, Zahl neu gerechnet", sorted(titles()) == sorted(u13)
          and fit(nord) == shown_fit(u13[f"{nord} U13/U15"]) and u13[f"{nord} U13/U15"]["fit_own"] != everything[f"{nord} U13/U15"]["fit_own"], fit(nord))
    with pg.expect_response(lambda r: f"events?year={year}" in r.url):
        chip("Altersklasse", "^Alle").click()
    expect(cards).to_have_count(13)

    # Zwei Altersklassen schnell hintereinander, bevor die erste Antwort da ist
    pg.route("**/api/calendar/events?year=*", lambda r: (pg.wait_for_timeout(200), r.continue_()))
    chip("Altersklasse", "^U09").click()
    chip("Altersklasse", "^U19").click()
    expect(chip("Altersklasse", "^U19")).to_have_attribute("aria-pressed", "true")
    check(f"{bname} TL1: zwei schnelle Klicks auf Altersklassen zählen beide", chip("Altersklasse", "^U09").get_attribute("aria-pressed") == "true")
    pg.unroute("**/api/calendar/events?year=*")
    chip("Altersklasse", "^Alle").click()
    expect(cards).to_have_count(13)

    # Veranstalter: mehrere zugleich, bleibt nach dem Neuladen
    organizer("^DBV").check()
    organizer("^Gruppe Nord").check()
    both = sorted(t for t, e in everything.items() if e["organizer"] in ("DBV", "GRN") and e["priority"] != 5)
    check(f"{bname} TL2: DBV und Gruppe Nord zusammen", sorted(titles()) == both, titles())
    reload()
    check(f"{bname} TL2: Auswahl nach Neuladen noch da", sorted(titles()) == both and organizer("^DBV").is_checked(), titles())
    chip("Veranstalter", "^Alle").click()
    check(f"{bname} TL2: „Alle“ entfernt die Häkchen", cards.count() == 13 and not organizer("^DBV").is_checked() and not organizer("^Gruppe Nord").is_checked())

    # Suche und Sortierung
    pg.get_by_label("Suche").fill("beispielhafen")
    check(f"{bname} TL8: Suche in Name und Ort", sorted(titles()) == sorted(t for t, e in everything.items() if e["place"] == "Beispielhafen"), titles())
    check(f"{bname} TL8: Suchfeld behält den Fokus", pg.get_by_label("Suche").evaluate("i => i === document.activeElement"))
    pg.get_by_label("Suche").fill("")
    pg.get_by_label("Sortierung").select_option("deadline")
    order = [everything[t]["entry_deadline"] or "9" for t in titles()]
    check(f"{bname} TL8: nach Meldeschluss, ohne Meldeschluss zuletzt", order == sorted(order), order)
    pg.get_by_label("Sortierung").select_option("fit")
    order = [everything[t]["fit_own"] for t in titles()]
    check(f"{bname} TL8: nach Zahl der Athleten", order == sorted(order, reverse=True), order)
    pg.get_by_label("Sortierung").select_option("date")

    # Priorität: ausblenden, rückgängig, Filter, zweiter Klick
    marks = pg.locator(".cal-year i")
    check(f"{bname} TL3: Jahresleiste mit einem Kästchen je Turnier, für Vorleseprogramme verborgen",
          marks.count() == 13 and pg.locator('.cal-year[aria-hidden="true"]').count() == 1, marks.count())
    res = change(lambda: prio(nord, 5).click())
    check(f"{bname} TL3: Priorität gespeichert", res.status == 200 and res.request.post_data_json == {"priority": 5})
    expect(card(nord)).to_have_count(0)
    check(f"{bname} TL3: Priorität 5 – aus Liste und Leiste verschwunden", cards.count() == 12 and marks.count() == 12, (cards.count(), marks.count()))
    toast = pg.locator(".cal-toast")
    check(f"{bname} TL3: Meldung nennt das Turnier", nord in toast.inner_text(), toast.inner_text())
    change(lambda: toast.get_by_role("button", name="Rückgängig").click())
    expect(card(nord)).to_have_count(1)
    check(f"{bname} TL3: „Rückgängig“ stellt Priorität 2 wieder her", prio(nord, 2).get_attribute("aria-pressed") == "true" and not toast.is_visible())
    change(lambda: prio(nord, 5).click())
    expect(card(nord)).to_have_count(0)
    chip("Priorität", "^5 ausgeblendet").click()
    expect(card(nord)).to_have_count(1)
    check(f"{bname} TL3: Filter „5 ausgeblendet“ zeigt es", card("Muster International").count() == 1 and marks.count() == 14)
    change(lambda: prio(nord, 5).click())
    check(f"{bname} TL3: zweiter Klick auf dieselbe Zahl setzt auf offen", card(nord).locator('.cal-prio [aria-pressed="true"]').count() == 0)
    change(lambda: prio(nord, 2).click())
    check(f"{bname} TL3: „zuletzt geändert von“ am Knopf", "zuletzt geändert von Lena Leitung" in prio(nord, 2).get_attribute("title"))
    chip("Priorität", "^5 ausgeblendet").click()
    marks.last.click()
    check(f"{bname} TL3: Klick in der Leiste springt zum Turnier", pg.evaluate("document.activeElement.closest('.cal-event')?.querySelector('h3').textContent") == titles()[-1])

    # Überschneidung und Abweichung je Altersklasse
    check(f"{bname} TL7: Priorität 2 und 4 – kein Hinweis", card(nord).locator(".cal-clash").count() == 0)
    change(lambda: prio(mitte, 1).click())
    expect(card(nord).locator(".cal-clash")).to_contain_text(mitte)
    check(f"{bname} TL7: Überschneidung bei beiden genannt", nord in card(mitte).locator(".cal-clash").inner_text())
    toggle = lambda title: card(title).locator("button.cal-open-btn")
    toggle(nord).click()
    expect(card(nord).locator(".cal-details li").first).to_be_visible()
    change(lambda: card(nord).get_by_label("Priorität nur für U13").select_option("4"))
    expect(card(nord).locator(".cal-clash")).to_have_count(0)
    check(f"{bname} TL7: Abweichung hebt die Überschneidung auf und steht am Turnier", "U13 Priorität 4" in card(nord).inner_text())
    change(lambda: card(nord).get_by_label("Priorität nur für U13").select_option(""))
    expect(card(nord).locator(".cal-clash")).to_have_count(1)

    # Vormerken
    event_id = everything[f"{nord} U13/U15"]["id"]
    athletes = call(pg, "GET", f"/api/calendar/events/{event_id}/athletes")
    other = next(a for a in athletes["own"] if a["ak"] == "U13")
    name = f"{other['last_name']}, {other['first_name']}"
    before = fit(nord)
    change(lambda: card(nord).get_by_label(re.compile("^" + re.escape(name))).check())
    expect(card(nord).locator(".cal-nominated")).to_have_text("1 vorgemerkt")
    reload()
    check(f"{bname} TL4: vorgemerkt, nach Neuladen noch da", card(nord).locator(".cal-nominated").inner_text() == "1 vorgemerkt")
    toggle(mitte).click()
    row = card(mitte).locator(".cal-details li").filter(has_text=name)
    expect(row).to_contain_text("Zeitgleich vorgemerkt: 1. Muster-RLT Nord")
    check(f"{bname} TL5: Hinweis am Namen beim zeitgleichen Turnier", True)
    toggle(nord).click()
    expect(card(nord).locator(".cal-details li").first).to_be_visible()
    check(f"{bname} TL4: Häkchen gesetzt, immer nur ein Turnier aufgeklappt", card(nord).get_by_label(re.compile("^" + re.escape(name))).is_checked()
          and pg.locator(".cal-details").count() == 1)
    check(f"{bname} TL6: letztes Jahr der AK getrennt aufgeführt, wenn es dort Athleten gibt ({len(athletes['up'])})",
          (f"Letztes Jahr ihrer AK, können höher spielen: {len(athletes['up'])}" in card(nord).locator(".cal-details").inner_text()) == bool(athletes["up"]))
    extra = athletes["others"][-1]
    extra_name = f"{extra['last_name']}, {extra['first_name']}"
    card(nord).get_by_label("Ausnahme hinzufügen").fill(extra["last_name"].upper())
    res = change(lambda: card(nord).locator(".cal-found").get_by_role("button", name=re.compile(re.escape(extra_name))).click())
    check(f"{bname} TL6: Ausnahme gespeichert", res.status == 200 and res.url.endswith(f"/nominations/{extra['player_id']}"), res.url)
    expect(card(nord).locator(".cal-nominated")).to_have_text("2 vorgemerkt")
    expect(card(nord).locator(".cal-details")).to_contain_text("Ausnahmen: 1")
    check(f"{bname} TL6: Ausnahme ändert die Zahl der passenden nicht", fit(nord) == before, (before, fit(nord)))
    change(lambda: card(nord).get_by_label(re.compile("^" + re.escape(extra_name))).uncheck())
    expect(card(nord).locator(".cal-nominated")).to_have_text("1 vorgemerkt")
    for link in card(nord).locator(".cal-details a").all():
        check(f"{bname} TL6: Link nach außen abgesichert", link.get_attribute("rel") == "noopener noreferrer" and link.get_attribute("target") == "_blank")

    # Fehler beim Speichern: Meldung, Anzeige wie auf dem Server
    pg.route("**/priority", lambda r: r.fulfill(status=409, content_type="application/json", body='{"error":"busy"}'))
    change(lambda: prio(nord, 3).click())
    expect(toast).to_contain_text("Nicht gespeichert")
    check(f"{bname} TL10: Fehlermeldung im sichtbaren Bereich, ohne „Rückgängig“", toast.evaluate(
        "t => { const r = t.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight; }") and toast.locator("button").count() == 0)
    check(f"{bname} TL10: Fehler gemeldet, Priorität unverändert", prio(nord, 2).get_attribute("aria-pressed") == "true")
    pg.unroute("**/priority")

    # Schnell hintereinander bewertet, während das erste Speichern noch läuft: eine Meldung für beide
    held = []

    def release(n):
        """Wartet auf die n-te angehaltene Anfrage und lässt sie laufen."""
        for _ in range(100):
            if len(held) >= n:
                break
            pg.wait_for_timeout(50)
        held[n - 1].continue_()

    small = "Kleine Muster-Rangliste"
    pg.route("**/priority", lambda r: held.append(r))
    prio(nord, 5).click()
    prio(small, 5).click()
    release(1)
    release(2)
    expect(card(small)).to_have_count(0)
    check(f"{bname} TL13: zwei schnelle Bewertungen – beide ausgeblendet, beide genannt", card(nord).count() == 0 and nord in toast.inner_text()
          and small in toast.inner_text(), toast.inner_text())
    pg.unroute("**/priority")
    toast.get_by_role("button", name="Rückgängig").click()
    expect(card(nord)).to_have_count(1)
    expect(card(small)).to_have_count(1)
    check(f"{bname} TL13: „Rückgängig“ holt beide zurück", prio(nord, 2).get_attribute("aria-pressed") == "true"
          and card(small).locator('.cal-prio [aria-pressed="true"]').count() == 0)

    # Zuklappen, während nach dem Vormerken noch geladen wird: bleibt zu
    held.clear()
    if card(nord).locator(".cal-details").count() == 0:
        toggle(nord).click()
    expect(card(nord).locator(".cal-details li").first).to_be_visible()
    pg.route("**/athletes", lambda r: held.append(r))
    card(nord).get_by_label(re.compile("^" + re.escape(name))).uncheck()
    for _ in range(100):
        if held:
            break
        pg.wait_for_timeout(50)
    toggle(nord).click()
    release(1)
    pg.wait_for_timeout(400)
    check(f"{bname} TL14: zugeklapptes Turnier bleibt zu", pg.locator(".cal-details").count() == 0)
    pg.unroute("**/athletes")

    # Nachladen scheitert: Liste bleibt stehen, erneut laden geht
    pg.route(f"**/api/calendar/events?year={year}*", lambda r: r.fulfill(status=409, content_type="application/json", body='{"error":"busy"}'))
    chip("Altersklasse", "^U13").click()
    again = toast.get_by_role("button", name="Erneut laden")
    expect(again).to_be_visible()
    check(f"{bname} TL15: Liste und Filter bleiben beim alten Stand", cards.count() == 13 and chip("Altersklasse", "^Alle").get_attribute("aria-pressed") == "true", cards.count())
    pg.unroute(f"**/api/calendar/events?year={year}*")
    again.click()
    expect(cards).to_have_count(len(u13))
    check(f"{bname} TL15: „Erneut laden“ holt die Auswahl nach", chip("Altersklasse", "^U13").get_attribute("aria-pressed") == "true")
    chip("Altersklasse", "^Alle").click()
    expect(cards).to_have_count(13)

    # Suchen, während ein anderes Jahr lädt: kein Skriptfehler, Anzeige bleibt beim alten Jahr
    far = call(pg, "POST", "/api/calendar/events", {"title": "Ferner Cup", "start_date": f"{year + 10}-09-10", "end_date": f"{year + 10}-09-11", "classes": ["U15"]})["id"]
    reload()
    held.clear()
    pg.route(f"**/api/calendar/events?year={year + 10}*", lambda r: held.append(r))
    pg.get_by_label("Jahr").select_option(str(year + 10))
    pg.get_by_label("Suche").fill("muster")
    check(f"{bname} TL16: Suche während des Ladens", 0 < cards.count() < 13 + 1 and f"im Jahr {year}" in pg.locator(".count").inner_text(), pg.locator(".count").inner_text())
    pg.get_by_label("Suche").fill("")
    release(1)
    expect(cards).to_have_count(1)
    pg.unroute(f"**/api/calendar/events?year={year + 10}*")
    pg.get_by_label("Jahr").select_option(str(year))
    expect(cards).to_have_count(13)
    call(pg, "DELETE", f"/api/calendar/events/{far}")

    # Tastatur: Nach dem Ausblenden bleibt der Fokus in der Liste
    prio(nord, 5).focus()
    change(lambda: pg.keyboard.press("Enter"))
    expect(card(nord)).to_have_count(0)
    check(f"{bname} TL17: Fokus nach dem Ausblenden auf dem nächsten Turnier", pg.evaluate("!!document.activeElement.closest('.cal-event')"))
    change(lambda: toast.get_by_role("button", name="Rückgängig").click())
    expect(card(nord)).to_have_count(1)
    check(f"{bname} TL17: nach „Rückgängig“ auf dem Turnier", nord in pg.evaluate("document.activeElement.closest('.cal-event')?.querySelector('h3').textContent || ''"))
    toggle(nord).click()
    expect(card(nord).locator(".cal-details li").first).to_be_visible()

    for width in (768, 390):
        pg.set_viewport_size({"width": width, "height": 900})
        check(f"{bname} TL11: aufgeklapptes Turnier bei {width} px ohne Überlauf", no_overflow(pg))
        if bname != "webkit":
            pg.screenshot(path=os.path.join(OUT, f"{bname}-plan-{width}.png"), full_page=True)
    pg.set_viewport_size({"width": 1280, "height": 900})
    if bname != "webkit":
        pg.screenshot(path=os.path.join(OUT, f"{bname}-plan.png"), full_page=True)

    planning_handover(s, bname, card, toggle, change, name)
    planning_views(s, bname, name)
    pg.get_by_role("group", name="Ansicht").get_by_role("button", name="Turniere").click()
    expect(pg.locator(".cal-list")).to_be_visible()

    # Ohne Zugriff auf localStorage läuft die Seite trotzdem
    pg.add_init_script("Object.defineProperty(window, 'localStorage', { get() { throw new DOMException('gesperrt', 'SecurityError'); } })")
    reload()
    organizer("^DBV").check()
    check(f"{bname} TL2: ohne Speicher im Browser nutzbar", 0 < cards.count() < 13)


def planning_coach(s, bname):
    """Die Kaderpflege trägt Lena Leitung als Betreuerin ein, sonst darf sie keine Turniere anlegen."""
    karl = Session(s.ctx.browser, bname, "Karl Kaderpflege")
    data = call(karl.page, "GET", "/api/coaches")
    if not any(c["last_name"] == "Leitung" for c in data["coaches"]):
        user = next(u["id"] for u in data["users"] if u["name"] == "Lena Leitung")
        call(karl.page, "POST", "/api/coaches", {"last_name": "Leitung", "first_name": "Lena", "user_id": user})
    karl.close("planung-betreuer")


def planning_handover(s, bname, card, toggle, change, name):
    """Turnierplanung Task 9: Einladungstext und Übergabe an die Turnierabrechnung. Aufgeklappt ist „1. Muster-RLT Nord“."""
    pg = s.page
    nord = card("1. Muster-RLT Nord")
    texts = pg.evaluate("""async () => { const { inviteText, inviteDeadline } = await import('/js/invite.js');
        const e = { title: 'Muster-Cup', place: null, country: 'Deutschland', start_date: '2027-02-13', end_date: '2027-02-14', entry_deadline: '2027-01-19',
          classes: [{ ak: 'U13' }, { ak: 'U15' }], tournament_url: 'https://example.org/t', announcement_url: null };
        const d = inviteDeadline(e, new Date(2026, 11, 27));
        return { limit: [d.getFullYear(), d.getMonth() + 1, d.getDate()], late: inviteDeadline(e, new Date(2027, 0, 15)), same: inviteDeadline(e, new Date(2027, 0, 12, 9)),
          text: inviteText(e, new Date(2026, 11, 27)), lateText: inviteText(e, new Date(2027, 0, 15)), lastDay: inviteText(e, new Date(2027, 0, 19, 22)), past: inviteText(e, new Date(2027, 0, 20)),
          open: inviteText({ ...e, entry_deadline: null, place: 'Probeburg', country: 'Polen', end_date: e.start_date }, new Date(2027, 0, 15)) }; }""")
    check(f"{bname} TU1: Frist sieben Tage vor Meldeschluss, nur in der Zukunft", texts["limit"] == [2027, 1, 12] and texts["late"] is None and texts["same"] is None, texts)
    check(f"{bname} TU1: Text vollständig", texts["text"] == "Hallo zusammen,\n\nwir planen die Teilnahme am Turnier „Muster-Cup“ und möchten euch dazu einladen.\n\n"
          "Termin: Samstag, 13.02.2027 bis Sonntag, 14.02.2027\nOrt: steht noch nicht fest\nAltersklassen: U13, U15\nTurnierseite: https://example.org/t\n\n"
          "Bitte sagt bis Dienstag, 12.01.2027 hier in Spond zu oder ab. Meldeschluss ist am Dienstag, 19.01.2027.\n\n"
          "Treffpunkt, Unterkunft und Eigenanteil teilen wir euch noch mit.\n\nViele Grüße\nEuer Trainerteam", texts["text"])
    check(f"{bname} TU1: zu spät „so schnell wie möglich“, ohne Meldeschluss „möglichst bald“", "so schnell wie möglich" in texts["lateText"]
          and "möglichst bald" in texts["open"] and "Meldeschluss" not in texts["open"] and "Ort: Probeburg, Polen" in texts["open"] and "Termin: Samstag, 13.02.2027\n" in texts["open"])

    check(f"{bname} TU1: Meldeschluss am letzten Tag „ist“, danach „war“", "Meldeschluss ist am Dienstag, 19.01.2027" in texts["lastDay"]
          and "Meldeschluss war am Dienstag, 19.01.2027" in texts["past"], texts["past"])

    if nord.locator(".cal-details").count() == 0:
        toggle("1. Muster-RLT Nord").click()
    box = nord.get_by_label(re.compile("^" + re.escape(name)))
    expect(box).to_be_visible()
    if not box.is_checked():
        change(box.check)
    expect(nord.locator(".cal-nominated")).to_have_text("1 vorgemerkt")
    nord.get_by_role("button", name="Einladungstext für Spond").click()
    area = nord.get_by_label("Einladungstext", exact=True)
    check(f"{bname} TU2: Text nennt das Turnier, aber keinen Namen", "1. Muster-RLT Nord" in area.input_value() and name.split(",")[0] not in area.input_value(), area.input_value())
    names = nord.locator(".cal-names > div").all_inner_texts()
    check(f"{bname} TU2: Namen getrennt vom Text", names == [name], (names, nord.locator(".cal-names").inner_text(), name))
    pg.evaluate("window.copied = []; Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async (t) => { window.copied.push(t); } } })")
    area.fill("Eigener Text")
    nord.get_by_role("button", name="Text kopieren").click()
    expect(pg.locator(".cal-toast")).to_have_text("Text kopiert.")
    nord.get_by_role("button", name="Namen kopieren").click()
    expect(pg.locator(".cal-toast")).to_have_text("Namen kopiert.")
    check(f"{bname} TU2: geänderter Text und Namen getrennt kopiert", pg.evaluate("window.copied") == ["Eigener Text", name])
    pg.evaluate("Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined })")
    nord.get_by_role("button", name="Text kopieren").click()
    expect(pg.locator(".cal-toast")).to_contain_text("markiert")
    change(lambda: nord.get_by_role("button", name=re.compile("^Priorität 3,")).click())
    expect(nord.get_by_role("button", name=re.compile("^Priorität 3,"))).to_have_attribute("aria-pressed", "true")  # Karte ist neu aufgebaut
    check(f"{bname} TU2: eigener Text übersteht das Neuladen der Liste", area.input_value() == "Eigener Text")
    nord.get_by_role("button", name="Neu erzeugen").click()
    check(f"{bname} TU2: „Neu erzeugen“", "Hallo zusammen" in area.input_value())
    for width in (768, 390):
        pg.set_viewport_size({"width": width, "height": 900})
        check(f"{bname} TU2: Einladungstext bei {width} px ohne Überlauf", no_overflow(pg))
    pg.set_viewport_size({"width": 1280, "height": 900})
    if bname != "webkit":
        nord.screenshot(path=os.path.join(OUT, f"{bname}-einladung.png"))

    # Übergabe
    title = nord.locator("h3").inner_text()
    held = []
    pg.route("**/api/tournaments", lambda r: held.append(r))
    start = nord.get_by_role("button", name="In Turnierabrechnung übernehmen")
    start.dblclick()
    pg.wait_for_timeout(300)
    requests = len(held)
    for request in held:
        request.continue_()
    dlg = pg.locator("dialog[open]")
    expect(dlg.first).to_be_visible()
    pg.wait_for_timeout(300)
    check(f"{bname} TU3: Doppelklick öffnet nur einen Dialog", requests == 1 and dlg.count() == 1, (requests, dlg.count()))
    pg.unroute("**/api/tournaments")
    check(f"{bname} TU3: Dialog nennt die Zahl der Vorgemerkten", "Vorgemerkte Athleten: 1." in dlg.inner_text())
    year = CAL_YEAR[bname]
    field = lambda f: dlg.locator(f'label[data-field="{f}"]').locator("input, select")
    before = [field(f).input_value() for f in ("title", "place", "start_date", "end_date")]
    event = next(e for e in call(pg, "GET", f"/api/calendar/events?year={year}")["events"] if e["title"] == title)
    check(f"{bname} TU3: Dialog mit Name, Ort und Termin gefüllt", before == [event[f] or "" for f in ("title", "place", "start_date", "end_date")], before)
    dlg.get_by_role("button", name="Übernehmen").click()
    expect(dlg.locator(".msg.err")).to_be_visible()
    check(f"{bname} TU3: ohne Eigenanteil nicht angelegt", "bad" in (dlg.locator('label[data-field="base_fee"]').get_attribute("class") or ""))
    field("base_fee").fill("45,50")
    field("place").fill("Übungshausen")
    # Wie auf dem Server, wenn die Person nicht in der Betreuerliste steht (dort mit Servertest geprüft)
    pg.route("**/tournament", lambda r: r.fulfill(status=409, content_type="application/json", body='{"error":"no_coach_link"}'))
    dlg.get_by_role("button", name="Übernehmen").click()
    expect(dlg.locator(".msg.err")).to_contain_text("mit keinem Betreuer verknüpft")
    pg.unroute("**/tournament")
    planning_coach(s, bname)
    field("place").fill("")
    dlg.get_by_role("button", name="Übernehmen").click()
    expect(dlg.locator('label[data-field="place"].bad')).to_be_visible()
    check(f"{bname} TU3: Ort ist Pflicht", True)
    field("place").fill("Übungshausen")
    with pg.expect_response(lambda r: r.url.endswith("/tournament") and r.request.method == "POST") as res:
        dlg.get_by_role("button", name="Übernehmen").click()
    result = res.value.json()
    done = pg.locator("dialog[open]", has=pg.locator("h2", has_text="Turnier angelegt"))
    expect(done).to_be_visible()
    check(f"{bname} TU4: Ergebnis genannt", res.value.status == 201 and result["added"] + len(result["skipped"]) == 1
          and all(x["name"] in done.inner_text() for x in result["skipped"]), result)
    expect(nord).to_contain_text("In die Turnierabrechnung übernommen")
    done.get_by_role("button", name="Schließen").click()
    expect(nord.locator("h3")).to_be_focused()
    check(f"{bname} TU4: Fokus danach auf dem Turnier", True)
    expect(nord).to_contain_text("In die Turnierabrechnung übernommen")
    expect(nord.get_by_role("link", name="Turnier öffnen")).to_be_visible()
    check(f"{bname} TU4: Vormerkungen gesperrt, keine zweite Übergabe", box.is_disabled() and nord.get_by_label("Ausnahme hinzufügen").count() == 0
          and nord.get_by_role("button", name="In Turnierabrechnung übernehmen").count() == 0)
    nord.get_by_role("link", name="Turnier öffnen").click()
    expect(pg.locator("body")).to_contain_text("Übungshausen")
    t = call(pg, "GET", f"/api/tournaments/{result['tournament_id']}")["tournament"]
    check(f"{bname} TU4: Link führt in das Turnier", pg.url.endswith(f"#/turniere/{result['tournament_id']}") and t["status"] == "planning"
          and t["title"] == title and t["base_fee_cents"] == 4550 and len(t["participants"]) == result["added"], t["title"])

    # Löschen in der Abrechnung gibt den Plan wieder frei
    call(pg, "DELETE", f"/api/tournaments/{result['tournament_id']}")
    pg.goto(pg.url.split("#")[0] + "#/planung/turniere")
    expect(pg.locator(".cal-list")).to_be_visible()
    if pg.get_by_label("Jahr").input_value() != str(year):
        pg.get_by_label("Jahr").select_option(str(year))
    expect(nord).to_have_count(1)
    check(f"{bname} TU5: nach dem Löschen frei, Vormerkung noch da", "übernommen" not in nord.inner_text() and nord.locator(".cal-nominated").inner_text() == "1 vorgemerkt")


def planning_views(s, bname, name):
    """Turnierplanung Task 10: Ansichten „Athleten“ und „Plan für Eltern“. name ist für „1. Muster-RLT Nord“ vorgemerkt."""
    pg = s.page
    year = CAL_YEAR[bname]
    view = lambda text: pg.get_by_role("group", name="Ansicht").get_by_role("button", name=text)
    events = call(pg, "GET", f"/api/calendar/events?year={year}")["events"]
    athletes = call(pg, "GET", f"/api/calendar/athletes?year={year}")["athletes"]
    full = lambda a: f"{a['last_name']}, {a['first_name']}"
    me = next(a for a in athletes if full(a) == name)
    free = next(a for a in athletes if not a["nominated"])
    nord = next(e for e in events if e["title"].startswith("1. Muster-RLT Nord"))
    junior = next(e for e in events if e["cancelled"])
    # Abgesagt, aber bewertet und vorgemerkt: darf in keinem Plan stehen
    call(pg, "PUT", f"/api/calendar/events/{junior['id']}/priority", {"priority": 1})
    call(pg, "PUT", f"/api/calendar/events/{junior['id']}/nominations/{me['player_id']}")

    def choose_year():
        if pg.get_by_label("Jahr").input_value() != str(year):
            pg.get_by_label("Jahr").select_option(str(year))

    # Athleten
    view("Athleten").click()
    expect(pg).to_have_url(re.compile("#/planung/athleten$"))
    rows = pg.locator(".cal-athlete")
    choose_year()
    expect(rows).to_have_count(len(athletes))
    names = rows.locator("h3").all_inner_texts()
    check(f"{bname} TA1: wer noch nirgends vorgemerkt ist, steht oben", names[-1] == name and names[0] != name, (names[0], names[-1]))
    check(f"{bname} TA1: Zahl der Athleten ohne Vormerkung", f"{len(athletes)} Kaderathleten, {len(athletes) - 1} noch für kein Turnier vorgemerkt" in pg.locator(".count").inner_text(), pg.locator(".count").inner_text())
    mine = rows.filter(has=pg.locator("h3", has_text=name))
    text = mine.inner_text()
    check(f"{bname} TA2: Vormerkungen als Text, abgesagte gekennzeichnet", "Vorgemerkt:" in text and nord["title"] in text and f"{junior['title']} (abgesagt)" in text, text)
    fresh = next(a for a in call(pg, "GET", f"/api/calendar/athletes?year={year}")["athletes"] if a["player_id"] == me["player_id"])
    check(f"{bname} TA2: ein Farbfeld je passendem Turnier", mine.locator(".cal-mark").count() == len(fresh["matching"]) and len(fresh["matching"]) > 0, len(fresh["matching"]))
    mine.locator("summary").click()
    listed = mine.locator("details li").all_inner_texts()
    check(f"{bname} TA2: passende Turniere auch als Text mit Priorität", len(listed) == len(fresh["matching"])
          and all(any(e["title"] in t and "interessant" in t for t in listed) for e in events if e["id"] in fresh["matching"]), listed)
    check(f"{bname} TA2: ohne Vormerkung", "Noch nicht vorgemerkt" in rows.filter(has=pg.locator("h3", has_text=full(free))).inner_text())
    pg.get_by_label("Name", exact=True).fill(me["last_name"].upper())
    check(f"{bname} TA3: Suche nach dem Namen", all(me["last_name"] in n for n in rows.locator("h3").all_inner_texts()) and 0 < rows.count() < len(athletes))
    pg.get_by_label("Name", exact=True).fill("")
    pg.get_by_role("group", name="Altersklasse").get_by_role("button", name=re.compile("^U13")).click()
    expect(rows).to_have_count(sum(a["ak"] == "U13" for a in athletes))
    check(f"{bname} TA3: Filter nach Altersklasse", all("U13" in t for t in rows.all_inner_texts()))
    pg.get_by_role("group", name="Altersklasse").get_by_role("button", name="Alle").click()
    expect(rows).to_have_count(len(athletes))
    for width in (768, 390):
        pg.set_viewport_size({"width": width, "height": 900})
        check(f"{bname} TA4: Athleten bei {width} px ohne Überlauf", no_overflow(pg))
        if bname != "webkit":
            pg.screenshot(path=os.path.join(OUT, f"{bname}-athleten-{width}.png"))
    pg.set_viewport_size({"width": 1280, "height": 900})
    if bname != "webkit":
        pg.screenshot(path=os.path.join(OUT, f"{bname}-athleten.png"))

    # Persönlicher Plan
    today = berlin_today().strftime("%d.%m.%Y")
    notice = "Vorläufige Planung, Änderungen möglich. Verbindlich ist die Einladung in Spond."
    paper = pg.locator(".print-paper")
    others = {a["last_name"] for a in athletes} - {me["last_name"]}
    mine.get_by_role("link", name=re.compile("Plan für Eltern")).click()
    expect(pg).to_have_url(re.compile(rf"#/planung/druck/{me['player_id']}$"))
    expect(paper).to_be_visible()
    text = paper.inner_text()
    check(f"{bname} TE1: persönlicher Plan mit Name, AK, Stand und Hinweis", f"Turnierplan {year}" in text and f"{me['first_name']} {me['last_name']}, {me['ak']}" in text
          and f"Stand {today}" in text and notice in text, text)
    titles = lambda: [t.strip() for t in paper.locator("td.cal-title").all_inner_texts()]
    check(f"{bname} TE1: nur eigene Turniere, ohne abgesagte", titles() == [nord["title"]], titles())
    check(f"{bname} TE1: kein Name anderer Athleten, keine Priorität (Review Focus 5)", not [n for n in others if n in text] and "prio" not in text.lower(), text)
    check(f"{bname} TE2: Dateiname", pg.title() == f"Turnierplan_{year}_{me['last_name']}_{me['first_name']}", pg.title())

    # Allgemeiner Plan
    pg.get_by_label(re.compile("^Plan für")).select_option("")
    expect(pg).to_have_url(re.compile("#/planung/druck$"))
    expect(paper).to_contain_text("Alle Altersklassen")
    expect(pg.get_by_label(re.compile("^Plan für"))).to_be_focused()
    check(f"{bname} TE3: Fokus bleibt auf der Auswahl", True)
    text = paper.inner_text()
    effective = lambda e: [c["ak"] for c in e["classes"] if (c["priority"] or e["priority"]) in (1, 2)]
    want = [e["title"] for e in call(pg, "GET", f"/api/calendar/events?year={year}")["events"] if effective(e) and not e["cancelled"]]
    check(f"{bname} TE3: allgemeiner Plan zeigt Turniere mit Priorität 1 und 2, ohne abgesagte", titles() == want and len(want) > 1, (titles(), want))
    check(f"{bname} TE3: ohne Namen, ohne „Prio“, mit Stand und Hinweis (Review Focus 5)", not [a["last_name"] for a in athletes if a["last_name"] in text]
          and "prio" not in text.lower() and f"Stand {today}" in text and notice in text, text)
    check(f"{bname} TE2: Dateiname ohne Namen", pg.title() == f"Turnierplan_{year}", pg.title())
    pg.emulate_media(media="print")
    check(f"{bname} TE4: im Druck keine Bedienelemente", not visible_buttons(pg) and not any(x.is_visible() for x in pg.locator("select, input, nav").all())
          and not pg.locator("#bar").is_visible() and paper.is_visible(), visible_buttons(pg))
    if bname == "chromium":
        pg.pdf(path=os.path.join(OUT, "turnierplan.pdf"), prefer_css_page_size=True)
        # Mehrere Blätter zum Ansehen: Stand und Hinweis stehen auf jedem (S9)
        paper.locator(".print-body tbody").evaluate("b => { const rows = [...b.children]; for (let i = 0; i < 20; i++) b.append(...rows.map((r) => r.cloneNode(true))); }")
        pg.pdf(path=os.path.join(OUT, "turnierplan-lang.pdf"), prefer_css_page_size=True)
    pg.emulate_media(media="screen")
    pg.get_by_role("group", name="Altersklasse").get_by_role("button", name=re.compile("^U13")).click()
    expect(paper).to_contain_text("Altersklasse U13")
    check(f"{bname} TE3: nur für U13", titles() == [e["title"] for e in events if "U13" in effective(e) and not e["cancelled"]], titles())
    pg.get_by_role("group", name="Altersklasse").get_by_role("button", name="Alle").click()
    for width in (768, 390):
        pg.set_viewport_size({"width": width, "height": 900})
        check(f"{bname} TE5: Plan bei {width} px ohne Überlauf", no_overflow(pg))
        if bname != "webkit":
            pg.screenshot(path=os.path.join(OUT, f"{bname}-eltern-{width}.png"))
    pg.set_viewport_size({"width": 1280, "height": 900})

    # Turnier ohne Altersklasse, Fehler beim Jahreswechsel, späte Antwort. Das Jahr danach gibt es nur in dieser Seite.
    mode = {"next": "fail"}

    def patched(route):
        late = f"year={year + 1}" in route.request.url
        if late and mode["next"] == "fail":
            route.fulfill(status=409, json={"error": "conflict"})
            return
        if late:
            pg.wait_for_timeout(700)
        answer = route.fetch()
        data = answer.json()
        data["years"] = [year, year + 1]
        data["events"].append({**nord, "id": 999999, "title": "Muster ohne AK", "classes": [], "priority": 1, "cancelled": False})
        route.fulfill(response=answer, json=data)

    pg.route("**/api/calendar/events?*", patched)
    view("Athleten").click()
    expect(rows).to_have_count(len(athletes))
    view("Plan für Eltern").click()
    expect(paper).to_be_visible()
    check(f"{bname} TE3: Turnier ohne Altersklasse steht im allgemeinen Plan", titles() == want + ["Muster ohne AK"], titles())
    pg.get_by_label("Jahr").select_option(str(year + 1))
    expect(pg.locator("#flash")).to_be_visible()
    check(f"{bname} TE7: Fehler beim Jahreswechsel lässt den Plan stehen", paper.is_visible() and pg.get_by_label("Jahr").input_value() == str(year))
    view("Athleten").click()
    expect(rows).to_have_count(len(athletes))
    pg.get_by_label("Jahr").select_option(str(year + 1))
    expect(pg.get_by_label("Jahr")).to_have_value(str(year))
    check(f"{bname} TE7: Fehler beim Jahreswechsel lässt die Athleten stehen", rows.count() == len(athletes))
    mode["next"] = "slow"
    pg.get_by_label("Jahr").select_option(str(year + 1))
    view("Turniere").click()
    expect(pg.locator(".cal-list")).to_be_visible()
    pg.wait_for_timeout(1500)
    view("Plan für Eltern").click()
    expect(paper).to_be_visible()
    check(f"{bname} TE7: späte Antwort einer verlassenen Ansicht ändert das Jahr nicht", f"Turnierplan {year}" in paper.inner_text() and f"Turnierplan {year + 1}" not in paper.inner_text())
    pg.unroute("**/api/calendar/events?*")

    # Ohne Vormerkung, unbekannte Nummer, Titel nach dem Verlassen
    pg.get_by_label(re.compile("^Plan für")).select_option(str(free["player_id"]))
    expect(paper).to_contain_text("Noch für kein Turnier vorgemerkt.")
    check(f"{bname} TE6: Athlet ohne Vormerkung", titles() == [] and free["last_name"] in paper.inner_text())
    pg.goto(BASE + "/#/planung/druck/999999")
    expect(pg.locator("#app .msg.err")).to_contain_text("nicht gefunden")
    check(f"{bname} TE6: unbekannte Nummer ohne Blatt", paper.count() == 0)
    view("Turniere").click()
    expect(pg.locator(".cal-list")).to_be_visible()
    check(f"{bname} TE2: Titel der Seite wiederhergestellt", pg.title() == "Turnierplanung · BVBB", pg.title())
    call(pg, "PUT", f"/api/calendar/events/{junior['id']}/priority", {"priority": None})
    call(pg, "DELETE", f"/api/calendar/events/{junior['id']}/nominations/{me['player_id']}")
    view("Plan für Eltern").click()
    expect(paper).to_be_visible()


def planning_list_readers(browser, bname):
    """Turnierplan nach Rechten: Trainer merkt vor, Prüfer bewertet, Kaderpflege sieht nur Zahlen."""
    year = CAL_YEAR[bname]
    for person, may_rate, may_nominate in (("Tina Training", False, True), ("Paul Prüfer", True, False), ("Karl Kaderpflege", None, None)):
        s = Session(browser, bname, person)
        pg = s.page
        pg.locator(".tile", has_text="Turnierplanung").click()
        expect(pg.locator(".cal-list")).to_be_visible()
        pg.get_by_label("Jahr").select_option(str(year))
        expect(pg.locator(".count")).to_contain_text(str(year))
        card = pg.locator(".cal-event").filter(has=pg.locator("h3", has_text="1. Muster-RLT Nord"))
        expect(card).to_have_count(1)
        first = card.locator(".cal-prio button").first
        views = pg.get_by_role("group", name="Ansicht").get_by_role("button").all_inner_texts()
        check(f"{bname} TA5: {person} – Ansichten", views == ([] if may_rate is None else ["Turniere", "Athleten", "Plan für Eltern"]), views)
        if may_rate is None:
            for page in ("athleten", "druck", "druck/1"):
                pg.goto(BASE + f"/#/planung/{page}")
                pg.wait_for_url("**/#/planung/turniere")
                expect(pg.locator(".cal-list")).to_be_visible()
                check(f"{bname} TA5: {person} – {page} gesperrt", pg.locator(".print-paper, .cal-athlete").count() == 0)
            pg.get_by_label("Jahr").select_option(str(year))
            expect(card).to_have_count(1)
            check(f"{bname} TL12: {person} sieht Zahlen, aber kein Aufklappen und keine Priorität",
                  re.match(r"\d+", card.locator(".cal-fit").inner_text().strip()) is not None and card.locator("button.cal-open-btn").count() == 0
                  and pg.locator(".cal-prio").count() == 0 and pg.get_by_role("group", name="Priorität").count() == 0)
        else:
            check(f"{bname} TL12: {person} – Prioritätsknöpfe {'frei' if may_rate else 'gesperrt'}", first.is_enabled() == may_rate)
            card.locator("button.cal-open-btn").click()
            box = card.locator('.cal-details li input[type="checkbox"]').first
            expect(box).to_be_visible()
            check(f"{bname} TL12: {person} – Vormerken {'frei' if may_nominate else 'gesperrt'}", box.is_enabled() == may_nominate
                  and card.get_by_role("button", name="In Turnierabrechnung übernehmen").count() == int(may_nominate)
                  and card.get_by_role("button", name="Einladungstext für Spond").count() == int(may_nominate)
                  and card.get_by_label("Ausnahme hinzufügen").count() == int(may_nominate) and card.locator(".cal-details select").count() == (2 if may_rate else 0))
        if may_nominate:
            someone = call(pg, "GET", f"/api/calendar/athletes?year={year}")["athletes"][0]
            pg.goto(BASE + f"/#/planung/druck/{someone['player_id']}")
            expect(pg.locator(".print-paper")).to_be_visible()
            named = someone["last_name"] in pg.title()
            pg.locator("#logout").click()
            expect(pg.locator("#bar")).to_be_hidden()
            check(f"{bname} TE2: nach dem Abmelden kein Name im Titel", named and someone["last_name"] not in pg.title(), pg.title())
        s.close("turnierplan-" + person.split()[0].lower())


def planning_letters(browser, bname):
    """Schulbefreiungen (Task 2): je Vorgemerktem ein Schreiben, nur mit calendar.school_letters."""
    s = Session(browser, bname, "Ada Verwaltung")
    made = {"events": [], "players": []}
    try:
        letters_checks(browser, s, bname, made)
    finally:  # auch nach einem Abbruch: die anderen Browser sollen denselben Stand vorfinden
        pg = s.page
        pg.unroute_all()
        for event in made["events"]:
            call(pg, "PUT", f"/api/calendar/events/{event}", {"cancelled": False})
            lists = call(pg, "GET", f"/api/calendar/events/{event}/athletes")
            for a in [a for key in ("own", "up", "exceptions") for a in lists[key] if a["nominated"]]:
                call(pg, "DELETE", f"/api/calendar/events/{event}/nominations/{a['player_id']}")
            call(pg, "DELETE", f"/api/calendar/events/{event}")
        for p in made["players"]:
            call(pg, "PUT", f"/api/players/{p['id']}", {"school": p["school"], "school_contact": p["school_contact"]})
        s.close("schulbefreiungen")


def letters_checks(browser, s, bname, made):
    """Prüfungen TS1 bis TS8. Angelegte Turniere und der alte Stand der Athleten stehen für das Aufräumen in made."""
    year = CAL_YEAR[bname]
    pg = s.page
    days = pg.evaluate("""async () => {
        const m = await import('/js/school-letter.js');
        return [m.schoolDays('2027-04-09', '2027-04-12'), m.schoolDays('2027-04-10', '2027-04-11'), m.schoolDays('2027-12-30', '2028-01-02'),
          m.schoolDays('2027-05-01', '2027-05-04'), m.schoolDays('2027-04-07', '2027-04-07'),
          m.letterPeriod('2027-04-09', '2027-04-09'), m.letterPeriod('2027-04-08', '2027-04-09')];
    }""")
    check(f"{bname} TS1: Schultage und Zeitraum", days == [
        {"from": "2027-04-09", "to": "2027-04-12"}, None, {"from": "2027-12-30", "to": "2027-12-31"},
        {"from": "2027-05-03", "to": "2027-05-04"}, {"from": "2027-04-07", "to": "2027-04-07"},
        "am Freitag, 09.04.2027,", "von Donnerstag, 08.04.2027, bis einschließlich Freitag, 09.04.2027,"], days)

    sat = next(d for d in (datetime.date(year, 6, n) for n in range(1, 8)) if d.weekday() == 5)
    iso = lambda offset: (sat + datetime.timedelta(days=offset)).isoformat()
    de = lambda offset: (sat + datetime.timedelta(days=offset)).strftime("%d.%m.%Y")
    title = "Schul-Cup: Nord/Süd"

    def new(name, start, end, **more):
        made["events"].append(call(pg, "POST", "/api/calendar/events", {"title": name, "start_date": iso(start), "end_date": iso(end), "classes": ["U15"], **more})["id"])
        return made["events"][-1]

    weekend = new(title, 0, 1, place="Übungshausen")
    long = new("Schul-Cup lang", -2, 1)
    gone = new("Schul-Cup abgesagt", 0, 1)
    new("Schul-Cup leer", 0, 1)
    kids = sorted(call(pg, "GET", f"/api/calendar/athletes?year={year}")["athletes"][:3], key=lambda a: a["player_id"])
    ids = [k["player_id"] for k in kids]
    names = [f"{k['first_name']} {k['last_name']}" for k in kids]
    made["players"] = [call(pg, "GET", f"/api/players/{i}")["player"] for i in ids]
    schools = ["<b>8b</b> & Müßig-Schule", "Ähren-Oberschule, 7c", None]
    for i, school in zip(ids, schools):
        call(pg, "PUT", f"/api/players/{i}", {"school": school, "school_contact": "schulkontakt@example.org"})
        for event in (weekend, long, gone):
            call(pg, "PUT", f"/api/calendar/events/{event}/nominations/{i}")
    call(pg, "PUT", f"/api/calendar/events/{gone}", {"cancelled": True})
    requests = []
    pg.on("request", lambda q: requests.append(q.url) if q.url.endswith("/school-letters") else None)

    letters = pg.locator(".letter")
    make = pg.get_by_role("button", name="Schreiben erstellen")
    printer = pg.get_by_role("button", name="Drucken / Als PDF speichern")
    first_day, last_day = pg.get_by_label("befreit von"), pg.get_by_label("bis", exact=True)
    boxes = pg.locator('.letter-form input[type="checkbox"]')
    form_error = pg.locator(".letter-form .msg.err")
    button = pg.get_by_role("button", name="Schulbefreiungen", exact=True)

    pg.locator(".tile", has_text="Turnierplanung").click()
    pg.get_by_role("button", name="Turnierplan", exact=True).click()
    expect(pg.locator(".cal-list")).to_be_visible()
    pg.get_by_label("Jahr").select_option(str(year))
    card = lambda name: pg.locator(".cal-event").filter(has=pg.locator("h3", has_text=re.compile("^" + re.escape(name) + "$")))
    for name in ("Schul-Cup abgesagt", "Schul-Cup leer"):
        card(name).locator("button.cal-open-btn").click()
        expect(card(name).locator(".cal-details .cal-next")).to_be_attached()
        check(f"{bname} TS8: „{name}“ ohne Schaltfläche", button.count() == 0)
    card(title).locator("button.cal-open-btn").click()
    button.click()
    pg.wait_for_url(f"**/#/planung/schulbefreiung/{weekend}")
    expect(boxes).to_have_count(3)
    check(f"{bname} TS2: alle angekreuzt, Wochenende ohne Vorschlag", all(b.is_checked() for b in boxes.all())
          and [first_day.input_value(), last_day.input_value()] == ["", ""]
          and pg.get_by_text("Das Turnier liegt am Wochenende. Bitte den Tag der Anreise eintragen.").is_visible())
    make.click()
    expect(form_error).to_have_text("Bitte beide Tage eintragen.")
    first_day.fill(iso(-1))
    last_day.fill(iso(-2))
    make.click()
    expect(form_error).to_contain_text("14 Tage")
    last_day.fill(iso(-1))
    for b in boxes.all():
        b.uncheck()
    make.click()
    expect(form_error).to_have_text("Bitte mindestens einen Athleten auswählen.")
    check(f"{bname} TS8: unvollständige Angaben gehen nicht an den Server", requests == [] and letters.count() == 0 and printer.count() == 0)
    for b in boxes.all():
        b.check()
    make.click()
    expect(letters).to_have_count(3)
    check(f"{bname} TS3: Erfolg wird gemeldet", pg.locator('.letters [role="status"]').all_inner_texts() == ["3 Schreiben erstellt."])
    texts = letters.all_inner_texts()
    check(f"{bname} TS3: je Blatt genau ein Athlet", sorted(sum(n in t for t in texts) for n in names) == [1, 1, 1]
          and all(sum(n in t for n in names) == 1 for t in texts), texts)
    page_text = "\n".join(texts)
    check(f"{bname} TS3: Angaben und Zeitraum", all(x in t for t in texts for x in (
        title, "Übungshausen", f"{sat:%d.%m.}–{de(1)}" if sat.month == (sat + datetime.timedelta(days=1)).month else de(1),
        f"am Freitag, {de(-1)}, vom Unterricht zu befreien", "Badminton-Verband Berlin-Brandenburg e.V.", "An die Schulleitung", "Name, Funktion",
        f"Datum: {berlin_today():%d.%m.%Y}")), texts[0])
    check(f"{bname} TS3: Schule als Text, kein Kontakt", schools[0] in page_text and schools[1] in page_text and "schulkontakt" not in pg.content()
          and letters.locator("b", has_text="8b").count() == 0)
    check(f"{bname} TS3: ohne Schule – leere Linie und Hinweis", letters.locator(".letter-blank").count() == 1
          and pg.locator(".letter-missing").inner_text() == f"Ohne Schule in der Kaderliste: {names[2]}. Bitte auf dem Blatt ergänzen.")
    check(f"{bname} TS5: Dateiname ohne Namen", pg.title() == f"Schulbefreiung_{iso(0)}_Schul-Cup-Nord-Süd", pg.title())
    for width in (375, 768):
        pg.set_viewport_size({"width": width, "height": 900})
        check(f"{bname} TS8: ohne Überlauf bei {width} px", no_overflow(pg))
    pg.set_viewport_size({"width": 1280, "height": 900})
    if bname != "webkit":  # siehe shot() in planning_import
        pg.screenshot(path=os.path.join(OUT, f"{bname}-schulbefreiung.png"), full_page=True)
    pg.emulate_media(media="print")
    check(f"{bname} TS6: Druck ohne Bedienelemente und Hinweise", visible_buttons(pg) == [] and not pg.locator(".letter-form").is_visible()
          and not pg.locator(".letter-missing").is_visible() and all(x.is_visible() for x in letters.all()))
    if bname == "chromium":
        pdf = pg.pdf(prefer_css_page_size=True, path=os.path.join(OUT, "schulbefreiung.pdf"))
        check(f"{bname} TS6: ein Blatt je Seite im PDF", len(re.findall(rb"/Type\s*/Page\b", pdf)) == 3)
    pg.emulate_media(media="screen")

    boxes.first.uncheck()
    check(f"{bname} TS4: Abwählen entfernt die Blätter", letters.count() == 0 and printer.count() == 0 and pg.title() == "Turnierplanung · BVBB", pg.title())
    make.click()
    expect(letters).to_have_count(2)
    last_day.fill(iso(0))
    check(f"{bname} TS4: anderes Datum entfernt die Blätter", letters.count() == 0 and printer.count() == 0)
    # Eine Antwort, die erst nach einer Änderung ankommt, zeigt keine veralteten Blätter.
    pg.route("**/school-letters", lambda route: (pg.wait_for_timeout(700), route.continue_()))
    make.click()
    last_day.fill(iso(-1))
    pg.wait_for_timeout(1500)
    check(f"{bname} TS4: späte Antwort zeigt nichts Veraltetes", letters.count() == 0 and make.is_enabled())
    pg.unroute("**/school-letters")
    # Eine Antwort, die erst nach dem Wechsel auf eine andere Seite ankommt, ändert deren Titel nicht.
    pg.route("**/school-letters", lambda route: (pg.wait_for_timeout(500), route.continue_()))
    pg.route("**/api/tournaments", lambda route: (pg.wait_for_timeout(1500), route.continue_()))
    make.click()
    pg.evaluate("location.hash = '#/turniere'")
    pg.wait_for_timeout(3000)
    check(f"{bname} TS5: späte Antwort ändert den Titel einer anderen Seite nicht", pg.title() == "Turniere · BVBB", pg.title())
    pg.unroute_all()
    pg.goto(BASE + f"/#/planung/schulbefreiung/{weekend}")
    expect(boxes).to_have_count(3)
    first_day.fill(iso(-1))
    last_day.fill(iso(-1))
    # Inzwischen nicht mehr vorgemerkt
    call(pg, "DELETE", f"/api/calendar/events/{weekend}/nominations/{ids[1]}")
    for b in boxes.all():
        b.check()
    make.click()
    expect(form_error).to_have_text("Die Vormerkungen haben sich geändert. Bitte neu laden.")
    check(f"{bname} TS4: geänderte Vormerkung ohne Blätter", letters.count() == 0)
    pg.get_by_role("button", name="Zurück zum Turnierplan").click()
    pg.wait_for_url("**/#/planung/turniere")
    expect(pg.locator(".cal-list")).to_be_visible()
    check(f"{bname} TS5: Titel nach „Zurück“", pg.title() == "Turnierplanung · BVBB", pg.title())

    pg.goto(BASE + f"/#/planung/schulbefreiung/{long}")
    expect(boxes).to_have_count(3)
    check(f"{bname} TS2: Vorschlag nur Montag bis Freitag, auch über die Adresse", [first_day.input_value(), last_day.input_value()] == [iso(-2), iso(-1)])
    make.click()
    expect(letters).to_have_count(3)
    check(f"{bname} TS3: ohne Ort", "steht noch nicht fest" in letters.first.inner_text()
          and f"von Donnerstag, {de(-2)}, bis einschließlich Freitag, {de(-1)}, vom Unterricht" in letters.first.inner_text())
    pg.goto(BASE + "/#/planung/schulbefreiung")
    pg.wait_for_url("**/#/planung/turniere")
    expect(pg.locator(".cal-list")).to_be_visible()
    check(f"{bname} TS7: Adresse ohne Nummer führt zu „Turniere“", letters.count() == 0)
    pg.goto(BASE + "/#/planung/schulbefreiung/999999")
    expect(pg.locator("#app .msg.err")).to_contain_text("nicht gefunden")

    for person in ("Lena Leitung", "Tina Training", "Paul Prüfer", "Karl Kaderpflege"):
        other = Session(browser, bname, person)
        op = other.page
        op.goto(BASE + f"/#/planung/schulbefreiung/{long}")
        op.wait_for_url("**/#/planung/turniere")
        expect(op.locator(".cal-list")).to_be_visible()
        opener = op.locator(".cal-event").filter(has=op.locator("h3", has_text="Schul-Cup lang")).locator("button.cal-open-btn")
        op.get_by_label("Jahr").select_option(str(year))
        expect(op.locator(".cal-event").filter(has=op.locator("h3", has_text="Schul-Cup lang"))).to_have_count(1)
        if opener.count():
            opener.click()
            expect(op.locator(".cal-details .cal-next")).to_be_attached()
        check(f"{bname} TS7: {person} ohne Schulbefreiungen", op.get_by_role("button", name="Schulbefreiungen", exact=True).count() == 0
              and op.locator(".letter-form").count() == 0)
        other.close("schulbefreiung-" + person.split()[0].lower())


def planning_readers(browser, bname):
    """Rechte nach S10: ohne calendar.import nur „Turnierplan“, ohne calendar Kachel gesperrt."""
    for person in ("Tina Training", "Paul Prüfer", "Karl Kaderpflege"):
        s = Session(browser, bname, person)
        s.page.locator(".tile", has_text="Turnierplanung").click()
        expect(s.page.locator(".cal-list")).to_be_visible()
        check(f"{bname} TP11: {person} sieht nur „Turnierplan“ ohne Bearbeiten",
              s.page.locator("nav.tabs button").all_inner_texts() == ["Turnierplan"] and s.page.get_by_role("button", name="Bearbeiten").count() == 0)
        s.page.goto(BASE + "/#/planung/import")
        s.page.wait_for_url("**/#/planung/turniere")
        expect(s.page.locator(".cal-list")).to_be_visible()
        check(f"{bname} TP11: {person} kann nichts anlegen", s.page.get_by_role("button", name="Turnier von Hand anlegen").count() == 0)
        check(f"{bname} TP11: {person} – Adresse des Imports führt zum Turnierplan", s.page.locator(".cal-import").count() == 0)
        s.close("planung-" + person.split()[0].lower())
    for person in ("Bert Basis", "Nora Nada"):
        s = Session(browser, bname, person)
        check(f"{bname} TP12: {person} – Kachel gesperrt", s.page.locator(".tile", has_text="Turnierplanung").is_disabled())
        s.close("planung-" + person.split()[0].lower())


def create_player(p, bname):
    """Neuer Spieler über die Seitenleiste. Läuft nach allen Browsern, weil er die Zahl der Spieler ändert."""
    browser = getattr(p, bname).launch()
    s = Session(browser, bname, "Karl Kaderpflege")
    pg = s.page
    s.open_roster()
    side = pg.locator("aside.side")
    pg.get_by_role("button", name="Neuer Spieler").click()
    side.locator('label[data-field="last_name"] input').fill("Neu")
    side.locator('label[data-field="first_name"] input').fill("Nina")
    posts = []
    pg.on("request", lambda r: posts.append(r.url) if r.method == "POST" and r.url.endswith("/api/players") else None)
    with pg.expect_response(lambda r: r.url.endswith("/api/players") and r.request.method == "POST") as res:
        side.get_by_role("button", name="Speichern").dblclick()
    expect(side.locator("h2")).to_have_text("Neu, Nina")
    check(f"{bname} F28: Doppelklick auf Speichern legt den Spieler nur einmal an", len(posts) == 1, len(posts))
    check(f"{bname} F24: Neuer Spieler anlegen – Zeile erscheint, Leiste zeigt den neuen Spieler",
          res.value.status == 201 and pg.locator("table.roster tbody button.name", has_text="Neu").count() >= 1
          and side.locator(".saved").inner_text() == "Gespeichert.", res.value.status)
    s.close("neuer-spieler")
    browser.close()


def run(p, bname, first):
    browser = getattr(p, bname).launch()
    page_ctx = browser.new_context()
    page = page_ctx.new_page()
    page.goto(BASE + "/")
    expect(page.get_by_text("Testanmeldung: nur mit erfundenen Daten verwenden.")).to_be_visible()
    check(f"{bname} A1: Anmeldeseite mit Testpersonen", page.get_by_role("button", name=re.compile("Ada Verwaltung")).count() == 1)
    page_ctx.close()

    # ---- admin: Startseite, Import, Datenprüfung, Bearbeiten, Export, Verwaltung
    s = Session(browser, bname, "Ada Verwaltung")
    pg = s.page
    check_view_module(pg, bname)
    check_csv_module(pg, bname)
    check(f"{bname} S1: Kaderliste aktiv", pg.locator(".tile", has_text="Kaderliste").is_enabled())
    check(f"{bname} S1: Verwaltung aktiv", pg.locator(".tile", has_text="Verwaltung").is_enabled())
    check(f"{bname} S1: Turniere aktiv (tournaments.all)", pg.locator(".tile", has_text="Turniere").is_enabled())
    s.open_roster()
    with pg.expect_file_chooser() as fc:
        pg.get_by_role("button", name="Import").click()
    with pg.expect_response(lambda r: "/api/players/import" in r.url, timeout=20000) as imp:
        fc.value.set_files(ROSTER)
    sent = imp.value.request.post_data_json["rows"]
    check(f"{bname} I6: Import ohne 403", imp.value.status == 200, imp.value.status)
    check(f"{bname} I6: Import sendet kein list_ak", not any("list_ak" in r for r in sent), sorted({k for r in sent for k in r}))
    panel = pg.locator(".panel")
    expect(panel).to_contain_text("Vorschau Import", timeout=20000)
    stats = panel.locator(".stats").inner_text()
    expected = "59 neu" if first else "0 neu"
    check(f"{bname} I1: Vorschau „{expected}“", expected.replace(" ", "") in stats.replace("\n", "").replace(" ", ""), stats)
    check(f"{bname} I1: Lübbe übersprungen (doppelt)", "Lübbe, Arvid" in panel.inner_text() and "doppelt in der Datei" in panel.inner_text())
    check(f"{bname} I1: kein Befund zur Listen-AK mehr", "berechnet U13" not in panel.inner_text())
    check(f"{bname} I2: Hinweis Gesundheitsdaten im Import", "keine Befunde oder medizinischen Angaben" in panel.inner_text())
    if first:
        pg.get_by_role("button", name="Übernehmen").click()
        expect(panel).to_contain_text("Import übernommen", timeout=20000)
    else:
        pg.get_by_role("button", name="Abbrechen").click()
    expect(pg.locator(".count")).to_contain_text(re.compile(r"\d+ von 59 Spielern"))
    check(f"{bname} I3: 59 Spieler in der Liste (Zählung „n von 59“, Standard nur aktive)", True)
    # I5: verschobene Spalten (eine fehlt, eine zu viel) werden abgelehnt, ohne Anfrage an den Server
    for label, drop, extra in [("Spalte K fehlt", 10, None), ("zusätzliche Spalte", None, "LK bis U22")]:
        path = make_shifted_xlsx(pg, bname, drop, extra)
        calls = []
        pg.on("request", lambda r: calls.append(r.url) if "/api/players/import" in r.url else None)
        with pg.expect_file_chooser() as fc:
            pg.get_by_role("button", name="Import").click()
        fc.value.set_files(path)
        expect(pg.locator("p.msg.err")).to_contain_text("passen nicht zur Kaderliste", timeout=10000)
        check(f"{bname} I5: {label} – abgelehnt, nichts gesendet", not calls, calls)
    s.view("all")
    hdr = s.headers()
    check(f"{bname} K1: alle Spalten für admin", all(h in hdr for h in ["Name", "AK", "E-Mail 1", "SpoMed", "SpoMed (Ampel)", "Telefon Mutter"]), hdr)
    check(f"{bname} K12: Umlaute", pg.locator("tbody").get_by_text("Müßig").count() >= 1)
    check(f"{bname} K13: Spalte „Geburtstag“, keine „AK (Liste)“ und kein „JG (Datum)“",
          "Geburtstag" in hdr and "AK (Liste)" not in hdr and "JG (Datum)" not in hdr, hdr)
    # Vergleichswert: bis Task 3 hatte der Tabelleninhalt 12px (app.css, th/td).
    size = pg.locator("tbody td").nth(1).evaluate("e => parseFloat(getComputedStyle(e).fontSize)")
    check(f"{bname} K14: Tabellenschrift größer als vorher (12px)", size > 12, size)

    # K15/K16: Kaderstatus-Auswahl und gesperrter Jahrgang im Bearbeiten-Dialog
    pg.locator("tbody button.name").first.click()
    dlg = pg.locator("aside.side")
    opts = dlg.locator('label[data-field="roster_status"] select option').evaluate_all("os => os.map((o) => o.value)")
    check(f"{bname} K15: Kaderstatus leer, NK1, NK2, LK, SK", opts == ["", "NK1", "NK2", "LK", "SK"], opts)
    by = dlg.locator('label[data-field="birth_year"] input')
    bd = dlg.locator('label[data-field="birth_date"] input')
    bd.fill("2014-09-14")
    check(f"{bname} K16: Jahrgang gesperrt mit Geburtstag", by.is_disabled() and by.input_value() == "2014", by.input_value())
    check(f"{bname} K16: Hinweis am Jahrgang", dlg.get_by_text("wird aus dem Geburtstag übernommen").is_visible())
    bd.fill("")
    check(f"{bname} K16: Geburtstag geleert, Jahrgang wieder bearbeitbar", by.is_enabled()
          and not dlg.get_by_text("wird aus dem Geburtstag übernommen").is_visible())
    day = "2013-01-0" + str(2 + ["chromium", "firefox", "webkit"].index(bname))  # je Browser ein anderes Datum
    bd.fill(day)
    with pg.expect_response(lambda r: "/api/players/" in r.url and r.request.method == "PUT") as put:
        dlg.get_by_role("button", name="Speichern").click()
    body = put.value.request.post_data_json
    check(f"{bname} K16: gesperrter Jahrgang wird nicht mitgeschickt", put.value.status == 200 and "birth_year" not in body
          and body.get("birth_date") == day, (put.value.status, body))
    expect(pg.locator("aside.side .saved")).to_have_text("Gespeichert.")

    pg.get_by_role("button", name="Datenprüfung").click()
    expect(panel).to_contain_text("Datenprüfung")
    link = panel.locator("button.link").first
    name = link.inner_text()
    link.click()
    check(f"{bname} D2: Klick auf Befund hebt Zeile hervor", pg.locator("tr.hl").count() == 1 and name.split(",")[0] in pg.locator("tr.hl").inner_text())
    expect(pg.locator("aside.side h2")).to_contain_text(name.split(",")[0])
    check(f"{bname} D2: Klick auf Befund öffnet den Spieler in der Seitenleiste", True)

    pg.locator("tbody button.name").first.click()
    dlg = pg.locator("aside.side")
    check(f"{bname} K9: Hinweis an SpoMed und Anti Doping", dlg.get_by_text("Nur Datum und Status eintragen, keine Befunde oder medizinischen Angaben.").count() == 2)
    dlg.locator('label[data-field="list_no"] input').fill("abc")
    dlg.get_by_role("button", name="Speichern").click()
    expect(dlg.locator('label[data-field="list_no"]')).to_have_class(re.compile("bad"))
    check(f"{bname} K10: ungültiger Wert wird am Feld gemeldet", True)
    dlg.locator('label[data-field="training_site"] input').fill("LLZ " + bname)
    dlg.locator('label[data-field="list_no"] input').fill(str(70 + ["chromium", "firefox", "webkit"].index(bname)))
    with pg.expect_response(lambda r: "/api/players/" in r.url and r.request.method == "PUT") as put:
        dlg.get_by_role("button", name="Speichern").click()
    check(f"{bname} K8: Speichern schickt nur geänderte Felder", sorted(put.value.request.post_data_json.keys()) == ["list_no", "training_site"], put.value.request.post_data_json)
    expect(pg.locator("tbody")).to_contain_text("LLZ " + bname)

    with pg.expect_download() as dl:
        pg.get_by_role("button", name="Export").click()
    path = os.path.join(OUT, f"{bname}-admin.xlsx")
    dl.value.save_as(path)
    text = xlsx_text(path)
    check(f"{bname} E1: Export mit Überschriften und Umlauten", re.match(r"Kaderliste_\d{4}-\d{2}-\d{2}\.xlsx", dl.value.suggested_filename) is not None
          and "E-Mail 1" in text and "Müßig" in text, dl.value.suggested_filename)

    pg.locator("#nav-home").click()
    pg.locator(".tile", has_text="Verwaltung").click()
    expect(pg.get_by_text("Benutzer und Rollen")).to_be_visible()
    expect(pg.get_by_text("Änderungsprotokoll")).to_be_visible()
    times = pg.locator(".panel", has_text="Änderungsprotokoll").locator("tbody tr td:first-child").all_inner_texts()
    check(f"{bname} U5: Protokollzeit TT.MM.JJJJ HH:MM", bool(times) and all(re.fullmatch(r"\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}", t) for t in times), times[:2])
    me_row = pg.locator("tr", has_text="(ich)")
    me_row.locator('input[value="admin"]').uncheck()
    me_row.get_by_role("button", name="Rollen speichern").click()
    expect(pg.locator("#flash")).to_contain_text("letzte aktive admin")
    check(f"{bname} U2: letzter admin geschützt", True)
    admin_fees(s, bname)
    s.close("admin")

    # ---- coach: keine Kontaktfelder, nichts bearbeiten
    s = Session(browser, bname, "Tina Training")
    rows = s.open_roster()
    leaked = sorted({k for r in rows for k in r if k in CONTACT_KEYS})
    check(f"{bname} K2: coach – Netzwerk ohne Kontaktfelder", not leaked, leaked)
    hdr = s.headers()
    check(f"{bname} K2: coach – Tabelle ohne Kontaktspalten", not any(h in hdr for h in ["E-Mail 1", "Telefon Spieler", "SpoMed", "Schule/Klasse/Lehrer"]), hdr)
    check(f"{bname} K2: coach – Ampel sichtbar", "SpoMed (Ampel)" in hdr, hdr)
    check(f"{bname} F19: coach – Reiter Übersicht, Schule & Training, Gesundheit, Alle Spalten", s.views() == ["overview", "school", "health", "all"], s.views())
    check(f"{bname} K23: coach – „nuLiga-ID“ nicht in der Übersicht", "nuLiga-ID" not in hdr, hdr)
    s.view("all")
    check(f"{bname} K23: coach – Spalte „nuLiga-ID“ unter „Alle Spalten“", "nuLiga-ID" in s.headers(), s.headers())
    pg = s.page
    panel_read_only(s, bname, "coach")
    check(f"{bname} K2: coach – keine Bearbeiten/Import/Datenprüfung/Neu",
          all(pg.get_by_role("button", name=n).count() == 0 for n in ["Bearbeiten", "Import", "Datenprüfung", "Neuer Spieler"]))
    with pg.expect_download() as dl:
        pg.get_by_role("button", name="Export").click()
    path = os.path.join(OUT, f"{bname}-coach.xlsx")
    dl.value.save_as(path)
    check(f"{bname} E1: coach-Export ohne Kontaktfelder", "E-Mail" not in xlsx_text(path) and "example.org" not in xlsx_text(path))
    check(f"{bname} F7: coach-Export ohne Geburtstag (Review Focus 2)", "Geburtstag" not in xlsx_rows(path)[0], xlsx_rows(path)[0])
    check(f"{bname} F7: coach-Filterleiste Suche, AK, Jahrgang, Kaderstatus, Verein, m/w, Status (Review Focus 2)",
          s.filter_labels() == ["search", "ak", "birth_year", "roster_status", "club_name", "gender", "active"], s.filter_labels())
    pg.get_by_role("button", name="Vereine").click()
    expect(pg.locator("table.clubs")).to_be_visible()
    check(f"{bname} V1: Vereine für coach nur lesend", pg.locator("table.clubs input").count() == 0)
    check(f"{bname} N7: coach ohne Vereinsimport", pg.get_by_role("button", name="Vereine aus nuLiga importieren").count() == 0)
    coaches_read_only(s, bname, "coach")
    check(f"{bname} S2: coach ohne Verwaltung", pg.locator("#nav-home").count() == 1)
    pg.locator("#nav-home").click()
    check(f"{bname} S2: coach – Kachel Verwaltung gesperrt", pg.locator(".tile", has_text="Verwaltung").is_disabled())
    pg.locator("#logout").click()
    expect(pg.get_by_text("Testanmeldung: nur mit erfundenen Daten verwenden.")).to_be_visible()
    check(f"{bname} A4: Abmelden führt zur Anmeldeseite", True)
    s.close("coach")

    # ---- basis: nur Name, Vorname, Verein, Kürzel
    s = Session(browser, bname, "Bert Basis")
    s.open_roster()
    check(f"{bname} K3: basis – nur Grunddaten", s.headers() == ["Name", "Vorname", "Verein", "Kürzel"], s.headers())
    check(f"{bname} F16: basis – keine Reiterleiste (Review Focus 3)", s.views() == [], s.views())
    check(f"{bname} K23: basis – keine Spalte „nuLiga-ID“", "nuLiga-ID" not in s.headers(), s.headers())
    check(f"{bname} F7: basis – Filter nur Suche und Verein", s.filter_labels() == ["search", "club_name"], s.filter_labels())
    panel_read_only(s, bname, "basis")
    coaches_read_only(s, bname, "basis")
    s.page.locator("#nav-home").click()
    check(f"{bname} T9: basis – Kachel „Turniere“ gesperrt", s.page.locator(".tile", has_text="Turniere").is_disabled())
    s.close("basis")

    # ---- Kaderpflege: Sortieren, Filter, Zählung, Zurücksetzen, Export der Ansicht (Review Focus 4)
    s = Session(browser, bname, "Karl Kaderpflege")
    rows = s.open_roster()
    pg = s.page
    check(f"{bname} F19: Reiter für kaderpflege", s.views() == ["overview", "contact", "school", "health", "all"], s.views())
    check(f"{bname} F19: Standard ist die Übersicht", pg.locator('nav.views button[aria-pressed="true"]').get_attribute("data-view") == "overview")
    s.view("contact")
    hdr = s.headers()
    check(f"{bname} F19: Kontakte zeigt Name, Vorname, E-Mail 1 …, keine AK", hdr[:3] == ["Name", "Vorname", "E-Mail 1"] and "AK" not in hdr, hdr)
    s.chip("ak", "U13")
    check(f"{bname} F19: Ansicht bleibt nach Filterwechsel",
          pg.locator('nav.views button[aria-pressed="true"]').get_attribute("data-view") == "contact")
    s.chip("ak", "U15")
    both = [r for r in rows if r.get("ak") in ("U13", "U15") and r.get("active") is True]
    check(f"{bname} F20: AK U13 und U15 zusammen", len(s.table()[1]) == len(both) and len(both) > 0, (len(s.table()[1]), len(both)))
    pg.get_by_role("button", name="Filter zurücksetzen").click()
    s.view("all")
    left = lambda: pg.locator("table.roster tbody tr").first.locator("td").first.evaluate("e => Math.round(e.getBoundingClientRect().left)")
    before = left()
    pg.evaluate("() => { document.querySelector('.sc').scrollLeft = 400; }")
    after = left()
    scrolled = pg.evaluate("() => document.querySelector('.sc').scrollLeft")
    check(f"{bname} F20: Name bleibt beim waagerechten Scrollen stehen", scrolled > 0 and before == after, (scrolled, before, after))
    pg.evaluate("() => { document.querySelector('.sc').scrollLeft = 0; }")
    hdr = s.headers()
    check(f"{bname} K23: kaderpflege – Spalte „nuLiga-ID“ direkt nach „Nummer“",
          "Nummer" in hdr and hdr[hdr.index("Nummer") + 1:hdr.index("Nummer") + 2] == ["nuLiga-ID"], hdr)
    total = len(rows)
    flt = pg.locator(".filters")
    s.chip("ak", "U13")
    hdr, shown = s.table()
    u13 = [r for r in rows if r.get("ak") == "U13" and r.get("active") is True]
    check(f"{bname} F8: Filter U13 und aktiv – Zeilen stimmen", len(shown) == len(u13) and len(u13) > 0, (len(shown), len(u13)))
    check(f"{bname} F8: Zählung „n von m Spielern“", pg.locator(".count").inner_text() == f"{len(u13)} von {total} Spielern",
          pg.locator(".count").inner_text())
    name_col = pg.locator(".sc thead th", has_text="Name").first
    check(f"{bname} F8: Standard sortiert nach Name (▲, aria-sort ascending)",
          name_col.get_attribute("aria-sort") == "ascending" and "▲" in name_col.inner_text(), name_col.inner_text())
    first_col = pg.locator(".sc thead th", has_text="Vorname")
    first_col.locator("button").click()
    check(f"{bname} F9: Klick auf „Vorname“ zeigt ▲ und aria-sort ascending",
          "▲" in first_col.inner_text() and first_col.get_attribute("aria-sort") == "ascending", first_col.inner_text())
    first_col.locator("button").click()
    check(f"{bname} F9: zweiter Klick zeigt ▼ und aria-sort descending",
          "▼" in first_col.inner_text() and first_col.get_attribute("aria-sort") == "descending", first_col.inner_text())
    hdr, shown = s.table()
    firsts = [r[hdr.index("Vorname")] for r in shown]
    with pg.expect_download() as dl:
        pg.get_by_role("button", name="Export").click()
    path = os.path.join(OUT, f"{bname}-kaderpflege-u13.xlsx")
    dl.value.save_as(path)
    sheet = xlsx_rows(path)
    s.view("contact")
    with pg.expect_download() as dl:
        pg.get_by_role("button", name="Export").click()
    path = os.path.join(OUT, f"{bname}-kaderpflege-u13-kontakte.xlsx")
    dl.value.save_as(path)
    check(f"{bname} F10: Export in „Kontakte“ mit allen Spalten (Review Focus 5)", xlsx_rows(path)[0] == sheet[0], (xlsx_rows(path)[0][:6], sheet[0][:6]))
    s.view("all")
    check(f"{bname} F10: Export – alle lesbaren Spalten in der bisherigen Reihenfolge",
          sorted(sheet[0]) == sorted(hdr) and sheet[0][:4] == ["Nummer", "nuLiga-ID", "Name", "Vorname"], (sheet[0][:6], hdr[:6]))
    check(f"{bname} F10: Export – angezeigte Zeilen in angezeigter Reihenfolge",
          [r[sheet[0].index("Vorname")] for r in sheet[1:]] == firsts and len(sheet) - 1 == len(shown), (len(sheet) - 1, len(shown)))
    # Spieler bei Filter „aktiv“ auf passiv setzen: Filter bleiben, Spieler verschwindet, Zählung sinkt um 1
    pg.locator("tbody button.name").first.click()
    dlg = pg.locator("aside.side")
    dlg.locator('label[data-field="active"] select').select_option("0")
    with pg.expect_response(lambda r: "/api/players?" in r.url):
        dlg.get_by_role("button", name="Speichern").click()
    expect(pg.locator(".count")).to_have_text(f"{len(u13) - 1} von {total} Spielern")
    check(f"{bname} F11: nach Speichern bleiben die Filter, Spieler verschwindet",
          s.pressed("ak") == ["U13"] and s.pressed("active") == ["true"] and len(s.table()[1]) == len(u13) - 1)
    pg.get_by_role("button", name="Filter zurücksetzen").click()
    check(f"{bname} F12: „Filter zurücksetzen“ stellt den Standard her",
          s.pressed("ak") == [] and s.pressed("active") == ["true"]
          and flt.locator('input[type="search"]').input_value() == "")
    # Ansicht ändern springt nicht zur zuletzt bearbeiteten Zeile (Review Task 4, Befund 2)
    s.chip("active", "")
    pg.evaluate("() => { window.scrollTo(0, 0); document.querySelector('.sc').scrollTop = 0; }")
    pg.locator(".sc thead th", has_text="Vorname").locator("button").click()
    pos = pg.evaluate("() => [window.scrollY, document.querySelector('.sc').scrollTop]")
    check(f"{bname} F13: Sortieren nach dem Speichern springt nicht zur bearbeiteten Zeile", pos == [0, 0], pos)
    # Tastatur: Fokus bleibt auf dem Spaltenkopf, Enter dreht die Richtung (Review Task 4, Befund 1)
    btn = lambda: pg.locator(".sc thead th", has_text="Jahrgang").locator("button")
    btn().focus()
    pg.keyboard.press("Enter")
    focused = pg.evaluate("() => document.activeElement?.closest('th')?.innerText || ''")
    pg.keyboard.press("Enter")
    jg = pg.locator(".sc thead th", has_text="Jahrgang")
    check(f"{bname} F14: Sortieren per Tastatur – Fokus bleibt, zweites Enter zeigt ▼",
          "Jahrgang" in focused and "▼" in jg.inner_text() and jg.get_attribute("aria-sort") == "descending", (focused, jg.inner_text()))
    side_panel(s, bname)
    club_import(s, bname, first)
    coaches_edit(s, bname)
    s.close("kaderpflege")

    # ---- Trainer: Turnier planen (Task 9); Tina ist seit coaches_edit als Betreuerin verknüpft
    s = Session(browser, bname, "Tina Training")
    tid = tournaments_trainer(s, bname)
    s.close("trainer-turniere")

    # ---- admin: Druckansicht im Abnahmefall Friedrichsdorf (Task 5, 2b)
    s = Session(browser, bname, "Ada Verwaltung")
    fid = print_view(s, bname)
    s.close("admin-druck")

    # ---- Prüfer: nur Protokoll; Turniere nur lesend
    s = Session(browser, bname, "Paul Prüfer")
    s.page.locator(".tile", has_text="Verwaltung").click()
    expect(s.page.get_by_text("Änderungsprotokoll")).to_be_visible()
    check(f"{bname} U4: Prüfer ohne Benutzerliste", s.page.get_by_text("Benutzer und Rollen").count() == 0)
    if tid:
        tournament_read_only(s, bname, tid)
    s.close("pruefer")

    # ---- Bestätigen, prüfen, exportieren (2c, Task 5), Ausdruck je Status (Task 6)
    tournament_flow(browser, bname)
    reviewed_print(browser, bname)

    # ---- Turnierplanung: verantwortlicher Trainer importiert, die anderen lesen
    s = Session(browser, bname, "Lena Leitung")
    planning_import(s, bname, first)
    planning_list(s, bname)
    s.close("planung-leitung")
    planning_readers(browser, bname)
    planning_list_readers(browser, bname)
    planning_letters(browser, bname)

    # ---- ohne Rolle
    s = Session(browser, bname, "Olga Ohnerolle")
    check(f"{bname} A6: ohne Rolle – Hinweis, keine aktive Kachel",
          s.page.get_by_text("Keine Rolle zugewiesen").count() == 1 and s.page.locator(".tile:enabled").count() == 0)
    s.close("ohne-rolle")

    # ---- Kaderpflege: Vereine bearbeiten, zwei Rollen wie Kaderpflege
    s = Session(browser, bname, "Theo Doppelrolle")
    s.open_roster()
    check(f"{bname} K4: zwei Rollen – Import sichtbar", s.page.get_by_role("button", name="Import").count() == 1)
    s.page.get_by_role("button", name="Vereine").click()
    expect(s.page.locator("table.clubs")).to_be_visible()
    check(f"{bname} V2: Vereine bearbeitbar", s.page.locator("table.clubs input").count() > 0
          and s.page.get_by_role("button", name="Speichern").count() == 1)
    club_number(s, bname)
    if tid:
        # Review Focus 1: ohne Zuordnung nicht in der Liste, direkter Aufruf „nicht gefunden“
        s.page.goto(BASE + "/#/turniere")
        expect(s.page.locator(".count")).to_be_visible()
        check(f"{bname} T8: doppelrolle – fremdes Turnier nicht in der Liste",
              s.page.locator(f'tr[data-id="{tid}"]').count() == 0)
        s.page.goto(BASE + f"/#/turniere/{tid}")
        expect(s.page.get_by_text("Turnier nicht gefunden.")).to_be_visible()
        check(f"{bname} T8: doppelrolle – direkter Aufruf zeigt „Turnier nicht gefunden.“", True)
    s.page.goto(BASE + f"/#/turniere/{fid}/druck")
    expect(s.page.get_by_text("Turnier nicht gefunden.")).to_be_visible()
    check(f"{bname} P6: Trainer ohne Zugriff – Druckansicht „Turnier nicht gefunden.“", True)
    s.close("doppelrolle")

    browser.close()


def main():
    os.makedirs(OUT, exist_ok=True)
    only_planning = "--nur-planung" in sys.argv
    only_letters = "--nur-schule" in sys.argv
    only_clubs = "--nur-vereine" in sys.argv
    names = [n for n in sys.argv[1:] if not n.startswith("--")] or ["chromium", "firefox", "webkit"]
    with sync_playwright() as p:
        if only_clubs:  # nur die Vereinsnummer als Pflichtfeld
            for name in names:
                browser = getattr(p, name).launch()
                try:
                    s = Session(browser, name, "Theo Doppelrolle")
                    s.open_roster()
                    s.page.get_by_role("button", name="Vereine").click()
                    expect(s.page.locator("table.clubs")).to_be_visible()
                    club_number(s, name)
                    s.close("vereine")
                except Exception as e:
                    check(f"{name}: Vereine ohne Abbruch", False, f"{type(e).__name__}: {str(e)[:600]}")
                browser.close()
            print(f"\n{len(failures)} Fehler")
            sys.exit(1 if failures else 0)
        if "--nur-ablauf" in sys.argv:  # nur bestätigen, prüfen, exportieren
            for name in names:
                browser = getattr(p, name).launch()
                try:
                    tournament_flow(browser, name)
                    reviewed_print(browser, name)
                except Exception as e:
                    check(f"{name}: Ablauf im Turnier ohne Abbruch", False, f"{type(e).__name__}: {str(e)[:600]}")
                browser.close()
            print(f"\n{len(failures)} Fehler")
            sys.exit(1 if failures else 0)
        if only_letters:  # noch kürzer: nur die Schulbefreiungen
            for name in names:
                browser = getattr(p, name).launch()
                try:
                    planning_players(browser, name)
                    planning_letters(browser, name)
                except Exception as e:
                    check(f"{name}: Schulbefreiungen ohne Abbruch", False, f"{type(e).__name__}: {str(e)[:600]}")
                browser.close()
            print(f"\n{len(failures)} Fehler")
            sys.exit(1 if failures else 0)
        if only_planning:  # schneller Teillauf beim Entwickeln, ersetzt den ganzen Lauf nicht
            for i, name in enumerate(names):
                browser = getattr(p, name).launch()
                try:
                    planning_players(browser, name)
                    s = Session(browser, name, "Lena Leitung")
                    planning_import(s, name, i == 0)
                    planning_list(s, name)
                    s.close("planung-leitung")
                    planning_readers(browser, name)
                    planning_list_readers(browser, name)
                    planning_letters(browser, name)
                except Exception as e:
                    check(f"{name}: Planung ohne Abbruch", False, f"{type(e).__name__}: {str(e)[:600]}")
                browser.close()
            print(f"\n{len(failures)} Fehler")
            sys.exit(1 if failures else 0)
        for i, name in enumerate(names):
            print(f"--- {name}")
            try:
                run(p, name, first=(i == 0))
            except Exception as e:  # Abbruch eines Browsers zählt als Fehler, die anderen laufen weiter
                check(f"{name}: Ablauf ohne Abbruch", False, f"{type(e).__name__}: {str(e).splitlines()[0]}")
        try:
            create_player(p, names[0])
        except Exception as e:
            check(f"{names[0]}: Neuer Spieler ohne Abbruch", False, f"{type(e).__name__}: {str(e).splitlines()[0]}")
    print(f"\n{len(failures)} Fehler")
    sys.exit(1 if failures else 0)


if __name__ == "__main__":
    main()
