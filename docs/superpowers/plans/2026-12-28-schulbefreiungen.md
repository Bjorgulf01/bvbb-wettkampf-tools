# Schulbefreiungen aus dem Turnierplan – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Aus einem Turnier im Turnierplan entsteht je vorgemerktem Athleten ein Schreiben an die Schule mit der Bitte um Befreiung, gemeinsam druckbar oder als ein PDF.

**Architecture:** Ein neuer Endpunkt liefert nach Prüfung eines eigenen Rechts die Schule der ausgewählten Vorgemerkten und schreibt das Protokoll. Der Text entsteht in einem Modul ohne DOM, eine neue Seite zeigt ihn als Druckblätter wie beim Plan für Eltern. Gespeichert wird nichts außer dem Protokolleintrag.

**Tech Stack:** PHP 8.4 ohne Framework, MariaDB 10.11, statisches JavaScript ohne Build, eigener Test-Runner, Rauchtest mit Playwright.

**Spec:** `docs/superpowers/specs/2026-12-28-schulbefreiungen-design.md`

## Global Constraints

- Neues Recht `calendar.school_letters` (`read`), nur für `admin`. Der Server verlangt zusätzlich `calendar` read und `calendar.nominations` read.
- Aus `player_private` wird nur `school` gelesen, nur für die ausgewählten Vorgemerkten. `school_contact` wird nie ausgeliefert.
- Protokoll ohne Namen und ohne Schule. Schreiben werden nicht gespeichert.
- Keine neuen Abhängigkeiten, keine Aufrufe fremder Server. Aufbau nur über `dom.js`, keine Style-Attribute (CSP).
- Testdaten erfunden. Oberfläche deutsch mit „…“, Datum `TT.MM.JJJJ`, Bezeichner englisch.
- Migration trägt sich am Ende selbst in `schema_migrations` ein. Version am Ende von Task 2: `1.8.0`.
- Ein Zweig und ein Pull-Request je Task (`CLAUDE.md`, „Abschluss eines Tasks“). Datenbanktests und Rauchtest nie gleichzeitig, sie löschen `bvbb_test_…`. Auf dem MacBook mit `caffeinate -i` starten.

## Review Focus

1. Ein Athlet wird zwischen Öffnen der Seite und „Schreiben erstellen“ aus den Vormerkungen entfernt: 422, keine Schule verlässt den Server (Task 1).
2. Eine Person mit den Rollen Trainer und Kaderpflege, aber ohne das neue Recht: 403 und keine Schaltfläche (Task 1, Task 2).
3. Schule mit Umlauten, Zeilenumbruch oder HTML-Zeichen (`<b>8b</b> & Co`): erscheint als Text auf dem Blatt (Task 2).
4. Turnier über einen Jahres- oder Monatswechsel und reines Wochenendturnier: richtiger Vorschlag oder leere Felder mit Hinweis (Task 2).
5. Zeitraum nach dem Erstellen geändert: Die alten Blätter sind weg und lassen sich nicht drucken (Task 2).

---

### Task 1: Recht und Schnittstelle

**Files:**
- Create: `migrations/009_school_letters.sql`, `tests/CalendarSchoolLettersTest.php`
- Modify: `src/Api/CalendarController.php`, `src/Repo/CalendarRepo.php`, `tests/DbTest.php` (Matrix), `tests/AuthTest.php` (Rechte von `admin`)

**Interfaces – Produces:**
- `POST /api/calendar/events/{id}/school-letters` mit `{player_ids: list<int>, from: "JJJJ-MM-TT", to: "JJJJ-MM-TT"}` ergibt 200 `{event: {title, place, country, start_date, end_date}, athletes: [{player_id, last_name, first_name, school: string|null}]}`, Athleten nach Name sortiert. POST, damit keine Personendaten in der Adresse stehen und der CSRF-Schutz gilt.
- Fehler: 403 `forbidden` ohne Recht (vor jeder anderen Prüfung) und mit `fields` bei fremden Feldern, 404 `not_found`, 409 `cancelled` bei abgesagtem Turnier, 422 `invalid` mit `fields` (`player_ids`, `from`, `to`).
- `CalendarRepo::nomineeSchools(int $eventId, list<int> $playerIds): list<array{player_id: int, last_name: string, first_name: string, school: ?string}>`, nur Vorgemerkte dieses Turniers.
- `GET /api/me` nennt `calendar.school_letters: read` für `admin` (kommt von selbst aus der Tabelle).

