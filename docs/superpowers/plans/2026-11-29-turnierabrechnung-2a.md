# Turnierabrechnung Stufe 2a: Planung – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turniere lassen sich in der App anlegen und planen: Betreuerliste, Sätze und Listen in der Verwaltung, nuLiga-ID in der Kaderliste, Turnier mit Athleten, Betreuern, Eigenanteil je Athlet und ersten Ausgaben, Turnierübersicht mit Filter.

**Architecture:** Neue Tabellen in zwei Migrationen (Schema, dann Rechte und Vorgaben). Reine Klassen ohne Datenbank für Eigenanteil, Eingabeprüfung und Sichtbarkeit (`App\Domain\Fee`, `TournamentInput`, `TournamentAccess`), darüber Repos und Controller im Stil von Etappe 1 (`Router`, `Permissions`, `AuditRepo`, 403 bei fremden Feldern). Die Oberfläche bekommt die Ansichten `#/turniere` und `#/turniere/{id}`, einen Reiter „Betreuer“ in der Kaderliste und einen Abschnitt „Eigenanteile und Listen“ in der Verwaltung. Gerechnet wird nur auf dem Server, die Oberfläche zeigt Beträge aus den Antworten.

**Tech Stack:** Bestehend: PHP 8.4 ohne Framework, eigener Test-Runner (`php tests/run.php`), MariaDB 10.11, statisches JavaScript ohne Build (`public/js/*.js`, Aufbau über `dom.js`), Rauchtest mit Playwright in Docker (`tools/ui-smoke/smoke.py`).

**Spec:** `docs/superpowers/specs/2026-11-29-turnierabrechnung-design.md` (im Claude-Projekt `claude/design-turnierabrechnung-etappe-2.md`, freigegeben am 29.11.2026). Dieser Plan setzt die Abschnitte 7 (Stufe 2a), 8.1 bis 8.5, 8.12 bis 8.14 und 10 um. Aufteilung, Erstattung, Vorschuss, Druckansicht (2b) sowie Ablauf, Einfrieren und Export (2c) kommen in eigenen Plänen.

## Festlegungen dieses Plans

Ergänzen das Design, wo es dem Plan die Wahl lässt (zur Prüfung durch Torsten mit der Freigabe des Plans):

- **Rechte:** Statt `tournaments` mit „nur eigene“ als Sonderfall gibt es zwei Bereiche. `tournaments` heißt „eigene Turniere“ (Betreuer des Turniers). `tournaments.all` heißt „alle Turniere“. Seed: `coach` hat `tournaments` write. `reviewer` hat `tournaments.all` read. `admin` hat `tournaments` write und `tournaments.all` write. `coaches`: admin und roster_editor write, alle übrigen Rollen read. `settings.fees`: nur admin write. `tournaments.review` und `tournaments.export` kommen erst mit 2c.
- **Nicht sichtbar heißt 404**, nicht 403. So verrät die App nicht, dass es ein Turnier gibt.
- **Beträge** gehen in der Schnittstelle immer als ganze Cent (`…_cents`), Sätze als ganze Prozent (`…_pct`, 0 bis 1000). Die Oberfläche wandelt um (`money.js`).
- **Teilnahme** wird nicht eigens gespeichert. Sie folgt aus dem Fall: `cancel` heißt abgesagt, alles andere teilgenommen (Design 8.4, „hängen zusammen“).
- **Fall beim Hinzufügen:** `guest`, wenn der Spieler keinem Verein der Vereinsliste zugeordnet ist (`club_id` leer), sonst `normal`. Ein zugeordneter Verein ohne Bundesland ergibt die Warnung `club_without_state` (Sperre erst in 2c).
- **Überschreiben:** Ein Athlet hat `fee_override_cents`. Ist der Wert `null`, gilt der berechnete Betrag. Ist der Fall `special` oder ist bei `guest` kein Satz gesetzt, gibt es keinen berechneten Betrag. Dann ist ein Überschreiben Pflicht. Jedes Überschreiben braucht einen Grund.
- **Trainer ohne Eintrag in der Betreuerliste** kann kein Turnier anlegen (403 `no_coach_link`). Der Administrator kann es, ohne selbst Betreuer zu werden.
- **Ein Trainer kann sich nicht selbst aus einem Turnier entfernen** (409 `self_removal`), sonst verlöre er den Zugriff. Der Administrator kann alle Betreuer entfernen.
- Turniere in Planung werden beim Löschen wirklich gelöscht, mit allen Athleten, Betreuerzuordnungen und Ausgaben (`ON DELETE CASCADE`). Der Protokolleintrag bleibt.
- Filter der Turnierübersicht laufen im Browser über die vom Server gelieferte, schon nach Rechten gefilterte Liste (wie in der Kaderliste).
- Version nach dieser Stufe: **1.3.0**.

## Global Constraints

