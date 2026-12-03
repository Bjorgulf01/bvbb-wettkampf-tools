# Turnierabrechnung Stufe 2b: Abrechnung – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ein Turnier lässt sich abrechnen. Der Server berechnet aus Athleten, Ausgaben, sonstigen Einnahmen und Vorschüssen die Summen, die Aufteilung Berlin/Brandenburg und die Erstattung je Betreuer. Die Ansicht des Turniers und die neue Druckansicht zeigen genau diese Werte. Das Beispiel Friedrichsdorf ergibt die neuen Abnahmewerte.

**Architecture:** Ein reiner Rechenkern `App\Domain\Settlement` ohne Datenbank. Das Repo liefert ihm die Zeilen eines Turniers, der Controller hängt das Ergebnis als `settlement` an `GET /api/tournaments/{id}` und den Zuschuss an die Übersicht. Neu sind eine Tabelle für sonstige Einnahmen (Migration 006), Endpunkte für Einnahmen und Vorschuss sowie die Druckansicht `#/turniere/{id}/druck` im Layout des Prototyps. Der Browser rechnet nichts.

**Tech Stack:** Bestehend: PHP 8.4 ohne Framework, eigener Test-Runner (`php tests/run.php`), MariaDB 10.11, statisches JavaScript ohne Build (`public/js/*.js`, `dom.js`, `money.js`), Rauchtest mit Playwright in Docker (`tools/ui-smoke/smoke.py`).