- [ ] **Step 1: Write the failing tests.** In `tests/DbTest.php` die Matrix ergänzen: `'calendar.school_letters' => ['read', null, null, null, null, null, null]`, Kommentar „Schulbefreiungen (Migration 009)“. In `tests/AuthTest.php` bei `admin` nach `calendar.priority` ergänzen: `'calendar.school_letters' => 'read'`. Neue Datei `tests/CalendarSchoolLettersTest.php` mit `CalendarTestEnv`: Turnier 1 „Muster-RLT“ vom 10. bis 11.04.2027 in Übungshausen; vorgemerkt sind Ankerlund, Zoé (Schule `"Müßig-Schule, 8b\nFrau Öztürk"`, `school_contact` `geheim@example.org`), Böhmwald, Jörg (ohne Zeile in `player_private`) und Çelikhain, Mia (Schule `'   '`); Dornfels, Kai ist nicht vorgemerkt. Hilfsfunktion `$letters($env, array $change = [], string $person = 'admin', int $id = 1): Response` mit Grundwerten `['player_ids' => [1, 2, 3], 'from' => '2027-04-09', 'to' => '2027-04-09']`.

```php
'Schreiben: Turnier und Schule der Ausgewählten, sonst nichts' =>
    assertSame([200, ['event' => ['title' => 'Muster-RLT', 'place' => 'Übungshausen', 'country' => null, 'start_date' => '2027-04-10', 'end_date' => '2027-04-11'],
        'athletes' => [
            ['player_id' => 1, 'last_name' => 'Ankerlund', 'first_name' => 'Zoé', 'school' => "Müßig-Schule, 8b\nFrau Öztürk"],
            ['player_id' => 2, 'last_name' => 'Böhmwald', 'first_name' => 'Jörg', 'school' => null]]]], [$res->status, $res->body]); // player_ids [2, 1]
    // player_ids [3]: school ist null, nur Leerzeichen zählt als fehlend
'Schreiben: Protokoll ohne Namen und Schule' =>
    assertSame([['school_letters', 'calendar_event', 1, 'athletes: 3, 2027-04-09 to 2027-04-09']], $rows);
    // nach jedem abgelehnten Aufruf: kein Eintrag mit action school_letters
'Schreiben: nur mit dem eigenen Recht (Review Focus 2)' =>
    // trainer, trainer-leitung, pruefer, kaderpflege: 403 ['error' => 'forbidden']
    // trainer zusätzlich mit Rolle roster_editor (user_roles), neue CalendarTestEnv: 403
    // coach bekommt calendar.school_letters read, neue CalendarTestEnv: 200; ohne calendar.nominations: 403
'Schreiben: nur Vorgemerkte (Review Focus 1)' =>
    // [1, 4], [1, 99]: 422 ['player_ids'], und 'Müßig' steht nicht im Body
    // passiv gewordener Vorgemerkter: 200
'Schreiben: ungültige Eingaben' =>
    // player_ids: [], '1', ['1'], [1, 1], null → 422 ['player_ids']; {"a": 1} → 422 ['player_ids']
    // from '2027-02-30', '09.04.2027', null → 422 ['from']; to vor from → 422 ['to']
    // from '2027-03-26' → 422 ['from'], '2027-03-27' → 200; to '2027-04-26' → 422 ['to'], '2027-04-25' → 200
    // Feld 'school' → 403 mit fields ['school']; Body null, [], [1] → 422 invalid_body; Turnier 99 → 404
'Schreiben: abgesagt 409 cancelled, in die Abrechnung übernommen 200'
```

- [ ] **Step 2: Run** `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tests/run.php CalendarSchoolLetters`, erwartet: FAIL (404 statt 200). Ebenso `DbTest` und `Auth`, erwartet: FAIL in Matrix und Rechten.
- [ ] **Step 3: Implement.** `009_school_letters.sql` im Aufbau wie `008_seed_calendar.sql`: ein `INSERT INTO role_permissions … SELECT` für `admin`, `calendar.school_letters`, `read`, danach der Eintrag in `schema_migrations`. Kopfkommentar: Das Recht gibt genau das private Feld `school` frei, weitere Rollen nur nach Entscheidung des Projektinhabers. Im Controller `private const LETTER_FIELDS = ['player_ids', 'from', 'to']`, `private const LETTER_MARGIN_DAYS = 14` und `schoolLetters(Request $r, array $params): Response`. Reihenfolge: Rechte, Body, Turnier, abgesagt, Eingaben, Abfrage, Protokoll. Liefert `nomineeSchools` weniger Zeilen als angefragt, gilt 422 `player_ids`. Abfrage und Protokoll in einer Transaktion. Die Schule wird getrimmt, leer ergibt `null`.
- [ ] **Step 4: Run** dieselben Filter und danach alle Tests (`php tests/run.php`), erwartet: 0 failed, 0 skipped.
- [ ] **Step 5: Commit** `git commit -m "feat: school letter data with its own permission"`

