# Beispielturniere Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Drei erfundene Beispielturniere, die eine SQL-Datei lokal und auf dem Test-Webspace wiederholbar anlegt.

**Architecture:** Eine reine Datendatei `testdata/beispielturniere.sql` (eine Transaktion, Variablen `@…`), die per phpMyAdmin eingespielt oder lokal über einen kleinen Helfer `runSqlFile()` ausgeführt wird. Der Helfer zerlegt mit `App\Migrator::splitStatements`. `seed-preview.php` ruft ihn auf. Nichts davon kommt ins Paket.

**Tech Stack:** MariaDB 10.11 SQL, PHP 8.4, Test-Runner `tests/run.php`.

**Spec:** `docs/superpowers/specs/2026-12-03-beispielturniere-design.md`

## Global Constraints

- Alle Namen erfunden. Athleten nur aus `testdata/Testkaderliste_fiktiv.xlsx`, Betreuer neu erfunden. Kein Name, kein Betrag eins zu eins aus den echten Vorlagen. Keine Betreuernamen, die schon in Tests oder im Seed stehen.
- Die Datei löscht nur Turniere mit genau den drei Titeln unten. Spieler, Vereine, Betreuer, `fee_settings`, Listen: nie löschen oder ändern (Ausnahme: `coaches.user_id` von Tina, siehe Task 1).
- Kein Eintrag in `audit_log`. Kein Eintrag in `schema_migrations`.
- Nur Anweisungen, die `Migrator::splitStatements` versteht: keine `/*! … */`, kein `DELIMITER`, keine Prozeduren, keine Semikolons in Zeichenketten.
- Beträge in Cent, Sätze in Prozent wie im Schema (`004_tournaments.sql`).

## Review Focus

1. **Zweites Einspielen:** gleiche Anzahl Spieler, Betreuer, Benutzer, Rollen; die drei Turniere genau einmal.
2. **Spieler gibt es schon** (Webspace nach Import): wird genommen und nicht verändert, auch wenn Verein oder Jahrgang abweichen.
3. **Testperson „trainer“ ist schon mit einem anderen Betreuer verknüpft:** dieser Betreuer wird genommen, keine neue Tina, keine Verletzung von `uq_coaches_user`.
4. **Fremdes Turnier** (anderer Titel, auch „Beispiel: Ranglistenturnier U13“ aus dem Seed) bleibt mit Athleten und Ausgaben erhalten.
5. **Fehler mitten in der Datei** lässt nichts halb angelegt (Transaktion).

---

## Daten

Titel (genau so, auch zum Löschen):
- T1 `Beispiel: Ranglistenturnier U11/U13 (geplant)`
- T2 `Beispiel: Internationales Jugendturnier U13/U15`
- T3 `Beispiel: Ranglistenturnier U15/U17 (Stolpersteine)`

| | T1 | T2 | T3 |
|---|---|---|---|
| Ort | Magdeburg | Rotterdam, Niederlande | Kassel |
| Termin | 2027-02-19 bis 2027-02-21 | 2026-10-02 bis 2026-10-05 | 2026-09-11 bis 2026-09-13 |
| Eigenanteil | 15000 | 25000 | 15000 |
| Sätze sibling/cancel/guest | 75 / 50 / aus `fee_settings` | 75 / 50 / aus `fee_settings` | 75 / 50 / `NULL` |
| Konto | Wettkämpfe BER/BRA | Wettkämpfe BER/BRA | Wettkämpfe BER/BRA |
| Betreuer (Vorschuss) | Tina (0), Netz, Nele (0) | Tina (0), Feder, Finn (0), Netz, Nele (0) | Tina (10000) |

Abweichung vom Entwurf: Geschwister- und Absagesatz stehen fest auf 75 und 50 statt aus `fee_settings`, damit die gespeicherten Beträge zu den Sätzen passen, falls der Webspace andere zentrale Werte hat.

Neue Betreuer (ohne Konto): `Netz, Nele` und `Feder, Finn`. „Tina“ = der Betreuer der Testperson `test:trainer` (Task 1, Step 3).

Geändert nach dem Abschlussreview (04.12.2026): T3 hat nur Tina als Betreuerin (Vorschuss 10000, die vier privaten Ausgaben zahlt Tina), damit die Trainer-Testperson T3 sieht; Feder, Finn bleibt Betreuer nur in T2. Die Zahlen der Abrechnung bleiben gleich, die Erstattung 9288 gehört Tina.

Athleten (Name, Vorname, Verein laut Testkaderliste, m/w, Jahrgang, Kaderstatus → Fall, Betrag):

