# Turnierabrechnung Stufe 2c: Ablauf – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ein Turnier läuft von „Planung“ über „In Abrechnung“ und „Zur Prüfung“ bis „Geprüft“, mit Bestätigung je Betreuer, eingefrorenen Daten, Export für netXP und einem geprüften Ausdruck.

**Architecture:** Eine Klasse ohne Datenbank (`TournamentFlow`) entscheidet alle Statuswechsel. Der `TournamentsController` wendet sie bei jedem Zugriff und nach jeder Änderung an, Änderungen laufen in einer Transaktion mit gesperrtem Turnier. Prüfung und Export bekommen eigene Controller. Eingefrorene Werte liegen je Zeile und gehen den Live-Werten vor, wo sie gesetzt sind.

**Tech Stack:** PHP 8.4 ohne Framework, MariaDB 10.11, statisches JavaScript ohne Build, eigener Test-Runner, Rauchtest mit Playwright.

**Spec:** `docs/superpowers/specs/2026-11-29-turnierabrechnung-design.md`, Abschnitte 8.7 bis 8.13 und vor allem 8.15.

## Global Constraints

- Status: `planning`, `accounting`, `review`, `checked`. „Heute“ gilt in `Europe/Berlin`, die Datenbank speichert UTC. Kein cron.
- Rechte: `tournaments.review` write und `tournaments.export` write nur für `admin` und `reviewer`. `coach` und `lead_coach` bekommen nichts Neues.
- Beträge in ganzen Cent. Der Browser rechnet nichts.
- Protokoll nur mit Aktion und Feldnamen: keine Namen, keine Beträge, kein Kommentartext.
- Kontaktdaten, SpoMed- und Anti-Doping-Texte werden nie kopiert oder exportiert. Gastspieler stehen nie in der netXP-Datei.
- Friedrichsdorf bleibt bei 1.458,61 € / 843,50 € / 615,11 € (Berlin 538,22 €, Brandenburg 76,89 €).
- Keine neuen Abhängigkeiten. Aufbau nur über `dom.js`. Testdaten erfunden.
- **Nummern:** Dieser Plan nennt Migration `010` und `011` und Version `1.9.0`, weil `009` und `1.8.0` für die Schulbefreiungen vorgesehen sind. Kommt 2c zuerst, die jeweils nächste freie Nummer nehmen und den anderen Plan anpassen.
- Ein Zweig und ein Pull-Request je Task (`CLAUDE.md`). Datenbanktests und Rauchtest nie gleichzeitig. Task 1 hängt an nichts, 2 bis 6 bauen aufeinander auf.

## Review Focus

1. Ein Betreuer speichert eine Ausgabe, während der letzte andere bestätigt: Sie ist vor dem Einfrieren drin oder wird mit 409 abgelehnt, nie danach geändert (Task 3).
2. Zwei Personen öffnen gleichzeitig die Übersicht, wenn ein Turnier fällig ist: ein Wechsel, ein Protokolleintrag (Task 2).
3. Ein Athlet wechselt den Verein nach „Geprüft“, dann wird wieder geöffnet: Aufteilung und Ausdruck bleiben gleich (Task 3).
4. Ein Betreuer ist aus dem Turnier entfernt, hat aber noch Auslagen: Er blockiert den Wechsel nicht, sein Name wird mit eingefroren (Task 3).
5. Namen und Vereine mit Umlauten, Semikolon oder Anführungszeichen im Export: Spalten bleiben richtig (Task 4).

---

### Task 1: Vereinsnummer als Pflichtfeld

**Files:** Modify `src/Api/ClubsController.php`, `src/Repo/ClubRepo.php`, `public/js/clubs.js`, `tests/ImportApiTest.php` (Vereinspflege), `tools/dev-env/seed-preview.php` (erfundene Nummern), `tools/ui-smoke/smoke.py`

**Interfaces – Produces:** `PUT /api/clubs` nimmt `member_no` an. `ClubRepo::create()` und `update()` kennen `member_no`; `imported_at` setzt weiter nur der Import.

**Geändert am 29.12.2026 (Projektinhaber):** „Vorhandene Nummer ist fest“ gilt erst, wenn der Import sie bestätigt hat (`imported_at` gesetzt, `member_no_fixed` in der Antwort). Bis dahin ist sie änderbar, aber nicht löschbar (Entwurf 8.15).

