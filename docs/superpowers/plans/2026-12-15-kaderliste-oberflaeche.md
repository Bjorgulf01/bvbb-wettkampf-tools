# Kaderliste: Oberfläche überarbeiten – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Die Kaderliste bekommt Ansichten (Reiter), Klick-Filter für Kaderstatus und AK und eine Seitenleiste zum Lesen und Bearbeiten statt des Dialogs.

**Architecture:** Nur Oberfläche. Reine Funktionen (Ansichten, Mehrfachfilter, Abschnitte, Nachbar in der Liste) kommen in `public/js/roster-view.js`. Die Seitenleiste wird eine eigene Datei `public/js/roster-panel.js`. `public/js/roster.js` setzt beides zusammen. Server, Schnittstelle und Rechte bleiben unverändert.

**Tech Stack:** reines JavaScript (ES-Module, kein Build), CSS mit den Variablen aus `app.css`, Prüfung mit Playwright (`tools/ui-smoke/smoke.py`, Docker), PHP-Tests nur für die Versionsnummer.

**Spec:** `docs/superpowers/specs/2026-12-15-kaderliste-oberflaeche-design.md`

## Global Constraints

- Keine Frameworks, keine Laufzeit-Abhängigkeiten, keine externen Skripte oder Schriften.
- Die Oberfläche zeigt nur Schlüssel aus der Antwort von `GET /api/players`. Bearbeitbar ist nur, was in `sess.me.write_fields` steht. Die Ansichten blenden nur aus.
- Jede lesbare Spalte steht in mindestens einer Ansicht („Alle Spalten“ enthält alle).
- Export: alle lesbaren Spalten in der heutigen Reihenfolge (`columns()`), angezeigte Zeilen in angezeigter Reihenfolge, **unabhängig von der Ansicht**.
- Hinweis wörtlich an beiden Gesundheitsfeldern: „Nur Datum und Status eintragen, keine Befunde oder medizinischen Angaben.“
- Texte auf Deutsch mit „…“. Rückfrage wörtlich: „Änderungen verwerfen?“. Meldung nach dem Speichern: „Gespeichert.“
- Hell und dunkel: neue Regeln nur mit den CSS-Variablen aus `:root`. Ampel immer Punkt und Wort. Kontrast mindestens 4,5:1.
- Schrift bleibt wie in der App. Kein Tablet-Ziel, aber bei 1024 px Breite darf nichts überlappen.
- Rauchtest nie gleichzeitig mit `tests/run.php`. Vorher `seed-preview.php --ohne-spieler` (README `tools/ui-smoke`).

## Review Focus

1. **Offener Spieler fällt aus dem Filter:** Die Seitenleiste bleibt mit diesem Spieler offen. „Nächster“ springt zum ersten Spieler der gefilterten Liste, „Vorheriger“ zum letzten (Task 1: `neighborId`; Task 3: Rauchtest F21).
2. **Ungespeicherte Änderungen:** Wechsel zu einem anderen Spieler, Schließen (✕ oder Esc) und „Neuer Spieler“ fragen „Änderungen verwerfen?“. Bei „Abbrechen“ in der Rückfrage bleibt alles, wie es war (Task 3: F22).
3. **Rolle mit wenigen Feldern (`basis`):** keine Reiterleiste, keine leeren Abschnitte, Seitenleiste nur zum Lesen, keine Schaltfläche „Speichern“ (Task 2: F16; Task 3: F23).
4. **„(leer)“ als Klick-Filter:** Spieler ohne Jahrgang haben keine AK. Die Schaltfläche „(leer)“ bei AK findet genau sie und lässt sich mit anderen AK kombinieren (Task 1: F15).
5. **Export in einer schmalen Ansicht:** In der Ansicht „Kontakte“ enthält der Export trotzdem alle lesbaren Spalten (Task 2: F10 neu).

---

### Task 1: Reine Funktionen für Ansichten, Mehrfachfilter und Seitenleiste

**Files:**
- Modify: `public/js/roster-view.js`
- Test: `tools/ui-smoke/smoke.py` (`VIEW_JS`, `check_view_module`)