- **T1:** Eckhardt, Hanna, SG RW Neuenhagen, w, 2016, LK; Kellermann, Bruno, BC Potsdam, m, 2016, LK; Mädler, Henri, SV Berliner Brauereien, m, 2017, LK; Jessen, Mathilde, Berliner SC, w, 2016, SK. Alle `normal`, 15000.
- **T2:** Dietzel, Paula, BC Tempelhof, w, 2013, SK; Gerlach, Gustav, BC Potsdam, m, 2013, SK; Kellermann, Bruno (wie T1); Nowotny, Malte, SG EBT Berlin, m, 2014, NK2; Ulbricht, Yara, SV Berliner Brauereien, w, 2014, LK; Ilgner, Mathilde, BC Eintracht Südring, w, 2013, SK — alle `normal`, 25000. Ilgner, Jette, SVBB, w, 2015, LK — `sibling`, 18750.
- **T3:** Vollmer, Dario, SC Siemensstadt, m, 2011, LK — `normal` 15000; Hollmann, Elias, SC Brandenburg, m, 2010, LK — `normal` 15000; Thalmann, Hanna, SV Berliner Brauereien, w, 2010, LK — `cancel` 7500; Grünwald, Rasmus, (kein Verein), m, 2010, LK — `normal` 15000. „Lindemann, Yara“ bleibt draußen (Testaufgabe).

Alle mit `fee_overridden = 0`, `fee_reason = NULL`.

Ausgaben (Datum, Kostenpunkt, Beschreibung, Cent, Zahler; leer = Kreditkarte), `created_by` = Testperson trainer:

T2:
```
2026-10-02 Unterkunft             Hotel mit Frühstück, 3 Nächte        228000
2026-10-02 Reisekosten            Bahn Hin- und Rückfahrt, Gruppe       89500
2026-10-02 Reisekosten            Bahn Hin- und Rückfahrt, Betreuerin   41000
2026-10-05 Reisekosten            Anschlussfahrt Rückweg                 3650
2026-10-02 Verpflegung            Einkauf Anreisetag                     8540
2026-10-03 Verpflegung            Abendessen                            16250
2026-10-04 Verpflegung            Abendessen                            15800
2026-10-03 Reisekosten            Bus zur Halle, 10 Fahrten              2200
2026-10-02 Startgeld              Startgeld und Bälle laut Ausschreibung 47400
2026-10-04 Unterkunftsverpflegung Lunchpakete Halle                      6300
2026-10-05 sonstige Kosten        Gepäckaufbewahrung                     1200
2026-10-03 Verpflegung            Obst und Wasser                        1890
2026-10-03 Bälle                  zwei Rollen Turnierbälle               5100  Feder, Finn
2026-10-04 Verpflegung            Einkauf                                 640  Feder, Finn
2026-10-05 Verpflegung            Einkauf                                 580  Feder, Finn
2026-10-05 Verpflegung            Wasser                                  300  Feder, Finn
2026-10-04 Reisekosten            Bus zur Halle, 10 Fahrten              2200  Netz, Nele
2026-10-04 Verpflegung            Abendessen Nachzügler                 14375  Netz, Nele
2026-10-05 Verpflegung            Brot                                    300  Netz, Nele
```

T3:
```
2026-09-11 Unterkunft      Hotel, 2 Nächte                              58400
2026-09-11 Reisekosten     Bahn Hinfahrt                                21180
2026-09-13 Reisekosten     Bahn Rückfahrt                               23065
2026-09-11 sonstige Kosten Gebühren Bargeldabhebung (Vorschuss 100 €)    1170
2026-09-12 Startgeld       Startgeld                                     9300
2026-09-12 Verpflegung     Einkauf                                       2850
2026-09-12 Verpflegung     Abendessen                                    6500
2026-09-12 Reisekosten     Regionalbahn                                  1380
2026-09-13 Verpflegung     Einkauf                                       1855
2026-09-11 Reisekosten     Taxi abends                                   5894  Tina
2026-09-12 Reisekosten     Taxi morgens                                  4794  Tina
2026-09-12 Bälle           eine Rolle Turnierbälle                       4000  Tina
2026-09-13 Verpflegung     Einkauf                                       4600  Tina
```

Erwartete Abrechnung (`Settlement::compute`, mit den Vereinen aus Task 1, Step 1):

| | T2 | T3 |
|---|---|---|
| heads | ber 5, bra 2, total 7, cancelled 0, guests 0, no_state 0 | ber 1, bra 1, total 2, cancelled 1, guests 0, no_state 1 |
| expenses total / card | 485225 / 461730 | 144988 / 125700 |
| income fees / total | 168750 / 168750 | 52500 / 52500 |
| subsidy | 316475 | 92488 |
| split expenses ber/bra | 346589 / 138636 | 72494 / 72494 |
| split income ber/bra | 120536 / 48214 | 26250 / 26250 |
| split subsidy ber/bra | 226053 / 90422 | 46244 / 46244 |
| Erstattungen (balance) | Feder 6620, Netz 16875, Tina 0 | Tina 19288 − 10000 = 9288 |