- Alle Regeln aus `CLAUDE.md` und die Entscheidungen in `docs/STATUS.md` gelten weiter: keine echten Personendaten, Rechteprüfung auf dem Server bei jeder Anfrage, Protokoll nur mit Feldnamen (nie Werte, nie Namen), vorbereitete Abfragen, kein Framework, keine fremden Server, Spieler und Vereine werden nie gelöscht.
- Jede Migration trägt sich am Ende selbst in `schema_migrations` ein. Schema und Daten in getrennten Dateien (Daten laufen in einer Transaktion), alle Tabellen `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.
- Wer ein unbekanntes oder nicht schreibbares Feld sendet, bekommt 403 `{error:"forbidden", fields:[…]}` für die ganze Anfrage, und nichts wird gespeichert. Ungültige Werte ergeben 422 `{error:"invalid", fields:[…]}`.
- Texte werden wie in `PlayerInput` geprüft: Leerraum am Rand entfernen (`PlayerInput::EDGE_SPACE`), Steuerzeichen ablehnen, nur in `info` sind Zeilenumbrüche erlaubt, leere optionale Texte werden `null`.
- Beträge sind ganze Cent. Prozentrechnung kaufmännisch auf den Cent: `intdiv($base * $pct + 50, 100)`.
- Sätze aus der Verwaltung werden beim Anlegen ins Turnier kopiert. Spätere Änderungen in der Verwaltung ändern bestehende Turniere nie.
- AK-Jahr eines Turniers = Jahr des Anfangsdatums (`AgeClass` mit diesem Jahr).
- Anzeige: Datum `TT.MM.JJJJ`, Beträge `1.234,56 €`, typografische Anführungszeichen. Bezeichner im Code englisch, Texte für Anwender deutsch.
- Trainer sehen im Turnier von Athleten nur: Name, Vorname, Verein, Kürzel, Bundesland, m/w, Jahrgang, AK, Kaderstatus. Nie Felder aus `player.private`.
- Firefox am PC und Safari auf dem iPad müssen funktionieren. Testläufe auf einem Rechner nie parallel starten.

## Review Focus

1. **Fremdes Turnier über die ID:** Trainer B ruft `GET`, `PUT`, `DELETE` und die Unterpfade (Athleten, Betreuer, Ausgaben) eines Turniers auf, bei dem nur Trainer A Betreuer ist. Erwartet: jedes Mal 404, nichts geändert. Test in Task 6 und Task 7.
2. **Mass Assignment:** `status`, `created_by`, `reviewed_by`, `fee_cents` oder `fee_overridden` im Body ergeben 403 mit genau diesen Feldern, auch neben gültigen Feldern. Test in Task 6.
3. **Betragseingabe auf Deutsch:** `1.234,56` ergibt 123456 Cent, `12,5` ergibt 1250, `12.50` ergibt 1250, `1.234` ergibt 123400, ` 150 € ` ergibt 15000. `12,345`, `abc` und eine leere Pflichteingabe ergeben `null`, die Oberfläche zeigt einen Fehler und sendet nichts. Test in Task 9.
4. **Sätze und Grundbetrag:** Eine Änderung der Sätze in der Verwaltung ändert ein bestehendes Turnier nicht. Eine Änderung des Grundbetrags im Turnier rechnet nur die nicht überschriebenen Beträge neu, ein überschriebener Betrag bleibt stehen. Test in Task 4 und Task 6.
5. **Turnier über den Jahreswechsel:** 30.12.2026 bis 02.01.2027 ergibt AK-Jahr 2026 und erscheint im Jahresfilter unter 2026. Ein Ende vor dem Anfang ergibt 422 `end_date`. Test in Task 3, Task 6 und Task 9.

---

### Task 0: Planungsdokumente ins Repository

**Files:**
- Create: `docs/superpowers/specs/2026-11-29-turnierabrechnung-design.md` (Inhalt von `claude/design-turnierabrechnung-etappe-2.md` aus dem Projekt, unverändert)
- Create: `docs/superpowers/plans/2026-11-29-turnierabrechnung-2a.md` (dieser Plan, unverändert)
- Modify: `docs/README.md` (zwei Zeilen in der Zuordnung), `docs/ideenliste.md` (Fassung aus dem Projekt, `claude/ideenliste.md`)

- [ ] **Step 1:** Zweig `docs-turnierabrechnung-2a`, Dateien wie oben ablegen. **`docs/ideenliste.md` wird vollständig durch die Projektfassung ersetzt** (vom Projektinhaber am 29.11.2026 so festgelegt). Die Fassung im Repository ist vom 25.11.2026 und ein älterer Teilstand der Projektfassung: Alles, was sie enthält, steht auch in der Projektfassung, dazu kommen die Kader- und Schnittstellen-Ideen vom 26.11.2026 und die Ergänzungen vom 29.11.2026. Das ist keine Abweichung im Sinne von `CLAUDE.md`, hier also nicht anhalten. Die drei Dateien liefert der Projektinhaber, weil Claude Code das Claude-Projekt nicht lesen kann.
- [ ] **Step 1b:** In `docs/README.md` die Zeilen ergänzen: `superpowers/specs/2026-11-29-turnierabrechnung-design.md` zu `claude/design-turnierabrechnung-etappe-2.md` und `superpowers/plans/2026-11-29-turnierabrechnung-2a.md` zu `claude/umsetzungsplan-turnierabrechnung-2a.md`.
- [ ] **Step 2:** Abschluss wie ein Task (Pull-Request, Freigabe abwarten). Commit: `git commit -m "docs: tournament accounting design and plan 2a"`

### Task 1: Migrationen 004 und 005

**Files:**
- Create: `migrations/004_tournaments.sql`, `migrations/005_seed_tournaments.sql`
- Modify: `tests/DbTest.php` (Rechte-Matrix und Tabellenliste)

**Interfaces:**
- Produces, `004_tournaments.sql` (nur Schema):
  - `players`: neue Spalte `nuliga_id VARCHAR(9) CHARACTER SET ascii COLLATE ascii_bin NULL` nach `list_no`, `UNIQUE KEY uq_players_nuliga_id`.
  - `coaches`: `id`, `last_name VARCHAR(100) NOT NULL`, `first_name VARCHAR(100) NOT NULL`, `active TINYINT(1) NOT NULL DEFAULT 1`, `user_id INT UNSIGNED NULL` (eindeutig, FK `users`), `player_id INT UNSIGNED NULL` (eindeutig, FK `players`), `created_at`, `updated_at`.
  - `fee_settings`: `id TINYINT UNSIGNED PRIMARY KEY` mit `CHECK (id = 1)`, `sibling_pct SMALLINT UNSIGNED NOT NULL`, `cancel_pct SMALLINT UNSIGNED NOT NULL`, `guest_pct SMALLINT UNSIGNED NULL`, je `CHECK (… <= 1000)`.
  - `setting_lists`: `id`, `kind ENUM('cost_item','account') NOT NULL`, `label VARCHAR(100) NOT NULL`, `position SMALLINT UNSIGNED NOT NULL`, `active TINYINT(1) NOT NULL DEFAULT 1`, `UNIQUE KEY (kind, label)`.
  - `tournaments`: `id`, `kind ENUM('tournament','course','screening') NOT NULL DEFAULT 'tournament'`, `title VARCHAR(190) NOT NULL`, `place VARCHAR(190) NOT NULL`, `start_date DATE NOT NULL`, `end_date DATE NOT NULL`, `status ENUM('planning','accounting','review','checked') NOT NULL DEFAULT 'planning'`, `base_fee_cents INT UNSIGNED NOT NULL`, `sibling_pct`, `cancel_pct` (`SMALLINT UNSIGNED NOT NULL`), `guest_pct SMALLINT UNSIGNED NULL`, `account VARCHAR(100) NULL`, `info TEXT NULL`, `created_by`, `reviewed_by` (`INT UNSIGNED NULL`, FK `users`), `reviewed_at DATETIME NULL`, `return_comment TEXT NULL`, `created_at`, `updated_at`, `CHECK (end_date >= start_date)`, `KEY (start_date)`.
  - `tournament_coaches`: `tournament_id` (FK, `ON DELETE CASCADE`), `coach_id` (FK `coaches`), `advance_cents INT UNSIGNED NOT NULL DEFAULT 0`, `confirmed_at DATETIME NULL`, `frozen_name VARCHAR(205) NULL`, Primärschlüssel aus beiden IDs.
  - `tournament_participants`: `id`, `tournament_id` (FK, `ON DELETE CASCADE`), `player_id` (FK `players`), `fee_case ENUM('normal','sibling','cancel','guest','special') NOT NULL`, `fee_cents INT UNSIGNED NOT NULL`, `fee_overridden TINYINT(1) NOT NULL DEFAULT 0`, `fee_reason VARCHAR(190) NULL`, eingefrorene Felder alle `NULL` (`frozen_last_name`, `frozen_first_name`, `frozen_club_name`, `frozen_club_short`, `frozen_state CHAR(3)`, `frozen_member_no`, `frozen_nuliga_id`, `frozen_gender`, `frozen_birth_year`, `frozen_ak`, `frozen_roster_status`, Typen wie die Quellspalten), `UNIQUE KEY (tournament_id, player_id)`.
  - `tournament_expenses`: `id`, `tournament_id` (FK, `ON DELETE CASCADE`), `spent_on DATE NULL`, `cost_item VARCHAR(100) NOT NULL`, `description VARCHAR(190) NOT NULL DEFAULT ''`, `amount_cents INT NOT NULL`, `payer_coach_id INT UNSIGNED NULL` (FK `coaches`; `NULL` heißt Kreditkarte), `foreign_note VARCHAR(100) NULL`, `created_by INT UNSIGNED NULL` (FK `users`), `created_at`.
- Produces, `005_seed_tournaments.sql` (nur Daten):
  - Rechte wie in „Festlegungen dieses Plans“.
  - `fee_settings` (1, 75, 50, NULL).
  - `setting_lists` `cost_item` in dieser Reihenfolge: Reisekosten, Unterkunft, Unterkunftsverpflegung, Verpflegung, Bälle, Startgeld, sonstige Kosten (der Prototyp-Eintrag „Vorschuss“ entfällt, Design 8.2).
  - `setting_lists` `account` in dieser Reihenfolge: Wettkämpfe BER/BRA, Wettkämpfe BER, Sonstige Kosten LS BER, Sonstige Kosten LLZ BER, Maßnahmen BVBB BER, Maßn. BVBB BER/BRA, Lehrgänge DBV BRA/BER, Lehrgänge DBV BRA, Lehrgänge DBV BER, Lehrgänge BVBB, Honorare LLZ BER, Hon. Stg. Maßn. BRA, Hon. Stg. Maßn. BER/BRA, Hon. Stg. Maßn. BER.

- [ ] **Step 1: Write the failing tests** in `tests/DbTest.php`:
  - Nach `migrate()` gibt es die sechs neuen Tabellen, alle mit InnoDB und `utf8mb4_unicode_ci` (die vorhandene Prüfung über alle Tabellen deckt das ab, wenn die neuen Tabellen in ihrer Liste stehen).
  - Die Rechte-Matrix enthält genau die neuen Zeilen aus den Festlegungen.
  - `fee_settings` hat genau eine Zeile (75, 50, `NULL`). Ein zweites `INSERT` mit `id = 2` scheitert.
  - `setting_lists` hat 7 Kostenpunkte und 14 Konten, in der Reihenfolge oben (`position` 1 bis n).
  - Ein Turnier mit `end_date < start_date` lässt sich nicht einfügen.
  - Löschen eines Turniers löscht seine Athleten, Betreuerzuordnungen und Ausgaben.
  - `players.nuliga_id` ist eindeutig, `NULL` darf mehrfach vorkommen.
- [ ] **Step 2: Run** `php tests/run.php Db`. Erwartet: FAIL (Tabellen fehlen).
- [ ] **Step 3: Implement** beide Migrationsdateien.
- [ ] **Step 4: Run** `php tests/run.php` (gesamter Lauf gegen `bvbb_test_pc`). Erwartet: alle grün.
- [ ] **Step 5: Commit** `git commit -m "feat: schema and seed for tournaments, coaches and fee settings"`

### Task 2: nuLiga-ID in der Kaderliste

**Files:**
- Modify: `src/Rbac/Permissions.php`, `src/Domain/PlayerInput.php`, `src/Repo/PlayerRepo.php`, `src/Api/PlayersController.php` (nur falls die Spaltenzuordnung dort liegt), `public/js/roster-view.js` und/oder `public/js/roster.js` (Spaltenreihenfolge, Bearbeiten, Export), `tests/PlayersApiTest.php`, `tests/PlayerValidatorTest.php` oder neuer Testfall in `tests/PlayersApiTest.php`, `tests/PermissionsTest.php`

**Interfaces:**
- Produces: Feld `nuliga_id` in `Permissions::FIELD_GROUPS['player.roster']`, direkt nach `list_no`.
- Produces: `PlayerInput::RULES['nuliga_id'] = ['nuliga', null, false]`. Neuer Typ `nuliga`: Text nach `EDGE_SPACE`, leer ergibt `null`, sonst muss er `^08-\d{6}$` entsprechen.
- Produces: Doppelte `nuliga_id` beim Anlegen oder Ändern ergibt 422 `{error:"invalid", fields:["nuliga_id"], reason:"duplicate"}`.
- Der Excel-Import (`KaderImport`, Spalten A bis V) bleibt unverändert und kennt das Feld nicht.

- [ ] **Step 1: Write the failing tests:**
  - `kaderpflege` setzt `nuliga_id` `08-000123`: 200, `GET` liefert den Wert. `trainer` sieht ihn (Gruppe `player.roster` read), `basis` nicht.
  - `trainer` sendet `nuliga_id`: 403 `fields:["nuliga_id"]`.
  - `08-00123`, `18-000123`, `08-0001234` ergeben 422. ` 08-000123 ` (mit geschütztem Leerzeichen) wird angenommen und gekürzt gespeichert.
  - Dieselbe Nummer bei einem zweiten Spieler ergibt 422 mit `reason` `duplicate`. Leeren (`""`) ist bei mehreren Spielern möglich.
  - `PermissionsTest`: `fieldsFor(['roster_editor'], 'write')` enthält `nuliga_id` nach `list_no`.
- [ ] **Step 2: Run** `php tests/run.php Players` und `php tests/run.php Permissions`. Erwartet: FAIL.
- [ ] **Step 3: Implement** die Server-Seite. Den Verstoß gegen den eindeutigen Schlüssel (SQLSTATE 23000 auf `uq_players_nuliga_id`) in die 422 übersetzen, nicht vorher selbst suchen (gleichzeitige Anfragen).
- [ ] **Step 4: Implement** die Oberfläche: Spalte „nuLiga-ID“ nach „Nummer“ in Tabelle, Bearbeiten und Export. Im Bearbeiten Platzhalter `08-000000`.
- [ ] **Step 5: Run** `php tests/run.php` und den Rauchtest. Ergänze im Rauchtest: Spalte sichtbar für `kaderpflege` und `trainer`, nicht für `basis`. Erwartet: alles grün.
- [ ] **Step 6: Commit** `git commit -m "feat: optional nuLiga id on players"`

### Task 3: Reine Regeln für Eigenanteil, Turnier-Eingaben und Sichtbarkeit

**Files:**
- Create: `src/Domain/Fee.php`, `src/Domain/TournamentInput.php`, `src/Domain/TournamentAccess.php`
- Test: `tests/FeeTest.php`, `tests/TournamentInputTest.php`, `tests/TournamentAccessTest.php`

**Interfaces:**
- Produces: `App\Domain\Fee`
  - `const CASES = ['normal', 'sibling', 'cancel', 'guest', 'special']`
  - `static percentOf(int $baseCents, int $pct): int`: `intdiv($baseCents * $pct + 50, 100)`
  - `static computed(string $case, int $baseCents, int $siblingPct, int $cancelPct, ?int $guestPct): ?int`: `normal` ergibt den Grundbetrag, `sibling`, `cancel` und `guest` den Satz, `special` und `guest` ohne Satz ergeben `null`.
  - `static attended(string $case): bool`: `false` genau bei `cancel`.
  - `static defaultCase(?int $clubId): string`: `guest` bei `null`, sonst `normal`.
  - `static resolve(string $case, ?int $overrideCents, ?string $reason, int $baseCents, int $siblingPct, int $cancelPct, ?int $guestPct): array{ok:bool, fee_cents?:int, fee_overridden?:bool, fields?:list<string>}`. Ohne Überschreiben gilt der berechnete Betrag. Ist keiner berechenbar, fehlt `fee_override_cents` (Feld in `fields`). Beim Überschreiben ist `fee_reason` Pflicht (nicht leer, sonst in `fields`). `fee_override_cents` muss 0 bis 10.000.000 sein.
- Produces: `App\Domain\TournamentInput`
  - `const RULES`: `title` (Text 190, Pflicht), `place` (Text 190, Pflicht), `start_date`, `end_date` (Datum `JJJJ-MM-TT`, Pflicht), `base_fee_cents` (int 0 bis 10.000.000, Pflicht), `sibling_pct`, `cancel_pct` (int 0 bis 1000, Pflicht), `guest_pct` (int 0 bis 1000 oder `null`), `account` (Text 100), `info` (Text 2000, mehrzeilig).
  - `static validate(array $body, ?array $current): array{0: array, 1: list<string>}` mit `[Daten, ungültige Felder]` wie `PlayerInput::validate`. Mit `$current` (gespeichertes Turnier) wird `end_date >= start_date` gegen die zusammengeführten Werte geprüft. Bei Verstoß ist `end_date` ungültig.
  - `static akYear(string $startDate): int`
- Produces: `App\Domain\TournamentAccess`
  - `__construct(Permissions $p, list<string> $roles, ?int $myCoachId)`
  - `canCreate(): bool`: `tournaments` write oder `tournaments.all` write
  - `visible(list<int> $coachIds): bool`: `tournaments.all` read oder (`tournaments` read und `$myCoachId` in `$coachIds`)
  - `canEdit(string $status, list<int> $coachIds): bool`: Status `planning` oder `accounting` und (`tournaments.all` write oder (`tournaments` write und eigener Betreuer))
  - `canDelete(string $status, ?int $createdBy, int $myUserId): bool`: nur `planning` und (`tournaments.all` write oder `$createdBy === $myUserId`)
  - `isAdmin(): bool`: `tournaments.all` write

- [ ] **Step 1: Write the failing tests:**
  - `FeeTest`: `percentOf(15000, 75)` = 11250, `percentOf(15000, 50)` = 7500, `percentOf(12345, 75)` = 9259 (9258,75 aufgerundet), `percentOf(12345, 50)` = 6173 (6172,5 aufgerundet), `percentOf(0, 75)` = 0. `computed('guest', 15000, 75, 50, null)` = `null`, `computed('guest', 15000, 75, 50, 120)` = 18000, `computed('special', …)` = `null`. `attended('cancel')` false, `attended('special')` true. `defaultCase(null)` = `guest`, `defaultCase(4)` = `normal`.
  - `resolve`: `normal` ohne Überschreiben ergibt 15000, `fee_overridden` false. `cancel` mit 4100 und Grund „Stornokosten“ ergibt 4100, `fee_overridden` true. `cancel` mit 4100 ohne Grund ergibt `fields:["fee_reason"]`. `special` ohne Überschreiben ergibt `fields:["fee_override_cents"]`. `guest` ohne Satz und ohne Überschreiben ebenso. Überschreiben mit -1 ergibt `fields:["fee_override_cents"]`.
  - `TournamentInputTest`: gültiges Turnier ist ohne Befund. `end_date` vor `start_date` ergibt `["end_date"]`. Beim Ändern nur `end_date` `2026-01-01` gegen gespeicherten Anfang `2026-02-27` ergibt `["end_date"]` (Review Focus 5). `2026-02-30` ist ungültig. `base_fee_cents` als `"150"` (Text) ist ungültig. `title` mit Tabulator ist ungültig, `info` mit Zeilenumbruch ist gültig. `akYear('2026-12-30')` = 2026 (Review Focus 5).
  - `TournamentAccessTest` mit erfundenen Rechten wie im Seed: `coach` mit Betreuer-ID 7 sieht `[7, 9]`, nicht `[9]`. `reviewer` sieht `[9]`, darf aber nicht bearbeiten. `admin` darf alles bearbeiten, solange der Status `planning` oder `accounting` ist, bei `review` nicht. `coach` darf ein eigenes Turnier in `planning` löschen, wenn er es angelegt hat, ein fremd angelegtes nicht. `basic` sieht nichts und darf nichts anlegen.
- [ ] **Step 2: Run** `php tests/run.php Fee`, `… TournamentInput`, `… TournamentAccess`. Erwartet: FAIL.
- [ ] **Step 3: Implement** die drei Klassen. `TournamentInput` nutzt `PlayerInput::EDGE_SPACE` und dieselben Steuerzeichen-Regeln. Typen nicht aus Text umwandeln (Schnittstelle sendet Zahlen).
- [ ] **Step 4: Run** dieselben Filter. Erwartet: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat: fee, tournament input and access rules"`