**Interfaces:**
- Produces (alle in `roster-view.js` exportiert):
  - `MULTI_KEYS = ['ak', 'roster_status']`
  - `defaultFilters()` liefert jetzt `{ search: '', ak: [], birth_year: '', roster_status: [], club_name: '', gender: '', active: 'true' }`
  - `filterRows(rows, filters)`: Bei `MULTI_KEYS` ist der Filter ein Array. Leer heißt „alle“, sonst muss `filterValue(k, r[k])` im Array liegen (`EMPTY` für leer). Die übrigen Filter bleiben, wie sie sind.
  - `VIEWS`: Array `{ key, label, keys }` in dieser Reihenfolge:
    - `overview` „Übersicht“: `ak, roster_status, club_name, club_short, state, birth_year, gender, sportmed_status, antidoping_status, active`
    - `contact` „Kontakte“: `email1, email2, phone_player, phone_mother, phone_father`
    - `school` „Schule & Training“: `school, school_contact, training_site, trainer_info`
    - `health` „Gesundheit“: `sportmed_status, sportmed_note, antidoping_status, antidoping_note`
    - `all` „Alle Spalten“: `keys: null`
  - `NAME_KEYS = ['last_name', 'first_name']`
  - `viewColumns(viewKey, cols) -> string[]`: Für `all` genau `cols`. Sonst die vorhandenen `NAME_KEYS`, dann die Schlüssel der Ansicht in deren Reihenfolge, soweit sie in `cols` vorkommen. Ein unbekannter `viewKey` gilt als `overview`.
  - `availableViews(cols) -> {key,label}[]`: Ansichten, deren Spalten ohne `NAME_KEYS` nicht leer sind. `all` fällt weg, wenn es genau eine andere Ansicht gibt und `viewColumns('all', cols)` dieselbe Menge wie diese Ansicht ergibt. Bleibt genau eine Ansicht übrig, zeigt Task 2 keine Reiterleiste.
  - `SECTIONS`: `{ title, keys }`:
    - „Stammdaten“: `list_no, nuliga_id, last_name, first_name, gender, birth_year, birth_date, club_name, club_short, state, shirt_size`
    - „Kader & Training“: `roster_status, active, ak, training_site, trainer_info`
    - „Kontakte“: `email1, email2, phone_player, phone_mother, phone_father`
    - „Schule“: `school, school_contact`
    - „Gesundheit“: `sportmed_status, sportmed_note, antidoping_status, antidoping_note`
  - `panelSections(keys) -> {title, keys}[]`: Abschnitte mit den vorhandenen Schlüsseln in Abschnittsreihenfolge, leere entfallen. Schlüssel, die in keinem Abschnitt stehen (außer `id`), kommen in einen letzten Abschnitt „Weitere Angaben“.
  - `neighborId(rows, id, dir) -> number|null`: `dir` ist `1` oder `-1`. Liefert die ID des Nachbarn in `rows`, am Rand `null`. Steht `id` nicht in `rows`: bei `1` die erste, bei `-1` die letzte ID. Bei leerer Liste `null`.
- `filterOptions`, `visibleFilterKeys`, `sortRows`, `compareValues` bleiben unverändert.

- [ ] **Step 1: Rauchtest-Prüfungen schreiben**

In `VIEW_JS` ergänzen und in `check_view_module` prüfen. Namenslisten aus `filterRows` werden vor dem Vergleich sortiert. Die bestehenden F4-Aufrufe stellen auf Arrays um (`ak: ['U13'], roster_status: ['LK']`), F6 erwartet die neuen Standardwerte. Neue Prüfungen:

```python
check(f"{bname} F15: AK U13 oder U15", v["akMulti"] == ["Albers", "Müßig", "Zander"], v["akMulti"])          # filterRows(mix, {...d, active:'', ak:['U13','U15']})
check(f"{bname} F15: „(leer)“ bei AK kombinierbar", v["akEmpty"] == ["Ohne", "Zander"], v["akEmpty"])       # mix + {last_name:'Ohne', ak:''}; ak:[EMPTY,'U15'], active:''
check(f"{bname} F15: Kader LK oder SK und AK U13", v["ksAk"] == ["Albers", "Müßig"], v["ksAk"])              # roster_status:['LK','SK'], ak:['U13']
check(f"{bname} F16: Ansichten für basis ohne Reiter", [x["key"] for x in v["viewsBasis"]] == ["overview"], v["viewsBasis"])   # cols last_name, first_name, club_name, club_short
check(f"{bname} F16: Ansichten für coach", [x["key"] for x in v["viewsCoach"]] == ["overview", "school", "health", "all"], v["viewsCoach"])  # cols wie coach: Grunddaten, roster inkl. training_site, list_no, nuliga_id, Ampeln
check(f"{bname} F16: Kontakte-Spalten", v["contactCols"] == ["last_name", "first_name", "email1", "phone_mother"], v["contactCols"])  # cols in fremder Reihenfolge
check(f"{bname} F16: unbekannte Ansicht wie Übersicht", v["unknownView"] == v["overviewCols"], v["unknownView"])
check(f"{bname} F17: Abschnitte ohne leere, Rest in „Weitere Angaben“", v["sections"] == [["Stammdaten", ["last_name", "club_name"]], ["Gesundheit", ["sportmed_status"]], ["Weitere Angaben", ["neues_feld"]]], v["sections"])  # panelSections(["last_name","club_name","sportmed_status","neues_feld","id"])
check(f"{bname} F18: Nachbarn", v["nb"] == [2, None, 1, 3, None, None], v["nb"])  # ids [1,2,3]: (1,1),(3,1),(9,1),(9,-1),(1,-1); [] (5,1)
```

- [ ] **Step 2: Rauchtest laufen lassen, er muss scheitern**

Run: `docker run --rm --network dev-env_default --ipc=host -v "$PWD:/app:ro" bvbb-ui-smoke python /app/tools/ui-smoke/smoke.py chromium`
Expected: F6, F15 bis F18 FAIL (Funktionen fehlen), F1 bis F5 weiter grün.

- [ ] **Step 3: Funktionen in `roster-view.js` umsetzen**

Signaturen wie oben. `FILTER_KEYS` und `visibleFilterKeys` bleiben. `filterOptions` liefert weiter `{value,label}` (Task 2 baut daraus die Schaltflächen).

- [ ] **Step 4: Rauchtest laufen lassen, er muss bestehen**

Run: wie Step 2.
Expected: F1 bis F6 und F15 bis F18 PASS. Die Prüfungen der Oberfläche (F7 bis F14, K…) dürfen in diesem Task noch rot sein, weil `roster.js` die Filter noch als Text setzt. **Deshalb in Step 3 auch `roster.js` minimal nachziehen:** Die vorhandenen Auswahllisten für `ak` und `roster_status` schreiben `[]` oder `[wert]`, damit die Oberfläche bis Task 2 funktioniert. Danach müssen alle Prüfungen grün sein.

- [ ] **Step 5: Commit**

```bash
git add public/js/roster-view.js public/js/roster.js tools/ui-smoke/smoke.py
git commit -m "feat: Ansichten, Mehrfachfilter und Abschnitte für die Kaderliste (reine Funktionen)"
```

---

### Task 2: Tabelle mit Ansichten und Klick-Filtern, neues Erscheinungsbild

**Files:**
- Modify: `public/js/roster.js` (`PlayersView.render`, `filterBar`, `renderTable`, `head`, `setFilters`, `jumpTo`)
- Modify: `public/css/app.css`
- Modify: `tests/ui-checklist.md` (K1, K2, K3, K6, K17, K20, K21, K22, K23, E1; neue Punkte K24 Ansichten, K25 Klick-Filter)
- Test: `tools/ui-smoke/smoke.py`