### Task 2: Seite, Druckblätter und Auslieferung 1.8.0

**Files:**
- Create: `public/js/school-letter.js` (ohne DOM), `public/js/planning-letters.js`
- Modify: `public/js/planning-list.js` (Schaltfläche), `public/js/planning.js`, `public/js/home.js` (Route), `public/css/print.css`, `public/js/admin.js` (Protokolltexte), `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`, `tools/dev-env/seed-preview.php`, `src/Version.php`, `tests/HealthTest.php`, `README.md`

**Interfaces:**
- Consumes: `POST /api/calendar/events/{id}/school-letters` aus Task 1; `GET /api/calendar/events/{id}/athletes` (`own`, `up`, `exceptions` mit `nominated`); `fullName(a)` aus `planning-list.js`, `san(x)` aus `print.js`, `formatTerm(start, end)` aus `money.js`.
- Produces:
  - `schoolDays(start: string, end: string): {from: string, to: string} | null` – erster und letzter Montag-bis-Freitag-Tag im Zeitraum, `null` bei reinem Wochenende.
  - `letterPeriod(from: string, to: string): string` – `am Freitag, 09.04.2027,` oder `von Donnerstag, 08.04.2027, bis einschließlich Freitag, 09.04.2027,`.
  - `letterText(event, athlete, from, to): {subject: string, intro: string, facts: [string, string][], request: string}`.
  - `renderSchoolLetters(box, sess, eventId: number): Promise<void>`, Adresse `#/planung/schulbefreiung/{id}`.

Fester Wortlaut:

| Teil | Text |
|---|---|
| Absender | `Badminton-Verband Berlin-Brandenburg e.V.` mit Logo `img/bvbb-logo.svg` |
| Anschrift | `An die Schulleitung`, darunter die Schule oder eine leere Linie |
| Datum | `Datum: TT.MM.JJJJ` (heute) |
| `subject` | `Bitte um Befreiung vom Unterricht: {Vorname Nachname}` |
| Anrede | `Sehr geehrte Damen und Herren,` |
| `intro` | `{Vorname Nachname} ist vom Badminton-Verband Berlin-Brandenburg für folgende Veranstaltung vorgesehen:` |
| `facts` | `Veranstaltung`, `Ort` (sonst `steht noch nicht fest`, Land nur außerhalb Deutschlands), `Termin` |
| `request` | `Wir bitten Sie, {Vorname Nachname} {letterPeriod} vom Unterricht zu befreien.` |
| Schluss | `Vielen Dank für Ihre Unterstützung.` · `Mit freundlichen Grüßen` · Linie mit `Name, Funktion` |
| Hinweis Wochenende | `Das Turnier liegt am Wochenende. Bitte den Tag der Anreise eintragen.` |
| Hinweis Schule | `Ohne Schule in der Kaderliste: {Namen}. Bitte auf dem Blatt ergänzen.` (nur am Bildschirm) |

- [ ] **Step 1: Write the failing smoke checks** in `smoke.py`, Funktion `planning_letters(browser, bname)`, aufgerufen nach `planning_list_readers`. Sie legt als „Ada Verwaltung“ über die Schnittstelle ein eigenes Turnier im Testjahr mit drei Vorgemerkten an und setzt bei einem `school` auf `<b>8b</b> & Müßig-Schule`, beim zweiten eine normale Schule, beim dritten keine.
  - TS1 (Modul): `schoolDays('2027-04-09', '2027-04-12')` = 09. bis 12.; `('2027-04-10', '2027-04-11')` = `null`; `('2027-12-30', '2028-01-02')` = 30. bis 31.12.2027; `('2027-05-01', '2027-05-04')` = 03. bis 04.05.; `letterPeriod` für einen und zwei Tage wie oben.
  - TS2: Schaltfläche „Schulbefreiungen“ öffnet die Seite, alle drei sind angekreuzt. Beim Wochenendturnier sind beide Felder leer und der Hinweis steht da.
  - TS3: nach dem Ausfüllen drei Blätter `.letter`, je Blatt genau ein Name, kein Text aus `CONTACT_KEYS` außer der Schule, `<b>8b</b> & Müßig-Schule` steht als Text da, der dritte steht im Hinweis „Ohne Schule“.
  - TS4: einen Athleten abwählen oder ein Datum ändern: keine `.letter` mehr, „Drucken / Als PDF speichern“ fehlt.
  - TS5: `document.title` ist `Schulbefreiung_{start_date}_{san(title)}`, ohne Namen; nach „Zurück“ wieder „Turnierplanung“.
  - TS6: Druckansicht ohne Bedienelemente und Hinweise; in Chromium ergibt `page.pdf()` drei Seiten (Treffer von `rb"/Type\s*/Page\b"` im PDF).
  - TS7: „Lena Leitung“, „Tina Training“, „Paul Prüfer“ und „Karl Kaderpflege“ sehen die Schaltfläche nicht, die Adresse führt zu „Turniere“.
  - TS8: ohne Überlauf bei 375 und 768 px; ohne Auswahl oder Datum eine Meldung und keine Anfrage; abgesagtes Turnier und Turnier ohne Vormerkung ohne Schaltfläche.