### Task 4: Sätze und Listen in der Verwaltung (Schnittstelle)

**Files:**
- Create: `src/Repo/SettingsRepo.php`, `src/Api/SettingsController.php`, `tests/SettingsApiTest.php`
- Modify: `public/index.php` (Controller registrieren)

**Interfaces:**
- Produces: `SettingsRepo::fees(): array{sibling_pct:int, cancel_pct:int, guest_pct:?int}`, `SettingsRepo::list(string $kind, bool $activeOnly): list<array{id:int, label:string, active:bool}>` (nach `position`), `SettingsRepo::saveFees(array $data): list<string>` (geänderte Felder), `SettingsRepo::saveList(string $kind, list<array> $items): list<string>`.
- Produces: `GET /api/settings/fees` (Leserecht `settings.fees`) mit der Antwort `{fees:{sibling_pct, cancel_pct, guest_pct}, cost_items:[{id,label,active}], accounts:[…]}`.
- Produces: `PUT /api/settings/fees` (Schreibrecht `settings.fees`) mit Body `{fees?:{…}, cost_items?:[…], accounts?:[…]}`.
  - Listeneinträge mit `id` ändern `label` oder `active`. Einträge ohne `id` werden am Ende angelegt.
  - Nie löschen, ein Eintrag fehlt in der Liste heißt unverändert (wie bei `PUT /api/clubs`). Die Reihenfolge der Einträge im Body ergibt `position`.
  - `label` 1 bis 100 Zeichen, eindeutig je Art (sonst 422 `fields:["cost_items.2.label"]`, `reason:"duplicate"`).
  - Unbekannte Schlüssel ergeben 403. Antwort wie `GET`.
  - Protokoll `settings_update` mit `object_type` `settings`, Zusammenfassung nur mit Feld- und Listennamen.