**Interfaces:**
- Consumes: `VIEWS`, `viewColumns`, `availableViews`, `defaultFilters`, `filterRows`, `filterOptions`, `visibleFilterKeys`, `MULTI_KEYS`, `EMPTY` aus Task 1.
- Produces (DOM, auf das sich Task 3 und der Rauchtest verlassen):
  - Kopf: `h1` „Spieler“, `.count` mit „{n} von {m} Spielern“, Schaltflächen wie heute, „Neuer Spieler“ mit `class="p"`.
  - Reiterleiste `nav.views[aria-label="Ansicht"]`, je Ansicht ein `button[data-view=<key>]` mit `aria-pressed`. Fehlt, wenn `availableViews` nur eine Ansicht liefert.
  - Filterleiste `.filters` wie heute mit `[data-filter=<key>]`. Für `ak` und `roster_status` ein `div[role=group][data-filter]` mit `button.chip[aria-pressed][data-value]`, für `active` ein `div[role=group][data-filter="active"]` mit drei `button.chip` „aktiv“ (`true`), „passiv“ (`false`), „alle“ (`''`). Die übrigen Filter bleiben `label[data-filter] select`. Suche `label[data-filter="search"]`.
  - Tabelle in `.sc`, `table.roster`, Zeile `tr#p<id>` mit `data-id`. Die erste Zelle enthält `button.name` mit dem Nachnamen. Name und Vorname haben `class="stick"` (bleiben stehen). Die Spalte „Bearbeiten“ entfällt.
  - `PlayersView.view` (aktuelle Ansicht, Standard `overview`), `PlayersView.openPanel(id|null)`. In Task 2 öffnet sie noch den alten Dialog über `this.edit(row, cols)`. Task 3 ersetzt das.
- `export()` nutzt weiter `this.columns()`, nicht `viewColumns`.

- [ ] **Step 1: Rauchtest anpassen und erweitern**

Hilfen in `Session`: `filter_labels()` liest `.filters [data-filter]`, `view(key)` klickt `nav.views button[data-view=key]`, `chip(key, value)` klickt `[data-filter=key] button[data-value=value]`, `headers()` und `table()` lesen `table.roster`.
Umstellungen:
- K1: admin in Ansicht `all` wie heute. K2, K23 (coach): `nuLiga-ID` in `all`, in `overview` nicht. K3 (basis): `nav.views` fehlt, Köpfe `["Name", "Vorname", "Verein", "Kürzel"]`.
- F7: Filter des coach `["search", "ak", "birth_year", "roster_status", "club_name", "gender", "active"]`, basis `["search", "club_name"]`, unverändert.
- F8, F11, F12 auf die Schaltflächen umstellen (`chip("ak","U13")`, `aria-pressed="true"`, Status „aktiv“ gedrückt).
- F10: Export in Ansicht `contact` hat dieselbe Kopfzeile wie die Tabelle in Ansicht `all`.

Neu:

```python
check(f"{bname} F19: Reiter für admin", tabs == ["overview", "contact", "school", "health", "all"], tabs)
check(f"{bname} F19: Kontakte zeigt Name, Vorname, E-Mail 1, E-Mail 2, Telefon …", hdr[:3] == ["Name", "Vorname", "E-Mail 1"] and "AK" not in hdr, hdr)
check(f"{bname} F19: Ansicht bleibt nach Filterwechsel", pressed_view == "contact", pressed_view)
check(f"{bname} F20: AK U13 und U15 zusammen", count == len([r for r in rows if r.get("ak") in ("U13", "U15") and r.get("active") is True]), count)
check(f"{bname} F20: Name bleibt beim waagerechten Scrollen stehen", left_after == left_before, (left_before, left_after))   # .sc.scrollLeft = 400, boundingClientRect der ersten Zelle
```

- [ ] **Step 2: Rauchtest laufen lassen, er muss scheitern**

Run: `… smoke.py chromium`
Expected: F19, F20, K3 (Reiter), F10 neu FAIL.

- [ ] **Step 3: Oberfläche in `roster.js` umsetzen**

`render()` baut Kopf, Reiterleiste, Filterleiste, Bereich für Import und Datenprüfung und darunter eine Zeile mit `.sc` und einem leeren `aside.side[hidden]` (Platz für Task 3). `renderTable()` nutzt `viewColumns(this.view, this.columns())`. Klick auf eine Zeile oder `button.name` ruft `openPanel(id)` auf. `jumpTo(id)` setzt wie heute alle Filter zurück (Status „alle“), hebt hervor, scrollt hin und ruft `openPanel(id)` auf. Ein Wechsel der Ansicht behält Filter, Sortierung und Hervorhebung. Steht die Sortierspalte nicht in der Ansicht, bleibt die Sortierung trotzdem wirksam.

- [ ] **Step 4: Erscheinungsbild in `app.css`**