- [ ] **Step 1: Write the failing tests** in `tests/ImportApiTest.php`:

```php
'Vereine: neue Vereine brauchen eine Nummer'
    // {name, state} ohne member_no → 422 ['clubs.0.member_no']; mit '08-0123' → 200, in der Liste '08-0123'
    // '', null, '123', '8-0123', '09-0123', '08-01234', "08-0123\n" → 422; ' 08-0123 ' → gespeichert als '08-0123'
'Vereine: aktiver Verein ohne Nummer braucht sie beim Ändern'
    // {id, short} → 422 ['clubs.0.member_no']; mit Nummer → 200; {id, active: false} ohne Nummer → 200
    // schon inaktiv und bleibt inaktiv: Änderung ohne Nummer → 200; wieder aktiv ohne Nummer → 422
'Vereine: vorhandene Nummer ist fest'
    // andere Nummer → 403 ['error' => 'forbidden', 'fields' => ['member_no']], nichts gespeichert; dieselbe → 200
'Vereine: doppelte Nummer'
    // schon vergeben oder zweimal in einer Anfrage → 422 ['error' => 'duplicate_member_no', 'fields' => ['clubs.1.member_no']]
```

  Der vorhandene Test, der `member_no` und `imported_at` mit 403 erwartet, verlangt danach nur noch `imported_at`.
- [ ] **Step 2: Run** `php tests/run.php ImportApi` im Container, erwartet: FAIL.
- [ ] **Step 3: Implement.** Im Browser wird die Spalte „Vereinsnummer“ zum Eingabefeld (Platzhalter `08-0000`), wenn der Verein keine hat, sonst bleibt sie Text. Meldung bei Fehler: `Vereinsnummer fehlt oder ist ungültig (Format 08-0000).`, bei Doppelten `Diese Vereinsnummer ist schon vergeben.`
- [ ] **Step 4: Run** alle Tests und den Rauchtest (neue Prüfung VN1: Verein anlegen ohne Nummer, Feld markiert, mit Nummer gespeichert), erwartet: 0 Fehler.
- [ ] **Step 5: Commit** `feat: member number is required when maintaining clubs`

### Task 2: Status, Uhr und Aufteilung ohne zählende Köpfe

**Files:**
- Create: `migrations/010_tournament_flow.sql`, `migrations/011_seed_tournament_flow.sql`, `src/Domain/TournamentFlow.php`, `tests/TournamentFlowTest.php`, `tests/TournamentFlowApiTest.php`
- Modify: `src/Domain/Settlement.php`, `src/Api/TournamentsController.php`, `src/Repo/TournamentRepo.php`, `tests/DbTest.php`, `tests/AuthTest.php`, `tests/SettlementTest.php`, die vier `Tournament…ApiTest.php` (feste Uhr)

**Interfaces – Produces:**
- Migration 010: `tournament_coaches` + `confirmation ENUM('submitted','none') NULL`, `confirmed_by INT UNSIGNED NULL` (FK `users`); `tournaments` + `reviewed_name VARCHAR(190) NULL`, `revision SMALLINT UNSIGNED NOT NULL DEFAULT 1`, `replaced_checked_at DATETIME NULL`; `tournament_expenses` + `frozen_payer_name VARCHAR(205) NULL`; Tabelle `tournament_exports` (`id`, `tournament_id` FK CASCADE, `kind ENUM('netxp','guests')`, `created_at`, `created_by` FK, `rows_json LONGTEXT`). Migration 011: die beiden Rechte.
- `Settlement::compute()` ergänzt `mode: 'split'|'bvbb'|'blocked'`. `split` bei `heads.total > 0` und `no_state = 0`; `bvbb` bei `total = 0`, `no_state = 0` und mindestens einem Athleten; sonst `blocked`. `split` im Ergebnis bleibt wie bisher.
- `TournamentFlow::dueStatus(string $status, string $endDate, string $today): string` – `planning` wird `accounting`, sobald `$today > $endDate`; `accounting` wird `planning`, sobald `$endDate >= $today`; sonst unverändert.
- `TournamentFlow::readyForReview(list<?string> $confirmations, string $settlementMode): bool` – mindestens ein Betreuer, keiner `null`, mindestens einmal `submitted`, Modus nicht `blocked`.
- `TournamentsController::__construct(PDO, Permissions, AuthGuard, ?Closure $clock = null)` nach dem Muster des `CalendarController`.
- `TournamentRepo::lock(int $id): ?array` – wie `find()`, mit `SELECT … FOR UPDATE`.