- Consumes für Task 6: `SettingsRepo::fees()` beim Anlegen eines Turniers, `SettingsRepo::list('account'|'cost_item', true)` für die Auswahl im Turnier.

- [ ] **Step 1: Write the failing tests** (`tests/SettingsApiTest.php`, Aufbau wie `PlayersApiTest`):
  - `admin` liest 75, 50, `null`, 7 Kostenpunkte und 14 Konten.
  - `admin` setzt `guest_pct` 120 und `sibling_pct` 80: `GET` liefert die Werte. Review Focus 4: ein vorher direkt in der Datenbank angelegtes Turnier mit `sibling_pct` 75 behält 75.
  - Neuer Kostenpunkt „Material“ wird angehängt. Umbenennen über `id` klappt. `active:false` blendet ihn in `list('cost_item', true)` aus, die Zeile bleibt. Doppeltes Label ergibt 422 mit Pfad.
  - `sibling_pct` 1001, `-1` und `"75"` ergeben 422. `guest_pct: null` ist erlaubt.
  - `kaderpflege`, `trainer` und `pruefer`: `GET` und `PUT` ergeben 403. Ein Schlüssel `id` in `fees` ergibt 403.
- [ ] **Step 2: Run** `php tests/run.php SettingsApi`. Erwartet: FAIL.
- [ ] **Step 3: Implement** Repo und Controller, Registrierung in `public/index.php` nach `ClubsController`.
- [ ] **Step 4: Run** `php tests/run.php`. Erwartet: alle grün.
- [ ] **Step 5: Commit** `git commit -m "feat: fee settings and lists api"`