Neue Regeln unter einem Abschnitt „Kaderliste (Oberfläche 12/2026)“: Karte um Reiter, Filter und Tabelle (`--bar`, Rand `--bd`, Radius 12 px wie `.tile`), `nav.views` mit Unterstrich für die aktive Ansicht, `.chip` und `.chip[aria-pressed="true"]` (Hintergrund `--ac`), `table.roster` mit nur waagerechten Linien, Hervorhebung beim Überfahren, `tr.hl` und `tr.sel`, `.stick` mit `position: sticky; left: 0` (zweite Spalte mit `left` gleich der Breite der ersten, die Breite der ersten fest auf `12em`), Kürzel des Kaderstatus `.ks.NK1` … `.ks.SK` mit Farben, die hell und dunkel 4,5:1 schaffen. Die alten Regeln für `.filters label` bleiben für die Auswahllisten.

- [ ] **Step 5: Rauchtest laufen lassen, er muss bestehen**

Run: `… smoke.py` (alle drei Browser)
Expected: alle Prüfungen PASS, keine Fehler in der Konsole.

- [ ] **Step 6: Checkliste nachziehen und committen**

In `tests/ui-checklist.md` die genannten Punkte anpassen, K24 (Reiter je Rolle, Ansicht bleibt erhalten) und K25 (Klick-Filter mit Mehrfachauswahl, „(leer)“) ergänzen, E1: „alle lesbaren Spalten, unabhängig von der Ansicht“.

```bash
git add public/js/roster.js public/css/app.css tests/ui-checklist.md tools/ui-smoke/smoke.py
git commit -m "feat: Kaderliste mit Ansichten und Klick-Filtern"
```

---

### Task 3: Seitenleiste statt Dialog, Abschluss

**Files:**
- Create: `public/js/roster-panel.js`
- Modify: `public/js/roster.js` (`edit` entfällt, `openPanel` nutzt die Seitenleiste; `inputFor`, `readInput`, `same`, `select`, `display`, `LABELS`, `LONG`, `HEALTH_NOTES`, `HEALTH_HINT`, `BIRTH_YEAR_HINT` werden exportiert oder ziehen nach `roster-panel.js`, ohne Ringabhängigkeit)
- Modify: `public/css/app.css`, `src/Version.php` (`1.5.0`), `tests/HealthTest.php` (`1.5.0`), `tests/ui-checklist.md` (K8 bis K11, K15, K16, K19, D2; neu K26 Seitenleiste), `docs/STATUS.md`
- Test: `tools/ui-smoke/smoke.py`

**Interfaces:**
- Consumes: `panelSections`, `neighborId` (Task 1); `aside.side`, `openPanel`, `visibleRows()`, `load()`, `highlight` (Task 2).
- Produces: `class PlayerPanel` in `roster-panel.js`:
  - `constructor(aside, { writable: Set<string>, canCreate: boolean, onSaved: (id|null) => Promise<void>, onNavigate: (id) => void })`
  - `show(row|null, cols: string[])` mit `null` für „Neuer Spieler“, `close()`, `isDirty(): boolean`, `confirmLeave(): boolean` (nicht geändert: `true`, sonst `window.confirm('Änderungen verwerfen?')`), `currentId: number|null`.
- DOM: `aside.side` mit `h2` (Name oder „Neuer Spieler“), Untertitel (AK · Kaderstatus · Verein (Bundesland)), `button[aria-label="Schließen"]`, „Vorheriger“ und „Nächster“ (am Rand `disabled`), je Abschnitt `section > h3`. Bearbeitbare Felder wie bisher als `label[data-field=<key>]` mit Eingabe und `span.fe`. Nur lesbare Felder als `div.ro[data-field]` mit Text (`display()`). Fußleiste `.actions` mit „Abbrechen“ und „Speichern“ (fehlt ohne bearbeitbares Feld), daneben `span.saved`.

- [ ] **Step 1: Rauchtest anpassen und erweitern**

Alle Stellen mit `dialog[open]` und `button.link` „Bearbeiten“ im Spielerteil (K8, K9, K10, K15, K16, F11) auf `aside.side` und Klick auf `button.name` umstellen. Die Selektoren `label[data-field=…]` bleiben gleich. `expect(dialog).to_have_count(0)` wird zu: Seitenleiste bleibt offen, `span.saved` zeigt „Gespeichert.“. D2: Seitenleiste offen mit dem Namen des Befunds. Dialoge für Betreuer und Turniere bleiben unberührt.