- [ ] **Step 1: Write the failing tests.** `TournamentFlowTest`: `dueStatus('planning', '2026-03-01', '2026-03-01')` = `planning`, mit `'2026-03-02'` = `accounting`; `('accounting', '2026-03-02', '2026-03-02')` = `planning`; `review` und `checked` nie verändert. `readyForReview([], 'split')`, `(['submitted', null], 'split')`, `(['none', 'none'], 'split')`, `(['submitted'], 'blocked')` = false; `(['submitted', 'none'], 'bvbb')` = true. `SettlementTest`: Friedrichsdorf `split`; nur Absagen `bvbb`, Zuschuss = Ausgaben minus Eigenanteile; Absage und Gast `bvbb`; zählender ohne Bundesland `blocked`, auch neben anderen; keine Athleten `blocked`. `TournamentFlowApiTest` mit fester Uhr:

```php
'Wechsel: am Tag nach dem Enddatum in Abrechnung'
    // Ende 01.03.2026. Uhr 01.03.2026 23:59 Berlin: planning. 02.03.2026 00:00 Berlin (23:00 UTC): accounting, in GET Liste und GET Turnier
    // Protokoll: ['status', 'tournament', id, 'planning to accounting'], user_id NULL, nach drei Aufrufen genau ein Eintrag
'Wechsel: läuft auch vor einer Änderung'     // DELETE ohne vorheriges GET am Tag danach → 403, Turnier noch da
'Enddatum berichtigt: zurück auf Planung'    // PUT end_date auf heute → planning, Bestätigungen leer, löschen geht wieder
'Unsichtbares Turnier: 404, kein Protokoll-Leck'
```

- [ ] **Step 2: Run** die Filter, erwartet: FAIL. **Step 3: Implement.** Der Wechsel in der Übersicht läuft als bedingtes `UPDATE … WHERE id = ? AND status = 'planning'`, protokolliert wird nur bei einer geänderten Zeile. Jede Schreibroute öffnet zuerst die Transaktion, sperrt mit `lock()`, führt den fälligen Wechsel aus und prüft danach Rechte und Werte. Die bestehende Prüfreihenfolge (404, 403 Felder, 422, 403 Rechte) bleibt. Ein fälliger Wechsel wird auch gespeichert, wenn die Anfrage danach abgelehnt wird.
- [ ] **Step 4: Run** alle Tests und den Rauchtest, erwartet: 0 failed, 0 skipped. Vorhandene Prüfungen, die an einem vergangenen Turnier löschen oder „Planung“ erwarten, bekommen ein Turnier in der Zukunft; geprüft wird weiter dasselbe. **Step 5: Commit** `feat: tournaments move to accounting after they end`

### Task 3: Bestätigen, einfrieren, prüfen, zurückgeben, wieder öffnen

**Files:**
- Create: `src/Api/TournamentReviewController.php`, `src/Repo/TournamentFlowRepo.php` (Bestätigen, Einfrieren, Prüfvermerke), `tests/TournamentReviewApiTest.php`
- Modify: `src/Api/TournamentsController.php`, `src/Repo/TournamentRepo.php`, `src/Domain/TournamentAccess.php`, `public/index.php` (Controller eintragen)

**Interfaces – Produces:**
- `PUT /api/tournaments/{id}/coaches/{cid}/confirmation` mit `{confirmation: 'submitted'|'none'|null}` → 200 `{status, coach}`. `null` nimmt zurück.
- `POST /api/tournaments/{id}/check` mit `{}` → `{status: 'checked'}`; `POST …/return` und `POST …/reopen` mit `{comment}` (1 bis 1000 Zeichen, Zeilenumbruch erlaubt) → `{status: 'accounting'}`.
- `GET /api/tournaments/{id}` ergänzt im Turnier `reviewed_name`, `reviewed_at`, `return_comment`, `revision`, `replaced_checked_at`, je Betreuer `confirmation`, `confirmed_by_name` und `can_confirm: list<'submitted'|'none'|'undo'>`, in `can` `review`, `reopen`, `export`, dazu `blockers: list<'no_coach'|'no_submission'|'no_state'|'no_athletes'>`.
- Fehler: 409 `wrong_status`, 409 `has_expenses` (bei `none`), 409 `confirmed` (eigene Ausgaben gesperrt), 403 `forbidden`, 422 `invalid`.