### Task 5: Betreuerliste (Schnittstelle)

**Files:**
- Create: `src/Repo/CoachRepo.php`, `src/Api/CoachesController.php`, `tests/CoachesApiTest.php`
- Modify: `public/index.php`

**Interfaces:**
- Produces: `CoachRepo::all(): list<array{id:int, last_name:string, first_name:string, active:bool, user_id:?int, user_name:?string, player_id:?int, player_name:?string}>`, sortiert nach Name, Vorname, id. `player_name` ist „Name, Vorname“.
- Produces: `CoachRepo::idForUser(int $userId): ?int` (nur aktive Betreuer), `CoachRepo::find(int $id): ?array`, `create(array $data): int`, `update(int $id, array $data): list<string>`.
- Produces: `GET /api/coaches` (Leserecht `coaches`) mit der Antwort `{coaches:[…]}`. Mit Schreibrecht kommt zusätzlich `users:[{id, name}]` dazu (aktive Benutzer, nach Name sortiert), für die Auswahl beim Verknüpfen.
- Produces: `POST /api/coaches` mit `{last_name, first_name, active?, user_id?, player_id?}` ergibt 201 `{id}`. `PUT /api/coaches/{id}` mit einem Teil davon ergibt `{id, changed:[…]}`. Schreibrecht `coaches`.
- Regeln:
  - Namen wie `PlayerInput` (Pflicht, 100 Zeichen).
  - `user_id` und `player_id` müssen vorhanden sein, sonst 422 mit dem Feld.
  - Schon einem anderen Betreuer zugeordnet ergibt 422 mit `reason:"duplicate"`.
  - Kein DELETE.
  - Protokoll `create` und `update` mit `object_type` `coach`, nur Feldnamen.

- [ ] **Step 1: Write the failing tests:**
  - `kaderpflege` legt „Muster, Jana“ an, verknüpft mit dem Benutzer von `trainer` (vorher einmal anmelden, damit es ihn gibt): `GET` zeigt `user_name` „Tina Training“.
  - Derselbe Benutzer bei einem zweiten Betreuer ergibt 422 `duplicate`. Dasselbe gilt für `player_id`.
  - `trainer` liest die Liste ohne `users`, `PUT` ergibt 403. `basis` liest. `ohne-rolle` bekommt eine leere Liste oder 403, gleich wie bei `GET /api/players` ohne Recht.
  - `active:false` bleibt in `GET` enthalten. `idForUser` liefert für einen passiven Betreuer `null`.
  - Ein unbekanntes Feld `iban` ergibt 403 `fields:["iban"]` (Design 8.1: keine Kontodaten).
- [ ] **Step 2: Run** `php tests/run.php CoachesApi`. Erwartet: FAIL.
- [ ] **Step 3: Implement** Repo und Controller. Den Verstoß gegen den eindeutigen Schlüssel in die 422 übersetzen.
- [ ] **Step 4: Run** `php tests/run.php`. Erwartet: alle grün.
- [ ] **Step 5: Commit** `git commit -m "feat: coaches list api"`

### Task 6: Turniere, Betreuer und Athleten (Schnittstelle)

**Files:**
- Create: `src/Repo/TournamentRepo.php`, `src/Api/TournamentsController.php`, `tests/TournamentsApiTest.php`
- Modify: `public/index.php`

**Interfaces:**
- Consumes:
  - `Fee`, `TournamentInput`, `TournamentAccess` (Task 3)
  - `SettingsRepo::fees()`, `SettingsRepo::list()` (Task 4)
  - `CoachRepo::idForUser()`, `CoachRepo::find()` (Task 5)
  - `AgeClass` mit `TournamentInput::akYear()`
  - `ClubRepo`, `AuditRepo`
- Produces (alle Pfade verlangen Anmeldung und bei Änderungen das CSRF-Token):
  - `GET /api/tournaments` liefert `{tournaments:[{id, kind, title, place, start_date, end_date, status, athletes, coaches_total, coaches_confirmed, mine}]}`.
    - Enthalten sind nur sichtbare Turniere, sortiert nach `start_date` absteigend, dann `id` absteigend.
    - `athletes` zählt die Teilnehmenden (Fall nicht `cancel`). `mine` ist wahr, wenn man selbst Betreuer ist.
  - `POST /api/tournaments` mit `{title, place, start_date, end_date, base_fee_cents, account?, info?}` ergibt 201 `{id}`.
    - Die Sätze kommen aus `SettingsRepo::fees()`. Ist der Anlegende als Betreuer verknüpft, wird er als Betreuer eingetragen.
    - `account` muss ein aktives Konto sein, sonst 422.
    - Ein Trainer ohne Verknüpfung bekommt 403 `no_coach_link`.
  - `GET /api/tournaments/{id}` liefert `{tournament:{…}, can:{edit, delete}, warnings:[{code, detail}], options:{accounts:[label], cost_items:[label]}}`.
    - Felder von `tournament`: `id, kind, title, place, start_date, end_date, ak_year, status, base_fee_cents, sibling_pct, cancel_pct, guest_pct, account, info, created_by_name`.
    - `coaches:[{coach_id, last_name, first_name, active, is_me}]`.
    - `participants:[{id, player_id, last_name, first_name, club_name, club_short, state, gender, birth_year, ak, roster_status, fee_case, attended, fee_cents, fee_overridden, fee_reason}]`, sortiert nach Name, Vorname.
    - `expenses` (Task 7, bis dahin `[]`).
  - `PUT /api/tournaments/{id}` mit einem Teil von `title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct, guest_pct, account, info` ergibt `{id, changed:[…]}`.
    - Ändern sich `base_fee_cents` oder ein Satz, werden in derselben Transaktion alle Athleten mit `fee_overridden` 0 neu berechnet.
    - Wird der Betrag eines nicht überschriebenen Athleten dabei unberechenbar (`guest_pct` auf `null`), ergibt das 422 `fields:["guest_pct"]`, `reason:"needs_override"`, und nichts wird gespeichert.
  - `DELETE /api/tournaments/{id}` ergibt `{deleted:true}`. Nur nach `TournamentAccess::canDelete`, sonst 403 (sichtbar, aber nicht erlaubt) oder 404 (nicht sichtbar).
  - `PUT /api/tournaments/{id}/coaches` mit `{coach_ids:[int]}` ersetzt die Betreuer und liefert `{coaches:[…]}`.
    - Neu hinzukommende müssen aktiv sein (sonst 422 `coach_ids`). Schon zugeordnete passive dürfen bleiben.
    - Ein Trainer, der sich selbst entfernt, bekommt 409 `self_removal`.
  - `POST /api/tournaments/{id}/participants` mit `{player_id, fee_case?, fee_override_cents?, fee_reason?}` ergibt 201 `{participant:{…}}`.
    - Ohne `fee_case` gilt `Fee::defaultCase(club_id)`. Der Betrag kommt aus `Fee::resolve`.
    - Ist der Spieler schon im Turnier, ergibt das 409 `duplicate_participant`. Ein unbekannter Spieler ergibt 422.
  - `PUT /api/tournaments/{id}/participants/{pid}` mit einem Teil von `{fee_case, fee_override_cents, fee_reason}` ergibt `{participant:{…}}`. `fee_override_cents: null` setzt auf den berechneten Betrag zurück.
  - `DELETE /api/tournaments/{id}/participants/{pid}` ergibt `{deleted:true}`.
  - Warnungen in `GET`:
    - `athlete_is_coach` (`detail` „Name, Vorname“): Ein Athlet ist über `coaches.player_id` zugleich Betreuer dieses Turniers.
    - `club_without_state` (`detail` Vereinsname): Ein Athlet gehört einem Verein der Vereinsliste ohne Bundesland.
  - Alle Änderungen nur, wenn `TournamentAccess::canEdit` gilt (sonst 403, bei nicht sichtbaren Turnieren 404).
  - Protokoll mit `object_type` `tournament` und der Turnier-ID:
    - `create`, `update` (Feldnamen), `delete`
    - `coaches`
    - `participant_add`, `participant_update` (Feldnamen), `participant_remove`