- [ ] **Step 2: Run** den Rauchtest nach `tools/ui-smoke/README.md`, erwartet: FAIL ab TS1.
- [ ] **Step 3: Implement `school-letter.js`** mit den Signaturen oben. Tage immer als lokales Datum aus den Teilen von `JJJJ-MM-TT` bilden wie in `invite.js`, nie über `new Date(iso)`.
- [ ] **Step 4: Implement die Seite.** Schaltfläche in `details(e)` neben „Einladungstext für Spond“, nur mit `sess.can('calendar.school_letters')`, bei `e.nominated > 0` und nicht abgesagt. `planning.js`: Unterseite `schulbefreiung` ohne eigenen Reiter, „Turnierplan“ bleibt aktiv, die Schaltfläche „Zurück zum Turnierplan“ führt nach `#/planung/turniere`. Ohne Recht oder ohne gültige Nummer gilt `turniere`. `home.js`: Muster um `schulbefreiung\/[1-9]\d{0,9}` erweitern. Titel, Ort und Termin zeigt die Seite erst aus der Antwort; für den Vorschlag der Tage liefert die Liste der Turniere (`fetchEvents`) das Turnier, bei Aufruf über die Adresse wird es in den vorhandenen Jahren gesucht. Jede Änderung im Formular entfernt die Blätter. 422 `player_ids` zeigt „Die Vormerkungen haben sich geändert. Bitte neu laden.“
- [ ] **Step 5: Implement den Druck.** Ein Blatt ist `article.print-paper.letter`; in `print.css` beginnt jedes weitere auf einer neuen Seite (`break-before: page`). Schrift und Ränder wie bei den anderen Blättern, Zeilenumbrüche der Schule bleiben (`white-space: pre-line`).
- [ ] **Step 6: Auslieferung.** `Version::NUMBER` und `HealthTest` auf `1.8.0`. `admin.js`: `school_letters: 'Schulbefreiungen erstellt'` und Objekt `calendar_event: 'Kalenderturnier'`. `seed-preview.php`: erfundene Schule für zwei Vorschau-Athleten, einer der Vorgemerkten bleibt ohne. README: Absatz unter „Turniere planen und bewerten“, Zeile „Schulbefreiungen erstellen“ in der Rechtetabelle (nur `admin`), „Von 1.7.0 auf 1.8.0“ mit `009_school_letters.sql`. Checkliste TS1 bis TS8, darin: PDF in Firefox und in Safari auf dem iPad, ein Blatt je Seite.
- [ ] **Step 7: Run** alle PHP-Tests, danach den vollständigen Rauchtest in Chromium, Firefox und WebKit, erwartet: 0 Fehler, 0 übersprungen.
- [ ] **Step 8: Commit** `git commit -m "feat: school exemption letters from the tournament plan (1.8.0)"`
- [ ] **Step 9: Abnahme** nach dem Zusammenführen: Paket 1.8.0 bauen, in der Apache-Vorschau bereitstellen, `check-abnahme.php` 14 von 14 OK, der Projektinhaber geht TS1 bis TS8 durch.

## Offen beim Projektinhaber

Vorlage des heutigen Schreibens (Wortlaut, Anschrift des Verbands) und weitere Rollen für `calendar.school_letters`. Beides lässt sich später ohne Umbau ändern: der Wortlaut in `school-letter.js` und `planning-letters.js`, die Rollen mit einer kurzen Migration.