Wer was darf (Status `accounting`):

| | sich selbst „vollständig“ | sich selbst „nichts“ | andere „nichts“ | andere „vollständig“ | zurücknehmen |
|---|---|---|---|---|---|
| Betreuer des Turniers | ja | ohne Auslagen und Vorschuss | ohne Auslagen und Vorschuss | nein | die eigene und jedes „nichts“ |
| Prüfer, Administrator | ja | ohne Auslagen und Vorschuss | ohne Auslagen und Vorschuss | ja | jede |

„Auslagen“ sind Ausgaben mit diesem Betreuer als Zahler oder von seinem Konto angelegt.

- [ ] **Step 1: Write the failing tests** in `TournamentReviewApiTest.php` (Turnier mit zwei Betreuern, je ein Athlet BER, BRA, Absage und Gast):

```php
'Bestätigen: Tabelle der Rechte'             // jede Zelle, dazu fremder Trainer 404, kaderpflege 404, in planning/review/checked 409 wrong_status
'Bestätigen: der letzte löst Zur Prüfung aus' // status review, Protokoll 'status' 'accounting to review' ohne Person
'Bestätigen: alle none reicht nicht'         // bleibt accounting, blockers ['no_submission']
'Bestätigen: fehlendes Bundesland'           // blockers ['no_state']; Bundesland am Verein gesetzt, nächstes GET → review
'Bestätigt: eigene Ausgaben und Vorschuss gesperrt' // POST/PUT/DELETE expenses, PUT coaches/{cid} → 409 confirmed; nach Zurücknehmen 200
'Administrator ändert Ausgabe eines Bestätigten' // dessen confirmation wird null, der andere bleibt
'Letzter Unbestätigter wird entfernt'        // → review; entfernter Betreuer mit Auslagen blockiert nicht (Review Focus 4)
'Eingefroren'
    // nach review: Spieler umbenannt, Verein gewechselt, Bundesland geändert, Betreuer umbenannt → GET und settlement unverändert
    // alle Schreibrouten 403, keine Kontaktfelder in tournament_participants
'Prüfen'                                     // trainer und trainer-leitung 403, pruefer 200: reviewed_name, reviewed_at; zweites check 409
'Prüfer, der zugleich Betreuer ist, darf prüfen'
'Zurückgeben'                                // comment '', '  ', 1001 Zeichen, fehlt → 422; danach accounting, alle confirmation null, frozen_* leer, Kommentar im GET
'Wieder öffnen (Review Focus 3)'
    // revision 2, replaced_checked_at = altes reviewed_at, reviewed_* leer; frozen_* bleibt, Vereinswechsel ohne Wirkung
    // Athlet entfernt und neu hinzugefügt: neuer Verein; nach erneutem Bestätigen und Prüfen revision 2, Kommentar leer
'Gleichzeitig (Review Focus 1)'              // zweite PDO-Verbindung hält lock(); innodb_lock_wait_timeout 1: Ausgabe wird nicht gespeichert
'Protokoll ohne Namen, Beträge und Kommentar'
```

- [ ] **Step 2: Run**, erwartet: FAIL. **Step 3: Implement.** Eine Zeile gilt als eingefroren, wenn `frozen_last_name`, `frozen_name` oder `frozen_payer_name` gesetzt ist; dann kommen alle Anzeigefelder aus `frozen_*`, auch wenn einzelne leer sind. Lesen für Anzeige, Aufteilung, Warnungen und Export läuft über dieselbe Abfrage. Einfrieren füllt nur Zeilen, die noch nicht eingefroren sind. Nach jeder erfolgreichen Änderung und bei jedem Laden prüft der Controller `readyForReview()`. Der Übergang gehört in dieselbe Transaktion wie die Änderung.
- [ ] **Step 4: Run** alle Tests, erwartet: 0 failed, 0 skipped. **Step 5: Commit** `feat: confirm, review, return and reopen tournaments`