- Nie schreibbar über die Schnittstelle (403): `id`, `status`, `kind`, `created_by`, `reviewed_by`, `reviewed_at`, `return_comment`, `fee_cents`, `fee_overridden`, alle `frozen_…`.

- [ ] **Step 1: Write the failing tests** (`tests/TournamentsApiTest.php`).

  **Testaufbau:**
  - Erfundene Vereine: SVBB (BER), BC Potsdam (BRA), „Ohne Land e.V.“ (in der Vereinsliste, ohne Bundesland).
  - Spieler: einer ohne Vereinszuordnung, einer, der über `coaches.player_id` auch Betreuer ist.
  - Betreuer: „Trainer A“ verknüpft mit `trainer`, „Trainer B“ verknüpft mit `trainer-kaderpflege`.

  **Anlegen:**
  - `trainer` legt „A-RLT U11/U13“ in Friedrichsdorf an (27.02. bis 01.03.2026, 15000 Cent): 201.
  - `GET` zeigt `status` `planning`, `ak_year` 2026, Sätze 75/50/`null`, und Trainer A als Betreuer mit `is_me` true.
  - Als `trainer-kaderpflege` (Trainer B) fehlt das Turnier in der Liste.

  **Review Focus 1 (fremdes Turnier):**
  - Trainer B bekommt 404 bei `GET`, `PUT`, `DELETE`, bei `POST …/participants` und bei `PUT …/coaches`.
  - Danach ist das Turnier unverändert.

  **Sichtbarkeit nach Rollen:**
  - `pruefer` sieht das Turnier, `can.edit` ist false, `PUT` ergibt 403.
  - `admin` sieht und bearbeitet es.
  - `basis` bekommt bei `GET /api/tournaments` 403.

  **Athleten und Beträge:**
  - Spieler aus SVBB hinzufügen ergibt Fall `normal` und 15000.
  - Spieler ohne Verein ergibt Fall `guest`. Weil `guest_pct` fehlt, gibt es ohne Überschreiben 422 `fee_override_cents`. Mit 18000 und Grund klappt es.
  - Fall `cancel` ergibt 7500 und `attended` false. Überschreiben auf 4100 mit Grund „Stornokosten“ ergibt `fee_overridden` true.
  - Zweimal derselbe Spieler ergibt 409.

  **Review Focus 4 (Neuberechnung):**
  - Grundbetrag auf 12000 setzen: normal 12000, Absage bleibt 4100 (überschrieben).
  - `fee_override_cents: null` beim Absage-Athleten setzt auf 6000 zurück.

  **Review Focus 2 (Mass Assignment):**
  - `PUT` mit `{title:"x", status:"checked"}` ergibt 403 `fields:["status"]`, der Titel bleibt.
  - `POST …/participants` mit `fee_cents` ergibt 403 `fields:["fee_cents"]`.

  **Review Focus 5 (Daten):**
  - `PUT` mit `end_date` 2026-02-01 ergibt 422 `end_date`.
  - Ein Turnier vom 30.12.2026 bis 02.01.2027 hat `ak_year` 2026, und die AK eines Athleten mit Jahrgang 2008 ist `U19`.

  **Betreuer:**
  - Trainer A setzt `coach_ids` auf `[B]` ohne sich selbst: 409 `self_removal`.
  - `[A, B]` klappt, danach sieht Trainer B das Turnier.
  - Ein passiver Betreuer neu hinzu ergibt 422.

  **Warnungen:**
  - Athlet aus „Ohne Land e.V.“ ergibt `club_without_state`.
  - Der Athlet, der auch Betreuer des Turniers ist, ergibt `athlete_is_coach`.

  **Löschen:**
  - Trainer B (nicht Anlegender) bekommt beim Löschen 403.
  - Trainer A löscht: `GET` ergibt 404, das Protokoll hat einen Eintrag `delete`.

  **Trainer ohne Betreuer-Eintrag:**
  - Ein `coach` ohne Verknüpfung legt an: 403 `no_coach_link`.
  - `admin` legt an: 201, ohne Betreuer.

  **Protokoll:**
  - Der Eintrag zu `participant_update` nennt `fee_case, fee_override_cents, fee_reason`, aber keinen Namen und keinen Betrag.
- [ ] **Step 2: Run** `php tests/run.php TournamentsApi`. Erwartet: FAIL.
- [ ] **Step 3: Implement** `TournamentRepo` und `TournamentsController`. Die Prüfreihenfolge je Anfrage ist:
  1. Turnier laden, sonst 404.
  2. Sichtbarkeit prüfen, sonst 404.
  3. Unbekannte Felder prüfen (403).
  4. Werte prüfen (422).
  5. Bearbeitungsrecht prüfen (403).
  6. Transaktion.
  
  Die Spielerfelder kommen live aus `players` und `clubs` (2a friert nicht ein). Routen mit festen Teilpfaden vor `/{id}` registrieren, wie in `PlayersController`.
- [ ] **Step 4: Run** `php tests/run.php`. Erwartet: alle grün.
- [ ] **Step 5: Commit** `git commit -m "feat: tournaments api with coaches and participants"`

### Task 7: Ausgaben in der Planung (Schnittstelle)

**Files:**
- Modify: `src/Repo/TournamentRepo.php`, `src/Api/TournamentsController.php`, `tests/TournamentsApiTest.php` (oder neue Datei `tests/TournamentExpensesApiTest.php` mit eigenem Aufbau)