Neu:

```python
check(f"{bname} F21: Nächster nach Filterwechsel springt zum ersten", side_name == first_row_name, (side_name, first_row_name))
check(f"{bname} F22: ungespeicherte Änderung – Rückfrage, „Abbrechen“ behält Wert", dialog_msg == "Änderungen verwerfen?" and value_kept, (dialog_msg, value_kept))   # page.once("dialog", d.dismiss())
check(f"{bname} F22: „OK“ verwirft und wechselt", side_name == other_name and not put_sent)
check(f"{bname} F22: Esc schließt (mit Rückfrage bei Änderung)", aside_hidden)
check(f"{bname} F23: coach – Seitenleiste nur lesend", ro_count > 0 and save_count == 0 and input_count == 0, (ro_count, save_count, input_count))
check(f"{bname} F23: basis – nur Abschnitt Stammdaten", sections == ["Stammdaten"], sections)
check(f"{bname} F24: Neuer Spieler ohne Nachname – Meldung, nichts gespeichert, Leiste offen", err_visible and count_unchanged)
check(f"{bname} F24: Neuer Spieler anlegen – Zeile erscheint, Leiste zeigt den neuen Spieler", created_in_table and side_name == "Neu, Nina")
```

- [ ] **Step 2: Rauchtest laufen lassen, er muss scheitern**

Run: `… smoke.py chromium`
Expected: K8 bis K16, D2, F11, F21 bis F24 FAIL.

- [ ] **Step 3: `PlayerPanel` umsetzen und in `roster.js` einhängen**

Übernommen aus `edit()`: Felder nur aus `writable`, beim Neuanlegen alle bearbeitbaren Felder, sonst die aus `cols`. Sperre des Jahrgangs, nur geänderte Felder schicken, Fehler am Feld, Hinweis an den Gesundheitsfeldern. Nach dem Speichern ruft `onSaved` `load()` auf. Die Leiste bleibt offen mit dem frisch geladenen Spieler und zeigt „Gespeichert.“. Nach dem Anlegen holt `onSaved` die neue ID aus der 201-Antwort (`{id}`). `openPanel(id)`, „Vorheriger“ und „Nächster“ (`neighborId(this.visibleRows(), id, ±1)`), ✕, Esc (Listener an der Leiste, nicht global) und „Neuer Spieler“ gehen alle über `confirmLeave()`. Die gewählte Zeile bekommt `tr.sel`.

- [ ] **Step 4: Aussehen der Seitenleiste in `app.css`**

`aside.side`: feste Breite `25rem`, `flex: none`, eigene Scrollleiste mit der Höhe von `.sc`, Fußleiste `position: sticky; bottom: 0`. Abschnitte mit Überschrift in `--muted`, Eingaben über die volle Breite. Die Tabelle daneben `flex: 1; min-width: 0`.

- [ ] **Step 5: Rauchtest in drei Browsern und PHP-Tests**

Run: `… smoke.py` und `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tests/run.php`
Expected: alle Prüfungen PASS. PHP-Tests grün, `HealthTest` mit `1.5.0`, keine SKIPPED.

- [ ] **Step 6: Checkliste, Version, Status, Commit**

Checkliste K8 bis K11, K15, K16, K19 und D2 auf die Seitenleiste umschreiben, K26 ergänzen (Seitenleiste: Abschnitte, Lesemodus, Vorheriger und Nächster, Rückfrage, Esc). `Version::NUMBER = '1.5.0'`. `docs/STATUS.md`: Abschnitt „Kaderliste: Oberfläche“ mit Stand, Testzahlen und Abweichungen.

```bash
git add public/js/roster-panel.js public/js/roster.js public/css/app.css src/Version.php tests/HealthTest.php tests/ui-checklist.md tools/ui-smoke/smoke.py docs/STATUS.md
git commit -m "feat: Seitenleiste zum Lesen und Bearbeiten in der Kaderliste"
```

Danach Review und Abschluss nach Weg A (`CLAUDE.md`). Paket 1.5.0 erst nach dem Zusammenführen bauen (`tools/package.php`).