T1: vier Athleten, keine Ausgaben, `subsidy_cents` −60000.

---

### Task 1: SQL-Datei, Helfer und Test

**Files:**
- Create: `testdata/beispielturniere.sql`
- Create: `tools/dev-env/sql-file.php`
- Test: `tests/BeispielturniereTest.php`

**Interfaces:**
- Produces: `function runSqlFile(PDO $pdo, string $path): int` in `tools/dev-env/sql-file.php` (führt jede Anweisung aus `Migrator::splitStatements` aus, gibt deren Anzahl zurück; wirft bei Fehler und ruft vorher `rollBack()`, wenn eine Transaktion offen ist).
- Consumes: `App\Migrator::splitStatements(string): list<string>`, `App\Repo\TournamentRepo::settlementInputs(int): array`, `App\Domain\Settlement::compute(...)`, `testPdo()`.

- [ ] **Step 1: Test schreiben.** `tests/BeispielturniereTest.php` gibt Name => Funktion zurück. Gemeinsame Vorbereitung `bt_setup(): PDO`: `testPdo()`, `Migrator::migrate()`, Vereine anlegen (Name, state): SV Berliner Brauereien BER (Alias `SVBB`), Berliner SC BER, SG EBT Berlin BER, BC Tempelhof BER, SC Siemensstadt BER, BC Eintracht Südring BER, BC Potsdam BRA, SC Brandenburg BRA, SG RW Neuenhagen BRA. `bt_run(PDO)`: `runSqlFile($pdo, __DIR__ . '/../testdata/beispielturniere.sql')`. `bt_settle(PDO, string $title): array` holt die ID über den Titel und rechnet `Settlement::compute(...)`. Tests:
  - `legt drei Turniere an` — genau je eine Zeile mit den drei Titeln, Status `planning`, T3 `guest_pct` NULL, T1/T2 `guest_pct` = Wert aus `fee_settings`.
  - `T1: vier Athleten, keine Ausgaben` — 4 Teilnehmer, 0 Ausgaben, `subsidy_cents` −60000.
  - `T2: Abrechnung` — `heads`, `expenses`, `income`, `subsidy_cents`, `split` und die drei `balance_cents` exakt wie in der Tabelle „Erwartete Abrechnung“.
  - `T3: Abrechnung mit Vorschuss, Absage, ohne Verein` — ebenso.
  - `zweimal einspielen ändert die Zahl der Spieler, Betreuer, Benutzer und Rollen nicht` (Review Focus 1) — Zählung vor und nach dem zweiten Lauf; je Titel genau ein Turnier.
  - `vorhandener Spieler wird genommen und nicht geändert` (Review Focus 2) — vorher `Dietzel, Paula` mit `club_name` „BC Tempelhof“, `birth_year` 2012, `nuliga_id` `08-000123` anlegen; danach dieselbe ID in T2, alle drei Werte unverändert, nur eine Spielerin dieses Namens.
  - `Testperson mit anderem Betreuer verknüpft` (Review Focus 3) — vorher Benutzer `test:trainer` und Betreuer `Probe, Pia` mit dessen `user_id`; danach ist `Probe, Pia` Betreuer in T1 und T2, es gibt keinen Betreuer `Training, Tina`.
  - `fremdes Turnier bleibt` (Review Focus 4) — vorher Turnier „Eigenes Turnier“ mit einem Athleten und einer Ausgabe; danach unverändert vorhanden.
  - `Fehler lässt nichts zurück` (Review Focus 5) — Kopie der Datei in eine temporäre Datei, vor dem `COMMIT` eine Anweisung `SELECT * FROM gibt_es_nicht` einfügen; `runSqlFile` wirft; danach keine Turniere mit den drei Titeln, keine Betreuer `Netz`/`Feder`.
  - `Datei enthält kein INSERT in audit_log und schema_migrations` — Textprüfung.

- [ ] **Step 2: Test laufen lassen, er scheitert.**
  Run: `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tests/run.php Beispielturniere`
  Expected: FAIL (Datei und Helfer fehlen), nicht SKIPPED.

- [ ] **Step 3: `runSqlFile` in `tools/dev-env/sql-file.php` umsetzen.** `require` von `src/autoload.php` nur, wenn `App\Migrator` noch nicht geladen ist.