**Interfaces:**
- Produces: `expenses:[{id, spent_on, cost_item, description, amount_cents, payer_coach_id, payer_name, foreign_note, created_by_name, can_edit}]` in `GET /api/tournaments/{id}`, sortiert nach `spent_on` (leere zuletzt), dann `id`. `payer_name` ist `null` bei Kreditkarte.
- Produces:
  - `POST /api/tournaments/{id}/expenses` mit `{spent_on?, cost_item, description?, amount_cents, payer_coach_id, foreign_note?}` ergibt 201 `{expense:{…}}`. `payer_coach_id` ist Pflicht (`null` heißt Kreditkarte).
  - `PUT /api/tournaments/{id}/expenses/{eid}` mit einem Teil davon ergibt `{expense:{…}}`.
  - `DELETE /api/tournaments/{id}/expenses/{eid}` ergibt `{deleted:true}`.
- Regeln (Design 8.5):
  - `amount_cents` ist eine ganze Zahl von -10.000.000 bis 10.000.000 und nicht 0.
  - `cost_item` muss ein aktiver Kostenpunkt sein. Beim Ändern darf der gespeicherte Wert unverändert bleiben, auch wenn er inzwischen inaktiv ist.
  - `description` hat höchstens 190 Zeichen, `foreign_note` höchstens 100. `spent_on` ist ein Datum oder `null`.
  - `payer_coach_id` ist `null` oder ein Betreuer dieses Turniers.
  - Ohne `tournaments.all` write darf man nur `null` oder den eigenen Betreuer als Zahler eintragen. Ändern und Löschen geht nur bei selbst angelegten Ausgaben, sonst 403.
  - Mit `tournaments.all` write gilt keine dieser Einschränkungen.
  - Turnier muss bearbeitbar sein (`TournamentAccess::canEdit`).
  - Protokoll mit `object_type` `tournament`: `expense_add`, `expense_update` (Feldnamen), `expense_remove`.

- [ ] **Step 1: Write the failing tests:**
  - Trainer A trägt „Unterkunft, Hotel, 83200, Kreditkarte“ und „Reisekosten, Handyticket, 520, Zahler A“ ein. `GET` zeigt beide, `can_edit` true.
  - Trainer A mit Zahler B ergibt 403 `fields:["payer_coach_id"]`. Trainer B (jetzt im Turnier) ändert die Ausgabe von A: 403. B löscht sie: 403.
  - `admin` ändert die Ausgabe von A und setzt den Zahler auf B: 200.
  - `amount_cents` 0, `"520"` und 10.000.001 ergeben 422. Ein unbekannter Kostenpunkt ergibt 422. Ein Zahler, der nicht im Turnier ist, ergibt 422.
  - Ein Kostenpunkt, der nach dem Anlegen inaktiv wird: Ändern nur der Beschreibung klappt, neu anlegen mit ihm ergibt 422.
  - Review Focus 1: Ein Trainer ohne Zugriff bekommt 404 für `POST`, `PUT` und `DELETE` auf Ausgaben.
  - Feld `created_by` im Body ergibt 403.
- [ ] **Step 2: Run** den Filter. Erwartet: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php tests/run.php`. Erwartet: alle grün.
- [ ] **Step 5: Commit** `git commit -m "feat: tournament expenses during planning"`

### Task 8: Oberfläche – Verwaltung und Betreuerliste

**Files:**
- Create: `public/js/coaches.js`
- Modify: `public/js/admin.js`, `public/js/roster.js` (Reiter), `public/js/home.js` (Route `#/kader/betreuer`, Kachel „Verwaltung“ auch mit `settings.fees` write), `public/css/app.css`, `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`

**Interfaces:**
- Consumes: `GET`/`PUT /api/settings/fees` (Task 4), `GET`/`POST`/`PUT /api/coaches` (Task 5), `GET /api/players` (für die Auswahl des Spielers), `GET /api/me` (`permissions`).
- Produces: `renderCoaches(box: HTMLElement, sess): void` in `coaches.js`, aufgerufen vom Reiter „Betreuer“ in `renderRoster` (`tab === 'coaches'`, Hash `#/kader/betreuer`, sichtbar mit `coaches` read, Bearbeiten mit write).
- Verwaltung: Abschnitt „Eigenanteile und Listen“ nur mit `settings.fees` write.
  - Drei Zahlenfelder in Prozent: Geschwisterkind, Absage, anderer Landesverband (leer erlaubt).
  - Zwei Listen (Kostenpunkte, Konten) mit Umbenennen, aktiv/inaktiv, Hinzufügen und Reihenfolge per „hoch“/„runter“.
  - Hinweis: „Änderungen gelten nur für neu angelegte Turniere.“
- Betreuerliste:
  - Tabelle Name, Vorname, aktiv, Benutzerkonto, Kaderspieler.
  - Bearbeiten im Dialog wie bei den Vereinen. Benutzer aus `users`, Spieler aus `GET /api/players` als Auswahl mit Suche, jeweils mit „keine Verknüpfung“.
  - Hinweis im Dialog: „Keine Kontodaten eintragen, sie liegen in DiGS.“

- [ ] **Step 1: Write the failing smoke checks:**
  - `admin` sieht in der Verwaltung den Abschnitt und ändert Geschwisterkind auf 80. Nach dem Neuladen steht dort 80.
  - Ein neuer Kostenpunkt erscheint am Ende. Inaktiv gesetzt erscheint er abgeblendet.
  - `kaderpflege` sieht den Abschnitt nicht. Den Reiter „Betreuer“ sieht er, legt einen Betreuer an und verknüpft ihn mit „Tina Training“.
  - `trainer` sieht den Reiter ohne Schaltflächen zum Bearbeiten. `basis` sieht den Reiter ohne Bearbeiten.
  - Ein doppelt verknüpftes Konto zeigt die Meldung „Dieses Benutzerkonto gehört schon zu einem anderen Betreuer.“
- [ ] **Step 2: Run** den Rauchtest. Erwartet: FAIL.
- [ ] **Step 3: Implement.** Inhalte nur über `dom.js`, Fehlertexte über `errorText`. Prozentwerte als ganze Zahlen (`inputmode="numeric"`).
- [ ] **Step 4: Run** den Rauchtest in Chromium, Firefox und WebKit. Erwartet: grün. `tests/ui-checklist.md` um die Punkte ergänzen.
- [ ] **Step 5: Commit** `git commit -m "feat: fee settings and coaches list in ui"`

### Task 9: Oberfläche – Turnierübersicht und Turnier in Planung

**Files:**
- Create: `public/js/money.js`, `public/js/tournaments.js`, `public/js/tournament.js`
- Modify: `public/js/home.js` (Kachel und Routen), `public/css/app.css`, `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`

**Interfaces:**
- Produces (`money.js`, ES-Modul ohne DOM):
  - `parseEuro(text: string): number | null` liefert Cent.
    - „€“ und Leerraum (auch geschützter) werden entfernt.
    - Mit Komma: Punkte sind Tausendertrenner, das Komma ist Dezimaltrenner.
    - Ohne Komma: `^\d{1,3}(\.\d{3})+$` gilt als Tausender, sonst ist ein Punkt Dezimaltrenner.
    - Höchstens zwei Nachkommastellen. Ein führendes `-` nur mit `{allowNegative:true}` als zweitem Argument.
    - Alles andere ergibt `null`.
  - `formatEuro(cents: number): string` mit `Intl.NumberFormat('de-DE', {style:'currency', currency:'EUR'})`.
  - `formatTerm(start: string, end: string): string`: „27.02.–01.03.2026“, bei gleichem Jahr ohne erstes Jahr, bei gleichem Tag nur ein Datum, über den Jahreswechsel beide Jahre.