### Task 4: Export für netXP und Gastspielerliste

**Files:** Create `src/Domain/NetxpExport.php`, `src/Api/TournamentExportController.php`, `tests/NetxpExportTest.php`, `tests/TournamentExportApiTest.php`; Modify `src/Repo/TournamentRepo.php`

**Interfaces – Produces:**
- `NetxpExport::rows(array $tournament, array $participants, string $kind): list<array{player_id, name, player_no, club, contest, total_cents, member_no}>` und `NetxpExport::csv(array $rows): string` im Format aus Entwurf 8.10.
- `POST /api/tournaments/{id}/exports` mit `{kind: 'netxp'|'guests'}` → 200 `{filename, csv}`, gespeichert in `tournament_exports`. Dateiname `netXP_JJJJ-MM-TT_Ort.csv` oder `Gastspieler_JJJJ-MM-TT_Ort.csv`. Der Browser speichert den Text als Datei.
- `GET /api/tournaments/{id}` ergänzt `exports: [{kind, at, by_name}]` (je Art der letzte) und `export_changes: [{kind, name, old_cents, new_cents}]`; `null` heißt „nicht dabei“.
- Fehler: 403 ohne Recht, 409 `wrong_status` in `planning`, 409 `empty`, 409 `member_no_missing` mit `clubs` und `athletes` (ohne Verein).

- [ ] **Step 1: Write the failing tests.** `NetxpExportTest`: Kopfzeile und Bytes genau (BOM, `;`, CRLF, `12,00`), Friedrichsdorf neun Zeilen mit Summe 843,50 € und Absage `41,00` mit `(Absage)`; 0 € fehlt; Gast nur in `guests`, Vereins-ID leer; Name `Müller; "Mo"` wird in Anführungszeichen gesetzt und verdoppelt (Review Focus 5). `TournamentExportApiTest`: Rechte je Rolle (trainer 403, pruefer und admin 200); Verein ohne Nummer 409 und nichts gespeichert; Nummer nach dem Einfrieren ergänzt → 200; Betrag geändert, Athlet entfernt, Athlet dazu → drei Einträge in `export_changes`, sichtbar auch für den Trainer; neuer Export leert die Liste; Änderung nur am Gast erscheint nur bei `guests`; Protokoll `export` nur mit Art und Anzahl.
- [ ] **Step 2: Run**, erwartet: FAIL. **Step 3: Implement.** Die Vereinsnummer ist `frozen_member_no`, ersatzweise die Nummer des Vereins mit demselben Namen in der Vereinsliste.
- [ ] **Step 4: Run** alle Tests, erwartet: 0 failed, 0 skipped. **Step 5: Commit** `feat: export participant fees for netXP`

### Task 5: Oberfläche für Ablauf, Prüfung und Export

**Files:** Create `public/js/tournament-flow.js`; Modify `public/js/tournament.js`, `public/js/tournaments.js`, `public/js/admin.js` (Protokolltexte), `public/css/app.css`, `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`

**Interfaces – Consumes:** alle Felder aus Task 2 bis 4. **Produces:** `flowSection(v): HTMLElement`, oben im Turnier vor den Stammdaten, ab `accounting`.

Texte:

| Stelle | Text |
|---|---|
| Schaltflächen je Betreuer | `Meine Eingaben sind vollständig` · `Für … bestätigen` · `Reicht nichts ein` · `Zurücknehmen` |
| Stand je Betreuer | `bestätigt am TT.MM.JJJJ` · `bestätigt durch …` · `reicht nichts ein (festgehalten durch …)` · `offen` |
| Sperren | `Mindestens ein Betreuer muss etwas einreichen.` · `Einem Athleten fehlt das Bundesland. Bitte den Verein prüfen.` · `Es ist kein Athlet eingetragen.` · `Es ist kein Betreuer eingetragen.` |
| Prüfung | `Als geprüft markieren` · `Zurückgeben` · `Wieder öffnen` |
| Kommentar | `Zurückgegeben: …` · `Wieder geöffnet: …`, Pflichtfeld `Was soll geändert werden?` |
| Export | `Liste für netXP` · `Gastspieler (von Hand abrechnen)` · vor erneutem Export `Zuletzt exportiert am TT.MM.JJJJ. Noch einmal exportieren?` |
| Hinweis | `Nach dem netXP-Export geändert: Name 60,00 € → 30,00 €`, statt Betrag `nicht dabei` |