**Spec:** `docs/superpowers/specs/2026-11-29-turnierabrechnung-design.md` (im Claude-Projekt `claude/design-turnierabrechnung-etappe-2.md`). Dieser Plan setzt Abschnitt 7 (Stufe 2b), 8.4 (sonstige Einnahmen), 8.6, 8.7 (Rechnung und Warnung, die Sperre kommt mit 2c), 8.11 (ohne Prüfername) und 9 um. Baut auf Stufe 2a auf (`docs/superpowers/plans/2026-11-29-turnierabrechnung-2a.md`, zusammengeführt als Pull-Request #33).

## Festlegungen dieses Plans

Ergänzen das Design, wo es dem Plan die Wahl lässt (zur Prüfung durch Torsten mit der Freigabe des Plans):

- **Wer zählt bei der Aufteilung:** Ein Athlet zählt, wenn sein Fall weder `cancel` noch `guest` ist und sein Verein das Bundesland `BER` oder `BRA` hat. Gäste zählen also auch dann nicht, wenn man den Fall von Hand gesetzt hat und der Verein ein Bundesland hat. Wer weder abgesagt noch Gast ist, aber kein Bundesland hat, zählt nicht und erscheint im Ergebnis als `heads.no_state`. Dazu gehören ein BVBB-Verein ohne Bundesland und ein Spieler ohne Vereinszuordnung mit Fall „Normal“. Die Oberfläche zeigt dann einen Hinweis.
- **Rundung der Aufteilung:** Berlin = `Betrag × Köpfe Berlin / Köpfe gesamt`, kaufmännisch auf den Cent. Bei negativem Betrag wird der Betrag ohne Vorzeichen gerundet, und das Vorzeichen kommt wieder dazu. Brandenburg bekommt immer den Rest, so dass Berlin + Brandenburg = Gesamt in jeder Zeile genau aufgeht. Zuschuss je Spalte = Ausgaben − Einnahmen dieser Spalte.
- **Kein zählender Kopf:** Die Aufteilung ist `null` (Anzeige „–“). Summen und Erstattungen gibt es trotzdem.
- **Erstattung:** Für jeden Betreuer des Turniers und für jeden Zahler einer Ausgabe, der nicht mehr Betreuer des Turniers ist (in 2a so erlaubt), gilt: Auslagen = Summe seiner Ausgaben, Saldo = Auslagen − Vorschuss. Positiv heißt Erstattung, negativ „Rückzahlung an den Verband“. Betreuer ohne Auslagen und ohne Vorschuss stehen mit 0 in der Liste, im Ausdruck nur, wenn der Saldo nicht 0 ist.
- **Vorschuss eintragen:** Jeder Betreuer trägt nur seinen eigenen Vorschuss ein. Mit `tournaments.all` write geht es für alle. Erlaubt sind 0 bis 10.000.000 Cent.
- **Sonstige Einnahmen:** Eintragen, ändern und löschen darf jeder, der das Turnier bearbeiten darf (`TournamentAccess::canEdit`). Eine Einschränkung auf selbst angelegte Zeilen gibt es nicht: Diese Einnahmen gehen an den Verband und betreffen keinen Betreuer persönlich. Beträge sind −10.000.000 bis 10.000.000 Cent und nicht 0, die Beschreibung ist Pflicht.
- **Druckansicht** als eigene Route im bestehenden `index.html`, mit `@media print` in `public/css/print.css`. Das Logo kommt als Datei `public/img/bvbb-logo.svg` aus dem Prototyp, weil die Content-Security-Policy nur `'self'` erlaubt. Der vorgeschlagene PDF-Dateiname entsteht über `document.title` = `JJJJ-MM-TT_Ort_Maßnahme` (wie `fname()` im Prototyp). Das Feld „sachlich und rechnerisch richtig“ bleibt in 2b leer, Name und Datum des Prüfers kommen mit 2c.
- **Übersicht:** Die Spalte „Zuschuss“ zeigt den Gesamtzuschuss (Ausgaben − Einnahmen), auch ohne Aufteilung.
- Version nach dieser Stufe: **1.4.0**.

## Global Constraints

- Alle Regeln aus `CLAUDE.md`, `docs/STATUS.md` und den Global Constraints von Plan 2a gelten weiter (Rechte auf dem Server, 403 bei fremden oder nicht schreibbaren Feldern, 404 bei nicht sichtbaren Turnieren, Protokoll nur mit Feldnamen, Texte wie `PlayerInput`, keine fremden Server).
- Alle Beträge sind ganze Cent, gerechnet wird nur in PHP mit ganzen Zahlen (`intdiv`), nie mit Fließkommazahlen.
- Bildschirm, Druckansicht und Übersicht zeigen dieselben Werte, weil alle aus `Settlement` kommen. Der Browser rechnet keine Summen.
- Im Ausdruck stehen nie Kontaktdaten, Geburtsdatum, SpoMed- oder Anti-Doping-Text. Von Athleten nur die Felder aus Plan 2a (Name, Vorname, Verein, Kürzel, Bundesland, m/w, Jahrgang, AK, Kaderstatus) und ihr Eigenanteil.
- Bis „Geprüft“ (kommt mit 2c) trägt der Ausdruck auf jeder Seite den Vermerk „Entwurf, nicht geprüft“. In 2b gilt das immer.
- Neue Migration als Schema-Datei, die sich am Ende selbst einträgt, mit `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.

## Review Focus

1. **Rundung geht auf:** Bei 3 Köpfen (1 Berlin, 2 Brandenburg) und 100 Cent Ausgaben ergibt sich Berlin 33 und Brandenburg 67. Bei 1 Cent ist es Berlin 0 und Brandenburg 1, bei −100 Cent Berlin −33 und Brandenburg −67. In jeder Zeile gilt Berlin + Brandenburg = Gesamt. Test in Task 1.
2. **Kein zählender Kopf:** Ein Turnier nur mit Absagen und Gästen hat `split` `null`, es gibt keinen Fehler und keine Division durch null. Die Oberfläche zeigt „–“, der Ausdruck ebenso. Test in Task 1, Task 4 und Task 5.
3. **Zahler, der kein Betreuer mehr ist:** Seine Auslagen erscheinen trotzdem mit Namen in den Erstattungen und im Ausdruck. Test in Task 1 und Task 3.
4. **Fremder Vorschuss:** Ein Trainer setzt den Vorschuss eines anderen Betreuers: 403. Ein negativer Vorschuss: 422. Ein Vorschuss größer als die Auslagen ergibt „Rückzahlung an den Verband“ mit dem Betrag ohne Vorzeichen. Test in Task 3 und Task 5.
5. **Ausdruck ohne Privates und mit Vermerk:** Die Druckansicht enthält keine E-Mail-Adresse, Telefonnummer, kein Geburtsdatum und keinen Text aus SpoMed oder Anti Doping, auch nicht als `admin`. Jede Druckseite trägt „Entwurf, nicht geprüft“. Die Summen im Ausdruck sind dieselben wie in der Turnieransicht. Test in Task 5.

---

### Task 0: Plan ins Repository, Referenzwerte nachziehen

**Files:**
- Create: `docs/superpowers/plans/2026-12-02-turnierabrechnung-2b.md` (dieser Plan, unverändert, liefert der Projektinhaber)
- Modify: `docs/README.md` (Zeile für den Plan), `CLAUDE.md` (Abschnitt „Referenzwerte aus dem Prototyp“), `docs/superpowers/specs/2026-11-29-turnierabrechnung-design.md` (durch die Projektfassung vom 02.12.2026 ersetzen, liefert der Projektinhaber; geändert sind nur 8.2, 8.3 und 8.5 wegen Task 0b)

- [ ] **Step 1:** Zweig `docs-turnierabrechnung-2b`, Plan ablegen, Zeile in `docs/README.md`: `superpowers/plans/2026-12-02-turnierabrechnung-2b.md` zu `claude/umsetzungsplan-turnierabrechnung-2b.md`.
- [ ] **Step 2:** In `CLAUDE.md` den Abschnitt „Referenzwerte aus dem Prototyp“ ersetzen (Design 9, Torsten 29.11.2026): Absagen zählen bei der Aufteilung nicht mit. Beispiel Friedrichsdorf mit 9 Athleten, davon einer abgesagt, zählend 7 Berlin und 1 Brandenburg:

  | | Gesamt | Berlin | Brandenburg |
  |---|---|---|---|
  | Ausgaben | 1.458,61 € | 1.276,28 € | 182,33 € |
  | Einnahmen | 843,50 € | 738,06 € | 105,44 € |
  | Zuschuss | 615,11 € | 538,22 € | 76,89 € |

  Erstattung an die Person, die privat verauslagt hat: 5,20 €. Die alten Werte (Berlin 546,76 €) gelten nicht mehr. Die AK-Beispiele bleiben.
- [ ] **Step 3:** Abschluss wie ein Task (Pull-Request, Freigabe abwarten). Commit: `git commit -m "docs: plan 2b and new reference values"`

### Task 0b: Stammdaten neu anordnen, Zahler „Kreditkarte (BVBB)“ (Wünsche Torsten, 02.12.2026)

Kleine Korrekturen an der Oberfläche aus 2a, nur `public/js/tournament.js` (Funktionen `masterSection` und Ausgaben) und `public/css/app.css`. Die Schnittstelle bleibt unverändert.

**Files:**
- Modify: `public/js/tournament.js`, `public/css/app.css`, `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`

**Interfaces:**
- Produces: Abschnitt „Stammdaten“ mit dieser Anordnung, auf schmalen Bildschirmen (iPad hochkant, Telefon) untereinander:
  1. Zeile: **Maßnahme**, allein und über die volle Breite (der Text kann sehr lang sein).
  2. Zeile: **Ort**, allein und über die volle Breite.
  3. Zeile: **von**, **bis** und **Eigenanteil je Athlet (€)** nebeneinander. Die Beschriftung lautet jetzt „Eigenanteil je Athlet (€)“ statt „Grundbetrag je Athlet (€)“.
  4. Zeile: **Hinweise**, über die volle Breite (wie bisher).
- Das Feld **Konto** entfällt in dieser Ansicht (Torsten, 02.12.2026). Es bleibt im Dialog „Neues Turnier“, in der Schnittstelle und im Ausdruck. „Stammdaten speichern“ schickt es nicht mehr.
- **Zahler „Kreditkarte (BVBB)“** (Torsten, 02.12.2026): Überall, wo die Oberfläche den Zahler „Kreditkarte“ anbietet oder anzeigt, heißt er jetzt „Kreditkarte (BVBB)“. Das betrifft die Auswahl im Formular der Ausgaben und die Spalte „Zahler“ in der Tabelle der Ausgaben. Gemeint ist immer die Kreditkarte des Verbands. In der Schnittstelle bleibt es `payer_coach_id: null`.
- Die drei Prozentfelder (Geschwisterkind, Absage, anderer Landesverband) und der Hinweis „Die Sätze wurden beim Anlegen …“ entfallen in dieser Ansicht. Die Sätze werden weiter beim Anlegen aus der Verwaltung übernommen und gelten für das Turnier. Sie lassen sich in der Oberfläche aber nicht mehr je Turnier ändern (Design 8.2, angepasst am 02.12.2026). `PUT /api/tournaments/{id}` nimmt sie weiter an, damit nichts bricht. „Stammdaten speichern“ schickt sie nicht mehr.

- [ ] **Step 1: Write the failing smoke checks:**
  - Als `trainer` im Seed-Turnier: Das Feld „Maßnahme“ ist mindestens so breit wie der Abschnitt minus Innenabstand und steht allein in seiner Zeile. „von“, „bis“ und „Eigenanteil je Athlet (€)“ stehen bei 1280 px Breite auf einer Höhe (gleiche `top`-Position).
  - Es gibt im Abschnitt kein Feld „Geschwisterkind (%)“, „Absage (%)“, „anderer Landesverband (%)“ oder „Konto“. Der Dialog „Neues Turnier“ fragt das Konto weiter ab.
  - Eine Maßnahme mit 150 Zeichen wird ganz angezeigt und gespeichert.
  - Ein geänderter Eigenanteil wird gespeichert, und die Beträge der Athleten ändern sich wie bisher.
  - Bei 768 px Breite (iPad hochkant) läuft nichts über den Rand.
  - Die Zahler-Auswahl im Formular der Ausgaben bietet „Kreditkarte (BVBB)“ an, und eine so bezahlte Ausgabe zeigt in der Tabelle „Kreditkarte (BVBB)“. Der Text „Kreditkarte“ allein kommt in der Turnieransicht nicht mehr vor.
  - Prüfungen aus 2a, die die Prozentfelder in den Stammdaten erwarten, werden angepasst statt gelöscht. Die Sätze prüft der Rauchtest weiter in der Verwaltung (W1 bis W6).
- [ ] **Step 2: Run** den Rauchtest. Erwartet: FAIL.
- [ ] **Step 3: Implement.** Feste Reihen mit CSS-Grid im Abschnitt `.master`, keine neuen Abhängigkeiten.
- [ ] **Step 4: Run** den Rauchtest in Chromium, Firefox und WebKit. Erwartet: grün. Die Punkte in `tests/ui-checklist.md` (T-Reihe) anpassen.
- [ ] **Step 5: Commit** `git commit -m "fix: tournament master data layout, payer label Kreditkarte (BVBB)"`

### Task 1: Rechenkern `Settlement`

**Files:**
- Create: `src/Domain/Settlement.php`, `tests/SettlementTest.php`

**Interfaces:**
- Produces: `App\Domain\Settlement`
  - `static share(int $amountCents, int $part, int $total): int`: kaufmännisch gerundeter Anteil `amount × part / total`, mit Rundung ohne Vorzeichen bei negativem Betrag (Festlegungen). Voraussetzung `$total > 0`, sonst `InvalidArgumentException`.
  - `static compute(array $participants, array $expenses, array $incomes, array $coaches): array`
- Eingaben von `compute`:
  - `$participants`: `list<{fee_case: string, fee_cents: int, state: ?string}>`
  - `$expenses`: `list<{amount_cents: int, payer_coach_id: ?int, payer_name: ?string}>`
  - `$incomes`: `list<{amount_cents: int}>`
  - `$coaches`: `list<{coach_id: int, name: string, advance_cents: int}>` (Betreuer des Turniers, `name` als „Name, Vorname“)
- Ausgabe von `compute` (alle Beträge in Cent):
  - `heads`: `{ber, bra, total, cancelled, guests, no_state}`
  - `expenses`: `{total, card}` (`card` = Ausgaben mit Zahler `null`)
  - `income`: `{fees, other, total}` (`fees` = Summe aller `fee_cents`, auch von Absagen und Gästen)
  - `subsidy_cents`: `expenses.total − income.total`
  - `split`: `null` oder `{expenses: {total, ber, bra}, income: {total, ber, bra}, subsidy: {total, ber, bra}}`
  - `reimbursements`: `list<{coach_id, name, is_coach, expenses_cents, advance_cents, balance_cents}>`, sortiert nach `name`, dann `coach_id`. `is_coach` ist `false` für Zahler, die nicht mehr Betreuer sind.

- [ ] **Step 1: Write the failing tests** `tests/SettlementTest.php`:
  - **Friedrichsdorf (Design 9):**
    - Athleten: 3× `normal` BER 15000, 1× `normal` BRA 15000, `special` BER 3000 und 2250, 2× `special` BER 7500, 1× `cancel` BER 4100.
    - Ausgaben: 83200, 17560, 18085, 2740, 400, 9660, 10442, 490, 274, 365, 1355, 770 mit Zahler `null`, dazu 520 mit Zahler 2 („Glimmer, Jost“).
    - Betreuer: 1 „Strößel, Maja“ und 2 „Glimmer, Jost“, beide ohne Vorschuss.
    - Erwartet:
      - `heads` = `{ber:7, bra:1, total:8, cancelled:1, guests:0, no_state:0}`
      - `expenses` = `{total:145861, card:145341}`, `income` = `{fees:84350, other:0, total:84350}`, `subsidy_cents` 61511
      - `split.expenses` = `{145861, 127628, 18233}`, `split.income` = `{84350, 73806, 10544}`, `split.subsidy` = `{61511, 53822, 7689}`
      - `reimbursements`: Glimmer mit `balance_cents` 520, Strößel mit 0
  - **Review Focus 1:** `share(100, 1, 3)` = 33, `share(1, 1, 2)` = 1 (0,5 aufgerundet), `share(-100, 1, 3)` = −33, `share(-1, 1, 2)` = −1. Bei Ausgaben 100 und Köpfen 1 BER und 2 BRA: Berlin 33, Brandenburg 67. Bei Ausgaben 1 und 1 BER, 1 BRA: Berlin 1, Brandenburg 0. Für jede Zeile gilt Berlin + Brandenburg = Gesamt.
  - **Review Focus 2:** Nur ein `cancel` und ein `guest` (State `null`): `split` ist `null`, `heads.total` 0, `income.fees` enthält beide Beträge, keine Ausnahme.
  - **Zählregel:** Ein `guest` mit State `BER` zählt nicht (`guests` 1). Ein `normal` mit State `null` zählt nicht (`no_state` 1). Ein `sibling` BRA zählt.
  - **Review Focus 3:** Eine Ausgabe 1000 mit Zahler 9 („Alt, Ali“), der nicht in `$coaches` steht, ergibt einen Eintrag mit `is_coach` false und `balance_cents` 1000.
  - **Vorschuss:** Betreuer mit Vorschuss 5000 und Auslagen 2000 ergibt `balance_cents` −3000. Ohne Auslagen und ohne Vorschuss ergibt sich 0.
  - **Sonstige Einnahmen:** 2000 und −500 ergeben `income.other` 1500, `income.total` = Gebühren + 1500.
  - `share(…, …, 0)` wirft `InvalidArgumentException`.
- [ ] **Step 2: Run** `php tests/run.php Settlement`. Erwartet: FAIL, Klasse fehlt.
- [ ] **Step 3: Implement** `Settlement`. Nur ganze Zahlen. `share` mit `intdiv(2 * abs($amount) * $part + $total, 2 * $total)` und Vorzeichen.
- [ ] **Step 4: Run** `php tests/run.php Settlement`. Erwartet: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat: settlement core with Berlin/Brandenburg split and reimbursements"`

### Task 2: Sonstige Einnahmen (Migration und Schnittstelle)

**Files:**
- Create: `migrations/006_tournament_incomes.sql`, `tests/TournamentIncomesApiTest.php`
- Modify: `src/Repo/TournamentRepo.php`, `src/Api/TournamentsController.php`, `tests/DbTest.php`

**Interfaces:**
- Produces: Tabelle `tournament_incomes`:
  - `id`, `tournament_id` (FK, `ON DELETE CASCADE`)
  - `description VARCHAR(190) NOT NULL`, `amount_cents INT NOT NULL`
  - `created_by INT UNSIGNED NULL` (FK `users`), `created_at`
- Produces in `TournamentRepo`:
  - `incomes(int $tournamentId): list<{id, description, amount_cents, created_by_name}>` (nach `id`)
  - `addIncome(int $tournamentId, array $data, ?int $createdBy): int`
  - `updateIncome(int $incomeId, array $data, array $current): list<string>`
  - `removeIncome(int $incomeId): void`
- Produces:
  - `POST /api/tournaments/{id}/incomes` mit `{description, amount_cents}` ergibt 201 `{income:{…}}`.
  - `PUT /api/tournaments/{id}/incomes/{iid}` mit einem Teil davon ergibt `{income:{…}}`.
  - `DELETE /api/tournaments/{id}/incomes/{iid}` ergibt `{deleted:true}`.
  - `GET /api/tournaments/{id}` enthält `tournament.incomes`.
- Regeln (Festlegungen):
  - Sichtbar, sonst 404. Fremde Felder ergeben 403. Werte prüfen (422). `canEdit`, sonst 403.
  - `description` Text 1 bis 190, Pflicht. `amount_cents` ganze Zahl, nicht 0, −10.000.000 bis 10.000.000.
  - Eine Einnahme eines anderen Turniers ergibt 404.
  - Protokoll mit `object_type` `tournament`: `income_add`, `income_update` (Feldnamen, nur bei echter Änderung), `income_remove`.

- [ ] **Step 1: Write the failing tests:**
  - `DbTest`: Tabelle vorhanden, InnoDB und `utf8mb4_unicode_ci`. Löschen des Turniers löscht seine Einnahmen.
  - Trainer A trägt „Zuschuss Verein für Bälle“ mit 2000 ein: 201, `GET` zeigt sie.
  - Trainer B (Betreuer desselben Turniers) ändert sie auf 2500: 200.
  - `pruefer` ändert: 403. Ein Trainer ohne Zugriff bekommt für `POST`, `PUT` und `DELETE` 404.
  - `amount_cents` 0, `"2000"` und 10.000.001 ergeben 422. Fehlende Beschreibung ergibt 422. `created_by` im Body ergibt 403.
  - Eine Einnahme-ID aus einem anderen Turnier im Pfad ergibt 404.
  - Das Protokoll nennt bei `income_update` `amount_cents`, aber keinen Betrag und keine Beschreibung.
- [ ] **Step 2: Run** `php tests/run.php TournamentIncomes` und `php tests/run.php Db`. Erwartet: FAIL.
- [ ] **Step 3: Implement.** Routen vor `/{id}` registrieren wie die Ausgaben. Prüfreihenfolge wie in Plan 2a Task 6.
- [ ] **Step 4: Run** `php tests/run.php`. Erwartet: alle grün.
- [ ] **Step 5: Commit** `git commit -m "feat: other incomes per tournament"`

### Task 3: Vorschuss und Abrechnung in der Schnittstelle

**Files:**
- Modify: `src/Repo/TournamentRepo.php`, `src/Api/TournamentsController.php`
- Create: `tests/TournamentSettlementApiTest.php`

**Interfaces:**
- Consumes: `Settlement::compute` (Task 1), `incomes()` (Task 2), vorhandene `participants()`, `expenses()`, `coaches()`.
- Produces in `TournamentRepo`:
  - `coaches()` liefert zusätzlich `advance_cents` und `confirmed_at` (ISO-Datum oder `null`)
  - `setAdvance(int $tournamentId, int $coachId, int $cents): bool` (`false`, wenn der Betreuer nicht zum Turnier gehört)
  - `settlementInputs(int $tournamentId): array{participants, expenses, incomes, coaches}` in der Form von `Settlement::compute`
- Produces:
  - `PUT /api/tournaments/{id}/coaches/{cid}` mit `{advance_cents}` ergibt `{coach:{coach_id, last_name, first_name, active, is_me, advance_cents, confirmed_at}}`.
    - Ein Betreuer, der nicht zum Turnier gehört, ergibt 404.
    - Ohne `tournaments.all` write nur für sich selbst, sonst 403.
    - `canEdit` muss gelten.
    - 0 bis 10.000.000, sonst 422. Andere Felder ergeben 403.
    - Protokoll `advance` mit `object_type` `tournament`, Zusammenfassung `fields: advance_cents`.
  - `GET /api/tournaments/{id}` enthält zusätzlich `settlement` (Ausgabe von `Settlement::compute`) und in `tournament.coaches` je `advance_cents`.
  - `GET /api/tournaments` liefert je Turnier zusätzlich `subsidy_cents` (aus `Settlement::compute`, nur für sichtbare Turniere berechnet).
  - Die Warnung `club_without_state` bleibt. Neu ist `no_state` (`detail` „Name, Vorname“) für Athleten, die nicht abgesagt und kein Gast sind und keinem Verein der Vereinsliste zugeordnet sind.
- Die Route `PUT /api/tournaments/{id}/coaches/{cid}` wird vor `PUT /api/tournaments/{id}/coaches` und vor `/{id}` registriert. Bei Bedarf prüfen, ob der Router die längere Route trennt.

- [ ] **Step 1: Write the failing tests** (`tests/TournamentSettlementApiTest.php`, Aufbau wie `TournamentsApiTest`).
  - **Abnahme Friedrichsdorf über die Schnittstelle:**
    - Vereine SVBB, SG EBT, SC Siemensstadt (BER) und BC Potsdam (BRA).
    - Neun erfundene Athleten wie im Design 9, mit Fällen und überschriebenen Beträgen über `POST …/participants`.
    - Betreuer „Strößel, Maja“ (verknüpft mit `trainer`) und „Glimmer, Jost“ (verknüpft mit `trainer-kaderpflege`).
    - Die 13 Ausgaben aus Task 1 mit den Kostenpunkten aus dem Prototyp: Unterkunft 832,00; Reisekosten 175,60 / 180,85 / 27,40; Verpflegung 4,00 / 96,60 / 104,42 / 4,90 / 2,74 / 3,65 / 13,55 / 7,70; Reisekosten 5,20 mit Zahler Glimmer, eingetragen von Glimmer.
    - Erwartet: `GET` liefert in `settlement` genau die Werte aus Task 1. `GET /api/tournaments` zeigt `subsidy_cents` 61511.
  - **Vorschuss (Review Focus 4):**
    - Trainer Strößel setzt seinen eigenen Vorschuss auf 10000: 200. Danach `balance_cents` −10000.
    - Strößel setzt den Vorschuss von Glimmer: 403.
    - `admin` setzt den Vorschuss von Glimmer auf 300: 200, Saldo 220.
    - −1, `"100"` und 10.000.001 ergeben 422. `confirmed_at` im Body ergibt 403.
    - Ein Betreuer, der nicht zum Turnier gehört, ergibt 404.
    - Ein Trainer ohne Zugriff bekommt 404.
  - **Review Focus 3:** `admin` entfernt Glimmer als Betreuer. Seine Ausgabe bleibt. `settlement.reimbursements` enthält Glimmer mit `is_coach` false und 520.
  - **Review Focus 2:** Ein Turnier nur mit einer Absage: `settlement.split` `null`, Status 200.
  - **Warnung:** Ein Athlet ohne Vereinszuordnung mit Fall `normal` (über `PUT` gesetzt) ergibt die Warnung `no_state`, und `settlement.heads.no_state` ist 1.
  - **Sonstige Einnahme:** Eine Einnahme von 2000 erhöht `income.other` und senkt `subsidy_cents` um 2000.
- [ ] **Step 2: Run** `php tests/run.php TournamentSettlement`. Erwartet: FAIL.
- [ ] **Step 3: Implement.** Die Namen für `Settlement` kommen aus `coaches` beziehungsweise aus `payer_name` der Ausgaben.
- [ ] **Step 4: Run** `php tests/run.php`. Erwartet: alle grün, auch die vorhandenen Tests von Plan 2a. Die Antworten haben dort nur zusätzliche Schlüssel, daher sollten sie unverändert grün bleiben. Falls nicht, nur Erwartungen ergänzen, keine streichen.
- [ ] **Step 5: Commit** `git commit -m "feat: settlement, advances and subsidy in tournaments api"`

### Task 4: Oberfläche – Abrechnung im Turnier und Zuschuss in der Übersicht

**Files:**
- Modify: `public/js/tournament.js`, `public/js/tournaments.js`, `public/css/app.css`, `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`

**Interfaces:**
- Consumes: `settlement`, `tournament.incomes`, `tournament.coaches[].advance_cents`, `warnings` aus `GET /api/tournaments/{id}`. Dazu `POST`/`PUT`/`DELETE …/incomes`, `PUT …/coaches/{cid}` und `subsidy_cents` aus `GET /api/tournaments`. Für die Ausgabe `formatEuro` aus `money.js`.
- Produces in `tournament.js`:
  - **Abschnitt „Einnahmen“** (nach „Ausgaben“):
    - Eigenanteile als Summe mit Hinweis „aus den Athleten“.
    - Darunter die sonstigen Einnahmen mit Hinzufügen, Bearbeiten und Löschen (nur mit `can.edit`).
    - Summe „Gesamteinnahmen“.
  - **Abschnitt „Abrechnung“:**
    - Tabelle Gesamt / Berlin (x/n) / Brandenburg (y/n) mit Ausgaben, Einnahmen und Zuschuss.
    - Ohne Aufteilung „–“ in Berlin und Brandenburg, dazu der Hinweis „Keine zählenden Athleten mit Bundesland. Abgesagte und Gastspieler zählen nicht.“
    - Mit `heads.no_state` > 0 zusätzlich „{n} Athleten ohne Bundesland zählen nicht. Verein in der Vereinsliste prüfen.“
  - **Abschnitt „Erstattungen“:**
    - Je Eintrag aus `reimbursements`: Name, Auslagen, Vorschuss, „Erstattung“ oder „Rückzahlung an den Verband“ mit Betrag ohne Vorzeichen.
    - Zahler, die kein Betreuer mehr sind, mit „(nicht mehr Betreuer)“.
    - Das Feld Vorschuss ist bearbeitbar beim eigenen Eintrag und mit `tournaments.all` write bei allen, über `parseEuro`.
  - Schaltfläche „Druckansicht“ führt zu `#/turniere/{id}/druck`.
  - Nach jeder Änderung das Turnier neu laden. Keine Summen im Browser berechnen.
- Produces in `tournaments.js`: Die Spalte „Zuschuss“ zeigt `formatEuro(subsidy_cents)`.

- [ ] **Step 1: Write the failing smoke checks:**
  - Als `trainer` im Seed-Turnier: Eine sonstige Einnahme „Zuschuss Verein“ mit „20,00“ erscheint, und „Gesamteinnahmen“ steigt um 20,00 €.
  - Eigener Vorschuss „100,00“ ohne Auslagen zeigt „Rückzahlung an den Verband 100,00 €“. Das Feld Vorschuss eines anderen Betreuers ist nicht bearbeitbar.
  - Review Focus 2: Ein Turnier nur mit einer Absage zeigt in Berlin und Brandenburg „–“ und den Hinweis.
  - Die Übersicht zeigt in „Zuschuss“ denselben Betrag wie die Abrechnung des Turniers.
  - `pruefer` sieht alle drei Abschnitte nur lesend.
- [ ] **Step 2: Run** den Rauchtest. Erwartet: FAIL.
- [ ] **Step 3: Implement.** Inhalte nur über `dom.js`, Beträge rechtsbündig.
- [ ] **Step 4: Run** den Rauchtest in Chromium, Firefox und WebKit. Erwartet: grün. `tests/ui-checklist.md` um die Punkte ergänzen.
- [ ] **Step 5: Commit** `git commit -m "feat: incomes, advances and settlement in tournament view"`

### Task 5: Druckansicht

**Files:**
- Create: `public/js/print.js`, `public/css/print.css`, `public/img/bvbb-logo.svg`
- Modify: `public/index.html` (Stylesheet `print.css`), `public/js/home.js` (Route `#/turniere/{id}/druck`, vor `#/turniere/{id}` prüfen), `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`, `tools/package/Packager.php` und `tests/PackagerTest.php` (nur falls `public/img/` nicht schon mitkommt)

**Interfaces:**
- Consumes: `GET /api/tournaments/{id}` (alles inklusive `settlement`), `formatEuro`, `formatTerm`, `Version` aus `GET /api/health` oder eine Konstante im Modul (Festlegung des Umsetzers, Hauptsache die Fußzeile zeigt die laufende Version).
- Produces: `renderPrint(root, sess, id: number)` in `print.js`.
  - Leiste nur am Bildschirm (`noprint`): „Zurück“, „Drucken / Als PDF speichern“ (`window.print()`).
  - Beim Öffnen wird `document.title` auf `JJJJ-MM-TT_Ort_Maßnahme` gesetzt (Zeichen `\ / : * ? " < > |` und Leerraum wie in `fname()` des Prototyps ersetzen). Beim Verlassen wird der alte Titel wiederhergestellt.
- Inhalt in dieser Reihenfolge (Design 8.11, Layout wie `prototype/turnierabrechnung.html`):
  1. Kopf: „Abrechnung“, „Badminton-Verband Berlin-Brandenburg e.V.“, Logo rechts.
  2. Vermerk „Entwurf, nicht geprüft“: oben auffällig. Im Druck auf jeder Seite über ein Element mit `position: fixed` im `@media print`.
  3. Stammdaten: Maßnahme, Ort, Termin (`formatTerm`), Konto.
  4. Teilnehmer:
     - Spalten Nr., Name, Verein (Kürzel, sonst Name), BL, m/w, Jg., AK, Kader, Vermerk.
     - Der Vermerk ist „abgesagt“ bei Fall `cancel` und „anderer LV“ bei `guest`.
     - Darunter „Teilnehmer gesamt: n · zählend Berlin: x · Brandenburg: y“ und die Legende „Kader: LK = Landeskader, SK = Sparringkader, NK1/NK2 = Bundeskader“.
  5. Betreuer: Namen.
  6. Ausgaben:
     - Spalten Nr., Datum, Kostenpunkt, Beschreibung, Betrag, gezahlt durch („Kreditkarte (BVBB)“ oder Name), Fremdwährung (Notiz).
     - Summen: Gesamtausgaben, „davon mit Kreditkarte (BVBB) gezahlt“, je Zahler „davon verauslagt von {Name}“.
  7. Einnahmen:
     - Eigenanteile je Athlet mit Name, Fall (Text), Grund und Betrag. Absagen und Gäste stehen mit drin.
     - Darunter die sonstigen Einnahmen und „Gesamteinnahmen“.
  8. Aufteilung und Verbuchung: Tabelle wie in Task 4, ohne Aufteilung „–“.
  9. Erstattungen: nur Einträge mit Saldo ungleich 0, mit „Erstattungsbetrag an {Name}: …“ beziehungsweise „Rückzahlung an den Verband von {Name}: …“, dazu Auslagen und Vorschuss.
  10. Informationen: nur wenn nicht leer.
  11. Unterschriften: „Ort, Datum“, „Unterschrift Abrechnende/r“, „sachlich und rechnerisch richtig“ (in 2b leer).
  12. Fußzeile: „Turnierabrechnung v{Version} · Ausdruck vom TT.MM.JJJJ“.
- Texte der Fälle: `normal` „Eigenanteil“, `sibling` „Geschwisterkind“, `cancel` „Absage“, `guest` „anderer Landesverband“, `special` „Sonderregelung“. Ist ein Betrag überschrieben, folgt der Grund.
- `print.css`: A4, Rand 14 mm, Schrift 11 bis 12 pt, Tabellenzeilen nicht über Seiten trennen (`break-inside: avoid`), Überschriften nicht allein am Seitenende, alle Bedienelemente (`.noprint`, Leiste von `index.html`) im Druck ausgeblendet.

- [ ] **Step 1: Write the failing smoke checks:**
  - Als `admin` im Friedrichsdorf-Turnier aus dem Seed (siehe Task 6, für den Rauchtest vorher anlegen) die Druckansicht öffnen.
    - Es erscheinen „1.458,61 €“, „843,50 €“, „615,11 €“, „538,22 €“, „76,89 €“ und „Erstattungsbetrag an Glimmer, Jost: 5,20 €“.
    - Dieselben Beträge stehen in der Turnieransicht.
  - Review Focus 5:
    - Der Seitentext enthält keine der E-Mail-Adressen und Telefonnummern der Seed-Spieler, kein `@`, kein Geburtsdatum im Format `TT.MM.JJJJ` außer Termin und Ausdruckdatum und keinen SpoMed-Text.
    - Der Vermerk „Entwurf, nicht geprüft“ ist sichtbar.
    - Mit `page.emulate_media(media="print")` sind Leiste und Schaltflächen unsichtbar, der Vermerk sichtbar.
  - `document.title` ist `2026-02-27_Friedrichsdorf_A-RLT-U11-U13`. Nach „Zurück“ ist der alte Titel wieder da.
  - Review Focus 2: Die Druckansicht eines Turniers ohne zählende Köpfe zeigt „–“.
  - Ein Trainer ohne Zugriff auf `#/turniere/{id}/druck` sieht „Turnier nicht gefunden.“
- [ ] **Step 2: Run** den Rauchtest. Erwartet: FAIL.
- [ ] **Step 3: Implement.**
  - Logo als SVG-Datei aus dem `data:`-URI im Prototyp übernehmen (`base64` dekodieren, Inhalt unverändert).
  - Prüfen, dass `Packager` `public/img/` mitnimmt. Er nimmt `public` vollständig, das ist voraussichtlich schon erfüllt. Ein Test im `PackagerTest` sichert `webseiten/img/bvbb-logo.svg` ab.
- [ ] **Step 4: Run** den Rauchtest in drei Browsern und `php tests/run.php Packager`. Erwartet: grün. In `tests/ui-checklist.md` zusätzlich: einmal in Firefox am PC und in Safari auf dem iPad als PDF speichern und prüfen, dass Seitenumbrüche keine Tabellenzeile trennen und der Vermerk auf jeder Seite steht.
- [ ] **Step 5: Commit** `git commit -m "feat: printable tournament settlement"`

### Task 6: Vorschau-Daten, Auslieferung 1.4.0

**Files:**
- Modify: `tools/dev-env/seed-preview.php`, `src/Version.php`, `tests/HealthTest.php`, `README.md`, `docs/STATUS.md`

- [ ] **Step 1: Seed erweitern** (nur erfundene Daten):
  - Ein zweites Turnier „A-RLT U11/U13“, Friedrichsdorf, 27.02. bis 01.03.2026, aufgebaut wie der Abnahmefall aus Task 3.
  - Betreuerin Tina (verknüpft mit `trainer`) und ein Betreuer ohne Konto, der die 5,20 € verauslagt hat.
  - Die Vereine, die der Abnahmefall braucht (SVBB, SG EBT, SC Siemensstadt mit BER, BC Potsdam mit BRA), gibt es im Seed schon. Nur fehlende ergänzen.
- [ ] **Step 2:** `Version::NUMBER` auf `1.4.0`, `HealthTest` anpassen.
- [ ] **Step 3: Run** `php tests/run.php` und den Rauchtest. Erwartet: alles grün.
- [ ] **Step 4: Dokumentation:**
  - `README.md`: Abschnitt „Turniere abrechnen“ (Einnahmen, Vorschuss, Aufteilung, Druckansicht als PDF).
  - `docs/STATUS.md`: Abschnitt „Turnierabrechnung Stufe 2b“ mit Task-Tabelle und den Festlegungen dieses Plans. Unter „Nächster Schritt“ die Migration 006 (zuerst per phpMyAdmin einspielen).
- [ ] **Step 5: Paket bauen** nach dem Zusammenführen auf `main`: `php tools/package.php`. `HOCHLADEN.txt` nennt 006 vor den Dateien.
- [ ] **Step 6: Verifikation auf dem Test-Webspace (Projektinhaber):**
  - Migration 006 einspielen, Dateien hochladen. `/api/health` muss `1.4.0` liefern.
  - Das Friedrichsdorf-Turnier einmal von Hand nachbauen und die Abnahmewerte vergleichen.
  - Die Druckansicht als PDF speichern und mit einem bisherigen Excel-Ausdruck vergleichen.
- [ ] **Step 7: Commit** `git commit -m "chore: release 1.4.0 with tournament settlement"`