- Produces:
  - `renderTournaments(root, sess)` für `#/turniere`
  - `renderTournament(root, sess, id: number)` für `#/turniere/{id}`
  - Kachel „Turniere“ mit Hash `#/turniere`, aktiv mit `tournaments` oder `tournaments.all`
- Übersicht (Design 8.12, Variante A):
  - Filter Status (Alle, Planung, In Abrechnung, Zur Prüfung, Geprüft), Jahr des Anfangsdatums (Werte aus den Daten, Standard das laufende Jahr, dazu „alle“), „nur meine“ und Suche in Maßnahme und Ort.
  - „Nur meine“ ist ohne `tournaments.all` angehakt und gesperrt, mit `tournaments.all` standardmäßig aus.
  - Zählung „3 von 12 Turnieren“.
  - Spalten: Termin, Maßnahme · Ort, Status, Athleten, Zuschuss. Zuschuss zeigt in 2a „–“. Bei Status „In Abrechnung“ zusätzlich „x von y bestätigt“.
  - Klick auf die Zeile öffnet das Turnier.
  - „Neues Turnier“ nur mit `tournaments` write oder `tournaments.all` write. Der Dialog fragt Maßnahme, Ort, von, bis, Grundbetrag und Konto ab. Danach geht es direkt in das Turnier.
- Turnier:
  - Stammdaten bearbeiten, mit Sätzen und dem Hinweis „aus der Verwaltung übernommen“.
  - Betreuer: Auswahl aus aktiven Betreuern, entfernen.
  - Athleten:
    - Hinzufügen per Auswahl mit Suche aus `GET /api/players`, bereits enthaltene sind ausgeblendet.
    - Tabelle Name, Verein, BL, m/w, Jg., AK, Kader, Fall (Auswahl), Betrag, Grund, Entfernen.
    - Überschriebene Beträge sind markiert, mit „zurücksetzen“.
    - Bei `special` und bei `guest` ohne Satz öffnet sich das Betragsfeld sofort.
  - Ausgaben: Tabelle und Formular, Zahler-Auswahl „Kreditkarte“ plus die Betreuer, für Trainer ohne `tournaments.all` nur „Kreditkarte“ und er selbst.
  - Warnungen oben.
  - „Turnier löschen“ nur mit `can.delete`, mit Rückfrage.
  - Ohne `can.edit` alles nur lesend.

- [ ] **Step 1: Write the failing smoke checks:**
  - Review Focus 3: `parseEuro` mit den Werten aus dem Review Focus. Im Formular zeigt `12,345` die Meldung „Bitte einen Betrag wie 12,50 eingeben.“ Im Netzwerk-Tab gibt es dann keine Anfrage.
  - `formatTerm('2026-12-30','2027-01-02')` ergibt „30.12.2026–02.01.2027“, `formatTerm('2026-02-27','2026-03-01')` ergibt „27.02.–01.03.2026“.
  - Als `trainer` (vorher im Seed oder über `kaderpflege` als Betreuer verknüpft):
    - Kachel öffnen, „Neues Turnier“ mit Friedrichsdorf anlegen.
    - Zwei Athleten hinzufügen. Bei einem den Fall auf „Absage“ setzen, der Betrag zeigt „75,00 €“.
    - Auf „41,00“ mit Grund überschreiben, der Betrag ist markiert.
    - Grundbetrag auf „120,00“ ändern: Der normale Athlet zeigt „120,00 €“, die Absage bleibt „41,00 €“.
    - Eine Ausgabe „5,20“ mit Zahler er selbst eintragen.
  - Übersicht als `trainer`: „nur meine“ ist angehakt und gesperrt, das Turnier erscheint, Jahresfilter 2026.
  - Review Focus 5: Ein Turnier vom 30.12.2026 bis 02.01.2027 erscheint unter 2026. Ende vor Anfang im Dialog zeigt die Meldung „Das Ende liegt vor dem Anfang.“
  - Als `trainer-kaderpflege` ohne Zuordnung erscheint das Turnier nicht. Ein direkter Aufruf von `#/turniere/{id}` zeigt „Turnier nicht gefunden.“
  - Als `pruefer` ist das Turnier sichtbar und alles nur lesend.
  - Als `basis` ist die Kachel „Turniere“ gesperrt.
- [ ] **Step 2: Run** den Rauchtest. Erwartet: FAIL.
- [ ] **Step 3: Implement.** Nach jeder Änderung das Turnier neu laden und alles aus der Antwort anzeigen, keine eigene Rechnung im Browser. Beträge mit `parseEuro` vor dem Senden umwandeln, bei `null` nicht senden.
- [ ] **Step 4: Run** den Rauchtest in Chromium, Firefox und WebKit. Erwartet: grün. `tests/ui-checklist.md` ergänzen, auch mit Prüfung auf dem iPad quer (Tabelle der Athleten scrollt waagerecht).
- [ ] **Step 5: Commit** `git commit -m "feat: tournament overview and planning view"`

### Task 10: Vorschau-Daten, Auslieferung 1.3.0

**Files:**
- Modify: `tools/dev-env/seed-preview.php`, `src/Version.php`, `tests/HealthTest.php`, `README.md`, `docs/STATUS.md`

- [ ] **Step 1: Seed erweitern** in `tools/dev-env/seed-preview.php` (nur erfundene Daten):
  - Benutzer `test:trainer` und `test:trainer-kaderpflege` mit Namen und Rollen wie in `TestAuthProvider::defaultPersonas()` anlegen, samt `user_roles`. Rollen werden sonst nur beim ersten Anmelden vergeben.
  - Betreuer „Training, Tina“ und „Doppelrolle, Theo“ damit verknüpfen, dazu „Muster, Jana“ ohne Verknüpfung.
  - Ein Beispielturnier in Planung, bei dem nur Tina Betreuerin ist.
- [ ] **Step 2:** `Version::NUMBER` auf `1.3.0`, `HealthTest` anpassen.
- [ ] **Step 3: Run** `php tests/run.php` und den Rauchtest. Erwartet: alles grün.
- [ ] **Step 4: Dokumentation:**
  - `README.md`: Abschnitt „Turniere planen“ mit Rollen, Betreuerliste, Sätzen und dem Hinweis, dass 2b und 2c folgen.
  - `docs/STATUS.md`: Abschnitt „Turnierabrechnung Stufe 2a“ mit Task-Tabelle, die Festlegungen dieses Plans unter „Entscheidungen“ und die Migrationen 004 und 005 unter „Nächster Schritt“ (zuerst per phpMyAdmin einspielen).
- [ ] **Step 5: Paket bauen** nach dem Zusammenführen auf `main`: `php tools/package.php`. `HOCHLADEN.txt` nennt 004 und 005 vor den Dateien.
- [ ] **Step 6: Verifikation auf dem Test-Webspace (Projektinhaber):**
  - Migrationen 004 und 005 einspielen, Dateien hochladen. `/api/health` muss `1.3.0` liefern.
  - Mit der Testanmeldung die neuen Punkte der Checkliste durchgehen.
  - In der Verwaltung den Satz für „anderer Landesverband“ eintragen (Design 11).
- [ ] **Step 7: Commit** `git commit -m "chore: release 1.3.0 with tournament planning"`