- [ ] **Step 1: Write the failing smoke checks** AB1 bis AB8: Übersicht zeigt „x von y bestätigt“; Trainerin bestätigt sich und hält „Reicht nichts ein“ für einen anderen fest; danach „Zur Prüfung“ und alle Felder nur lesend; Prüfer gibt ohne Kommentar nicht zurück, mit Kommentar steht er oben; Prüfer markiert als geprüft und öffnet wieder; Trainerin sieht weder Prüf- noch Export-Schaltflächen; Export lädt eine Datei, Änderung danach zeigt den Hinweis; Doppelklick löst jede Aktion nur einmal aus, 375 und 768 px ohne Überlauf.
- [ ] **Step 2: Run**, erwartet: FAIL ab AB1. **Step 3: Implement.** Schaltflächen entstehen nur aus `can` und `can_confirm`, nie aus der Rolle. Prüfen, Zurückgeben und Wieder öffnen fragen vorher nach.
- [ ] **Step 4: Run** Rauchtest in drei Browsern, erwartet: 0 Fehler. **Step 5: Commit** `feat: tournament flow, review and export in the interface`

### Task 6: Ausdruck, Vorschau-Daten, Auslieferung 1.9.0

**Files:** Modify `public/js/print.js`, `public/js/tournament.js` (`splitTable`, `splitHints`), `tools/dev-env/seed-preview.php`, `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`, `src/Version.php`, `tests/HealthTest.php`, `README.md`, `CLAUDE.md` nur nach Rückfrage

- [ ] **Step 1: Write the failing smoke checks:**
  - AD1: bis `checked` steht „Entwurf, nicht geprüft“ auf jeder Seite, danach nicht mehr. Im Feld „sachlich und rechnerisch richtig“ stehen Name und Datum des Prüfers.
  - AD2: ab `revision` 2 und geprüft steht `Korrigierte Fassung 2, ersetzt die Fassung vom TT.MM.JJJJ` auf jeder Seite, der Dateiname endet auf `_Fassung-2`. Wieder geöffnet und noch nicht geprüft: nur der Entwurfsvermerk.
  - AD3: Modus `bvbb`: Spalten „Gesamt“ und „BVBB“, keine Spalte Berlin oder Brandenburg, in Turnier und Ausdruck.
  - AD4: Friedrichsdorf zeigt in Übersicht, Turnier, Ausdruck und netXP-Datei dieselben Beträge.
- [ ] **Step 2: Run**, erwartet: FAIL. **Step 3: Implement.** Vorschau-Daten: je ein Turnier in jedem der vier Status, eins ausgefallen, eins in Fassung 2; Statuswechsel nicht vom Tagesdatum abhängig machen.
- [ ] **Step 4: Auslieferung.** Version `1.9.0`, README: Abschnitt „Turnier abrechnen und prüfen“ mit Rechtetabelle, „Von 1.8.0 auf 1.9.0“ mit beiden Migrationen und dem Hinweis, dass vergangene Turniere beim ersten Öffnen auf „In Abrechnung“ springen.
- [ ] **Step 5: Run** alle PHP-Tests und den vollständigen Rauchtest in Chromium, Firefox und WebKit, erwartet: 0 Fehler, 0 übersprungen. **Step 6: Commit** `feat: reviewed printout and release 1.9.0`
- [ ] **Step 7: Abnahme** nach dem Zusammenführen: Paket 1.9.0 in der Apache-Vorschau, der Projektinhaber geht AB1 bis AB8 und AD1 bis AD4 durch und liest eine netXP-Datei mit erfundenen Daten in netXP ein, sofern das ohne Buchung geht.

## Vor dem Echtbetrieb

Betreuer tragen selbst ein. Deshalb muss vorher die echte Anmeldung stehen (Entwurf, Abschnitt 5). Lokal und auf dem Test-Webspace läuft 2c mit der Testanmeldung.