- [ ] **Step 4: `testdata/beispielturniere.sql` schreiben.** Kopfkommentar: Zweck, „nur Test-Webspace oder lokale Vorschau, nie Echtbetrieb“, „vorher Testkaderliste importieren und Migrationen bis 006“, „kein Eintrag im Änderungsprotokoll“, „wiederholbar, löscht nur diese drei Turniere“. Ablauf, alles zwischen `START TRANSACTION` und `COMMIT`:
  1. Die drei Turniere über ihre Titel löschen.
  2. Benutzer `test:trainer` („Tina Training“, `trainer@example.org`, Rolle `coach`) und `test:trainer-kaderpflege` („Theo Doppelrolle“, `doppelrolle@example.org`, Rollen `coach`, `roster_editor`) anlegen, wenn sie fehlen; Rollen nur beim Anlegen.
  3. Betreuer der Testperson trainer bestimmen: der mit ihrer `user_id`; sonst `Training, Tina` ohne `user_id` (älteste ID) und mit ihr verknüpfen; sonst `Training, Tina` mit ihrer `user_id` anlegen. `Netz, Nele` und `Feder, Finn` anlegen, wenn kein Betreuer mit genau diesem Namen existiert (sonst älteste ID nehmen).
  4. Jeden Athleten aus „Daten“ suchen (Name und Vorname, älteste ID). Fehlt er, anlegen mit `last_name`, `first_name`, `club_name`, `gender`, `birth_year`, `roster_status`, `active` 1 und `club_id` = aktiver Verein mit genau diesem Namen, sonst aktiver Verein mit diesem Alias, sonst NULL.
  5. Turniere, Betreuer (mit Vorschuss), Athleten und Ausgaben wie in „Daten“; `created_by` = Testperson trainer.

- [ ] **Step 5: Test laufen lassen, er besteht.** Gleicher Befehl. Expected: alle Tests PASS, 0 SKIPPED.

- [ ] **Step 6: Gesamtlauf.** `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tests/run.php`. Expected: alle grün, 0 übersprungen.

- [ ] **Step 7: Commit.**
```bash
git add testdata/beispielturniere.sql tools/dev-env/sql-file.php tests/BeispielturniereTest.php
git commit -m "feat: example tournaments as repeatable sql file"
```

### Task 2: Vorschau, Anleitung, Status

**Files:**
- Modify: `tools/dev-env/seed-preview.php` (Kopfkommentar und Ende)
- Modify: `README.md` (neuer Abschnitt „Beispielturniere (nur Test-Webspace)“)
- Modify: `docs/STATUS.md`, `docs/README.md`

**Interfaces:**
- Consumes: `runSqlFile(PDO, string): int` aus Task 1.

- [ ] **Step 1: `seed-preview.php`:** ohne `--ohne-spieler` nach dem Abnahmefall `runSqlFile($pdo, __DIR__ . '/../../testdata/beispielturniere.sql')`. Ausgabe am Ende: „5 Turniere“ statt „2 Turniere“, dazu je eine Zeile mit dem Zuschuss von T2 und T3 wie beim Abnahmefall. Mit `--ohne-spieler` unverändert.

- [ ] **Step 2: Vorschau prüfen.** `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/dev-env/seed-preview.php`. Expected: Zuschuss T2 „3.164,75 €“ (Berlin 2.260,53 €, Brandenburg 904,22 €), T3 „924,88 €“ (Berlin 462,44 €, Brandenburg 462,44 €). Dann `up web`, als Trainerin anmelden: T1, T2, T3 und Friedrichsdorf sichtbar (T3 nur, weil Tina dort die Betreuerin ist; T1 liegt 2027, Jahresfilter auf „alle“), T3 zeigt die Warnung „ohne Bundesland“.

- [ ] **Step 3: `README.md`:** Abschnitt mit: nur Test-Webspace, Voraussetzungen (Migrationen bis 006, Testkaderliste importiert, `test_auth` an), Einspielen per phpMyAdmin „Importieren“, jederzeit wiederholbar (setzt die drei Turniere zurück, nichts sonst), Kontrolle (drei Turniere in der Übersicht, Zuschuss T2 3.164,75 € immer, die Aufteilung Berlin/Brandenburg nur bei gepflegtem Bundesland der Vereine). Dazu die drei Testaufgaben aus dem Entwurf in je einem Satz.

- [ ] **Step 4: Rauchtest.** Wie in `README.md`/STATUS beschrieben (Image `bvbb-ui-smoke`, `MSYS_NO_PATHCONV=1`). Expected: grün in drei Browsern, unverändert (er nutzt `--ohne-spieler`).

- [ ] **Step 5: `docs/README.md`** Zeilen für Entwurf und Plan („entstanden im Repository, nicht im Planungsprojekt“). **`docs/STATUS.md`** Abschnitt „Beispielturniere“ mit Stand, Tests, Abweichung (Sätze fest 75/50).

- [ ] **Step 6: Commit.**
```bash
git add tools/dev-env/seed-preview.php README.md docs/STATUS.md docs/README.md
git commit -m "feat: example tournaments in preview seed and readme"
```
