# Turnierplanung: Kalenderimport und Turnierplan – Umsetzungsplan

Stand 27.12.2026, überarbeitet nach Torstens Antworten vom selben Tag · **Freigegeben am 27.12.2026** (Pull-Request #49). Antworten und Folgen stehen am Ende. Beim Ablegen im Repository angepasst, siehe „Geändert beim Ablegen im Repository“ am Ende.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Eine neue Kachel „Turnierplanung“ mit zwei Unterpunkten. „Turniere importieren“ holt Turniere aus den Kalendern von DBV und Badminton Europe in die App. „Turnierplan“ bewertet sie, zeigt die passenden Kaderathleten, merkt Athleten vor und übergibt ein Turnier an die Turnierabrechnung.

**Architecture:** Der Kalender bekommt eigene Tabellen (`calendar_…`), getrennt von den Turnieren der Abrechnung (`tournaments`). Es gibt zwei Dateiformate, je mit einem Adapter (`App\Calendar\CalendarFormat`): den DBV-Export und die feste `BVBB-Turnierliste-1` für alle anderen Webseiten. Die App erkennt das Format selbst. Ein reiner Abgleich (`CalendarMatcher`) entscheidet je Zeile: neu, geändert, unverändert oder mögliche Dublette. Eine weitere Webseite braucht keine Änderung an der App, nur eine Liste im festen Format. Altersklassen und Zahlen berechnet der Server, die Oberfläche zeigt sie an.

**Tech Stack:** Bestehend: PHP 8.4 ohne Framework, eigener Test-Runner (`php tests/run.php`), MariaDB 10.11, statisches JavaScript ohne Build (`public/js/*.js`, Aufbau über `dom.js`), Rauchtest mit Playwright in Docker (`tools/ui-smoke/smoke.py`).

**Spec:** Abschnitt „Spezifikation“ in diesem Dokument. Vorlage für Oberfläche und Verhalten ist der Prototyp `prototype/turnierplanung.html` (Artefakt „Turnierplanung Prototyp“). Er ist Anschauung, kein Produktivcode. Bei Widerspruch gilt dieses Dokument.

## Reihenfolge und Umfang

- **Voraussetzung:** Stufe 2a ist auf `main` (Tabellen `tournaments`, `tournament_participants`, `coaches`, Klassen `Fee`, `TournamentAccess`, `TournamentRepo`). Stufe 2c der Turnierabrechnung ist zurückgestellt **[Du, 27.12.2026]**, dieser Plan kommt deshalb davor. Er hängt technisch nur an 2a. Bekommt `coach` später mit 2c neue Rechte, bekommt `lead_coach` sie in derselben Migration auch.
- **Teil A (Task 1 bis 4):** Import. Danach stehen alle Turniere des Jahres in der App.
- **Teil B (Task 6 bis 11):** Turnierplan. Jeder Teil bekommt eine eigene Version und wird lokal in der Apache-Vorschau abgenommen (`README.md`, „Version lokal abnehmen“). **[Du]**
- **Nicht in diesem Plan:** automatischer Abruf der Webseiten, Hilfsprogramm zum Auslesen **[Du: später]**, E-Mail-Versand der Pläne, PDF auf dem Server, Anbindung an Spond, Kostenschätzung für das Jahr, Trainingsplanung und Papershift.

## Spezifikation

**[Du]** = von Torsten so gesagt. Alles andere ist mein Vorschlag, bitte mit der Freigabe prüfen.

### S1 Kachel und Unterpunkte
- Neue Kachel „Turnierplanung“ auf der Startseite, neben „Turniere“ (Abrechnung). **[Du: neue Kachel]**
- Zwei Unterpunkte in dieser Reihenfolge: „Turniere importieren“ und „Turnierplan“. **[Du]**
- Der Turnierplan gilt für alle aktiven Kaderathleten, auch wenn sie schon O19 sind. Er enthält Turniere von U09 bis U19 und O19. **[Du]**
- Im Turnierplan gibt es drei Ansichten wie im Prototyp: „Turniere“, „Athleten“, „Plan für Eltern“.

### S2 Quellen und Importweg
- Zwei Quellen zum Start, weitere sollen dazukommen können. **[Du]**

| Quelle | Datei | Weg |
| --- | --- | --- |
| DBV-Turnierkalender (`dbv`) | CSV „Download Liste“ der Seite | https://turniere.badminton.de/ öffnen, Jahr und Filter wählen, „Download Liste“, hochladen |
| Badminton Europe (`bec`) und jede weitere Webseite | feste Liste `BVBB-Turnierliste-1` | Claude erstellt die Datei im Projekt-Chat, höchstens einmal im Quartal **[Du]**, danach hochladen |

- Es gibt **ein** Feld zum Hochladen. Die App erkennt am Inhalt, welche der beiden Dateien es ist, und zeigt Format, Quelle und Stand an. Der Dateiname spielt keine Rolle.
- Die Turniere des BVBB kommen über den DBV-Export. **[Du]** Beim DBV steht dazu der Hinweis: „Der voreingestellte JWS-Kalender enthält keine Turniere des BVBB. Dafür den großen Turnierkalender wählen und ein zweites Mal exportieren.“ Ihr Veranstalterkürzel im Export ist noch nicht bekannt. Unbekannte Kürzel zeigt die App unverändert an.
- Turniere, die in keiner Quelle stehen, legt man von Hand an (`manual`).
- Die Seite zeigt je Quelle den letzten Import: Datum, Person, Zahl der Turniere, Stand der Liste.
- Vor dem Übernehmen gibt es immer eine Vorschau. Nichts wird ohne Bestätigung gespeichert.
- **Welche Turniere übernommen werden:** alle mit einer AK von U09 bis U19 und alle mit O19. **[Du]** U22 zählt wie überall in der App als O19. Turniere nur für O35, Senioren, Para oder mit Bereich `unklar` werden übersprungen und in der Vorschau unter „nicht für die Turnierplanung“ gezählt. Ein Turnier mit Bereich `Erwachsene` ohne AK bekommt O19. Ein Turnier mit Bereich `Jugend` ohne AK wird übernommen und als „Altersklasse fehlt“ gemeldet.

### S3 Dateiformate
**DBV** (geprüft an einem Export vom 27.12.2026): UTF-8, mit oder ohne BOM, Trennzeichen `;`, Datum `TT.MM.JJJJ`, 29 Spalten:
`Start-Datum; End-Datum; Name; Turnierart; Ordnungsnummer; Land; Ort; Postleitzahl; Region; Offener-Turniername; Veranstalter; Kategorie; Meldeschluss; Turnier-Link; Ausschreibung-Link; Ausschreibung-PDF; Erstell-Datum; Sichtbarkeits-Datum; Ausschreibung-Erstell-Datum; Turnier.de-Link-Erstell-Datum; AK_U9; AK_U11; AK_U13; AK_U15; AK_U17; AK_U19; AK_U22; AK_O19; AK_O35`
- Die AK-Spalten enthalten die Disziplinen (`Einzel/Doppel/Mixed`) oder sind leer.
- Namen beginnen teils mit einem Leerzeichen. Der Ort `N. N.` heißt „noch offen“ und wird leer. Land `DE` wird `Deutschland`.
- Die Kennung steckt im Turnier-Link in zwei Schreibweisen: `/tournament/<GUID>` und `tournament.aspx?id=<GUID>`. Sie fehlt oft und kommt später dazu.
- Erkannt an den Spalten `Start-Datum`, `End-Datum`, `Name`, `Turnierart`, `Veranstalter`, `Turnier-Link` und `AK_U19`.

**BVBB-Turnierliste-1** (vollständig beschrieben in `docs/turnierliste-format.md`): UTF-8, Trennzeichen `;`, Datum `TT.MM.JJJJ`, 17 Spalten:
`Format; Quelle; Stand; Kennung; Name; Beginn; Ende; Ort; Land; Veranstalter; Kategorie; Bereich; Altersklassen; Meldeschluss; Abgesagt; Turnier-Link; Ausschreibung-Link`
- Erkannt an `BVBB-Turnierliste-1` in der Spalte `Format`. Eine andere Nummer ergibt die Meldung „Dieses Format kennt die App noch nicht.“
- `Quelle` ist in allen Zeilen gleich, sonst wird die Datei abgelehnt. `DBV` und `MANUAL` sind nicht erlaubt. Eine neue Quelle wird ohne Programmänderung angenommen, die Vorschau weist darauf hin.

Gelesen wird über die Spaltennamen, nicht über die Position. Fehlt eine Pflichtspalte, bricht der Import mit ihrem Namen ab. Unbekannte zusätzliche Spalten sind erlaubt und werden gemeldet.

### S4 Wiedererkennen und Dubletten
Reihenfolge je Zeile, der erste Treffer zählt:
1. Gleiche Quelle, gleiche Kennung.
2. Gleiche Quelle, gleicher Schlüssel aus Jahr, Veranstalter und Name (Leerraum vereinheitlicht, Groß- und Kleinschreibung egal). Das Datum gehört nicht in den Schlüssel, damit ein verschobenes Turnier erkannt wird.
3. **Mögliche Dublette**, die ein Mensch entscheidet: exakt gleicher Anfang und gleiches Ende, mindestens eine gemeinsame AK, und der Ort ist gleich oder bei einem der beiden leer. Innerhalb derselben Quelle muss zusätzlich der Veranstalter gleich sein und die Menge der AK übereinstimmen (Turnier wurde umbenannt).
4. Sonst neu.

- Bei einer möglichen Dublette wählt man „ist dasselbe Turnier“ oder „ist ein anderes Turnier“. Ohne Entscheidung lässt sich der Import nicht übernehmen.
- Ein zusammengeführtes Turnier hat zwei Quellenzeilen. Bei widersprüchlichen Werten gilt DBV vor den anderen Quellen, ein leerer Wert überschreibt nie einen gefüllten. Beispiel: Refrath Cup, Meldeschluss vom DBV, Kennung von Badminton Europe.
- Von Hand geänderte Felder überschreibt der Import nicht. Die Vorschau zeigt die Abweichung.
- Priorität, Vormerkungen und Verknüpfung zur Abrechnung ändert ein Import nie.
- Turniere, die in der neuen Datei fehlen, werden nie gelöscht. Die Vorschau nennt sie, wenn sie aus derselben Quelle, demselben Jahr und von einem Veranstalter stammen, der in der Datei vorkommt.

### S5 Prioritäten
- 1 sehr interessant, 2 interessant, 3 möglich für einzelne, 4 uninteressant, 5 ausgeblendet. **[Du]** Ohne Bewertung steht ein Turnier auf „offen“.
- Sichtbar ist zu Beginn alles außer 5, damit man das ganze Jahr überblickt. **[Du]**
- Die Priorität gilt zentral, der Landestrainer schlägt vor, die Funktionäre ergänzen. **[Du]** Setzen dürfen sie verantwortliche Trainer, Prüfer und der Administrator, ein Trainer sieht sie nur. Funktionäre sind die Vizepräsidenten, auch Finanzen. **[Du]** Es gibt keinen Freigabeschritt. Die App zeigt, wer zuletzt geändert hat.
- Je AK ist eine Abweichung möglich (U13 Prio 1, U15 Prio 3).
- Vorbelegung **[Du: passt so]** nur beim ersten Anlegen durch den Import: Veranstalter `DBV` mit Turnierart „Meisterschaft“ 1, `GRN` 2, `GRW`, `GRM` und `GRSO` 4, alles andere offen.
- Reine O19-Turniere aus einer Turnierliste (Badminton Europe, 47 im Jahr 2027, darunter die All England) beginnen mit 5, sonst überdecken sie die Jugendturniere. Der Filter „5 ausgeblendet“ zeigt sie, dort holt man einzelne hoch. O19-Turniere von DBV und Gruppen folgen der Regel oben und sind sichtbar.

### S6 Passende Kaderathleten
- Gezählt werden aktive Spieler der Kaderliste, auch Sparringkader, deren AK im Jahr des Turnierbeginns zum Turnier passt. **[Du]** Wer schon O19 ist, aber noch aktiv im Kader steht, erscheint überall wie die anderen und zählt bei O19. **[Du]** Die Bezeichnung ist „passende AK“, nie „startberechtigt“ oder „nominiert“.
- Wer im letzten Jahr seiner AK ist, zählt auch zur nächsthöheren. Wer im ersten Jahr ist, nicht. **[Du]** Diese Athleten stehen getrennt: „8 +5“. Wer schon über die eigene AK zählt, wird nicht doppelt gezählt. Wer im letzten Jahr U19 ist, zählt so auch zu O19. **[Du]** O19 selbst hat keine höhere AK.
- Ohne Jahrgang bleibt die AK leer, wie überall in der App. **[Du]** Der Athlet zählt dann bei keinem Turnier als passend, lässt sich aber als Ausnahme vormerken. Die Ansicht „Athleten“ zeigt bei ihm „Jahrgang fehlt“.

### S7 Vormerken
- Trainer merken Athleten für ein Turnier vor. **[Du]** Als Ausnahme lässt sich jeder andere aktive Spieler hinzufügen, auch ein zwei Jahre jüngerer. **[Du]** Ausnahmen ändern die Zahl der passenden Athleten nicht.
- Hinweise, die nichts verhindern: Athlet ist für ein zeitgleiches Turnier vorgemerkt. Zwei Turniere mit gemeinsamer AK und Priorität 1 oder 2 überschneiden sich.

### S8 Übergabe
- „In Turnierabrechnung übernehmen“ legt ein Turnier in Planung an, mit Maßnahme, Ort, Termin und den vorgemerkten Athleten. **[Du]** Eigenanteil und Konto fragt ein Dialog ab.
- Danach führt das Turnier der Abrechnung. Vormerkungen im Plan sind gesperrt, der Plan zeigt den Link. Wird das Turnier in der Abrechnung gelöscht, ist der Plan wieder frei.
- Einladungstext für Spond zum Bearbeiten und Kopieren, die Namen getrennt davon. **[Du]** Die Rückmeldefrist ist sieben Tage vor Meldeschluss.

### S9 Plan für Eltern
- Ausdruck beziehungsweise PDF über den Browser, kein Zugang für Athleten oder Eltern. **[Du]**
- Zwei Fassungen: allgemeiner Plan (Turniere mit Priorität 1 oder 2, ohne Namen) und persönlicher Plan (nur ein Athlet mit seinen vorgemerkten Turnieren). Nie Namen anderer Athleten, nie Prioritäten.
- Auf jedem Blatt stehen der Stand und „Vorläufige Planung, Änderungen möglich. Verbindlich ist die Einladung in Spond.“

### S10 Rechte

Für Trainer gibt es zwei Stufen. **[Du]** Jeder Trainer bekommt genau eine davon, der Administrator vergibt sie in der Verwaltung:
- **Trainer** (`coach`, vorhandene Rolle): sieht den Turnierplan und merkt Athleten vor. Wer als Trainer Zugriff bekommt, hat diese Stufe. **[Du]**
- **Verantwortlicher Trainer** (`lead_coach`, neu): darf alles, was ein Trainer in der App darf, und dazu Turniere importieren, von Hand anlegen und Prioritäten setzen. **[Du: etwas mehr Berechtigung, Aufteilung mein Vorschlag]** Eine eigene Rolle nur für den Import entfällt.

| Bereich | admin | lead_coach | coach | reviewer | roster_editor | health_staff, basic |
| --- | --- | --- | --- | --- | --- | --- |
| `calendar` (Turniere sehen) | read | read | read | read | read | – |
| `calendar.import` (Import, von Hand anlegen und ändern) | write | write | – | – | – | – |
| `calendar.priority` | write | write | read | write | – | – |
| `calendar.nominations` (vormerken) | write | write | write | read | – | – |

- `lead_coach` bekommt in der Migration zuerst eine Kopie aller Rechte von `coach` (`INSERT … SELECT` aus `role_permissions`), danach die zusätzlichen. So gelten Kaderliste, Betreuerliste und eigene Turniere der Abrechnung für beide Stufen gleich.
- Personen: drei Vizepräsidenten und bei Bedarf der Vizepräsident Finanzen haben `reviewer`. Festangestellte und Honorartrainer werden im Programm nicht unterschieden **[Du]**, es zählt nur die Stufe.
- Spielerfelder im Plan: nur Name, Vorname, Verein, Kürzel, m/w, Jahrgang, AK, Kaderstatus. Ohne `calendar.nominations` read liefert die Schnittstelle nur Zahlen, keine Namen.

## Global Constraints

- Alle Regeln aus `CLAUDE.md`, `docs/STATUS.md` und den Global Constraints der Pläne 2a und 2b gelten weiter: Rechteprüfung auf dem Server bei jeder Anfrage, 403 mit Feldliste bei fremden Feldern, 422 mit Feldliste bei ungültigen Werten, Protokoll nur mit Feldnamen, vorbereitete Abfragen, keine fremden Server, Inhalte nur über `dom.js`.
- Migrationen: Schema und Daten in getrennten Dateien, jede trägt sich selbst in `schema_migrations` ein, `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`. Nummern sind die **nächsten freien** im Repository. Dieser Plan schreibt `NNN` und `NNN+1`.
- Version: nächste freie Nebenversion nach Teil A, die übernächste nach Teil B.
- AK der Turniere: `U09, U11, U13, U15, U17, U19, O19`. `U9` aus den Dateien wird zu `U09`, `U22` zu `O19`, `O35` entfällt.
- Links aus Dateien werden nur gespeichert, wenn sie mit `https://` oder `http://` beginnen, und mit `rel="noopener noreferrer"` ausgegeben.
- Testdaten sind erfunden (`tests/fixtures/calendar/`), im Aufbau wie S3. Die echten Listen kommen nicht ins Repository. Ausnahme ist der Prototyp: Er enthält echte, öffentliche Turnierdaten ohne Personen. **[Du]**
- Firefox am PC und Safari auf dem iPad müssen funktionieren. Testläufe auf einem Rechner nie parallel starten.

## Review Focus

1. **Zweiter Import derselben Datei:** keine neuen Turniere, alles „unverändert“, Prioritäten und Vormerkungen bleiben. Test in Task 3.
2. **Verschobenes oder später verlinktes Turnier:** neuer Termin bei gleichem Namen ergibt „geändert“, nicht „neu“. Kommt die turnier.de-Kennung erst im zweiten Import, wird sie ergänzt. Test in Task 2 und Task 3.
3. **Falsche oder kaputte Datei:** Kaderliste oder andere CSV hochgeladen, `BVBB-Turnierliste-2`, Excel-Datei statt CSV, Windows-1252 statt UTF-8, leere Datei, `31.02.2027`. Erwartet: verständliche Meldung, nichts gespeichert, nie 500. Test in Task 2 und Task 3.
4. **Jahreswechsel und AK:** Jahrgang 2015 ist 2027 letztes Jahr U13 und zählt „+“ bei U15, Jahrgang 2016 nicht. Jahrgang 2009 zählt „+“ bei O19, Jahrgang 2010 nicht. Ein Turnier vom 30.12.2027 bis 02.01.2028 rechnet mit 2027. Test in Task 6.
5. **Namen am falschen Ort:** Ohne `calendar.nominations` read stehen in keiner Antwort Spielernamen. Der allgemeine Elternplan enthält keinen Namen, der persönliche nur den einen. Test in Task 7 und Task 10.

## Dateistruktur

| Pfad | Aufgabe |
| --- | --- |
| `migrations/NNN_calendar.sql`, `NNN+1_seed_calendar.sql` | Tabellen, Rechte |
| `src/Calendar/CalendarFormat.php` | Schnittstelle der Adapter |
| `src/Calendar/CsvReader.php` | CSV lesen, Zeichensatz und Kopf prüfen |
| `src/Calendar/DbvExport.php`, `TournamentList.php` | je Dateiformat ein Adapter |
| `src/Calendar/FormatDetector.php` | erkennt das Format am Inhalt |
| `src/Calendar/CalendarMatcher.php` | Abgleich nach S4, ohne Datenbank |
| `src/Domain/SeasonAge.php` | passende AK nach S6, ohne Datenbank |
| `src/Repo/CalendarRepo.php` | Datenbankzugriff |
| `src/Api/CalendarImportController.php`, `CalendarController.php` | Schnittstellen |
| `public/js/planning.js` | Rahmen der Kachel, Unterpunkte |
| `public/js/planning-import.js`, `planning-list.js`, `planning-athletes.js`, `planning-print.js`, `invite.js` | Ansichten |

---

### Task 0: Ausgangslage prüfen, Dokumente ablegen

**Files:**
- Create: `docs/superpowers/plans/2026-12-27-turnierplanung.md` (dieser Plan), `docs/turnierliste-format.md` (aus `claude/turnierliste-format.md`), `prototype/turnierplanung.html` (alle drei liefert der Projektinhaber)
- Modify: `docs/README.md` (Zuordnung der beiden Dokumente zu den Projektfassungen), `docs/ideenliste.md` (Projektfassung)

- [ ] **Step 1:** Prüfen, dass die Voraussetzungen oben auf `main` vorhanden sind. Die nächste freie Migrationsnummer, die aktuelle Version und die tatsächliche Signatur von `AgeClass` in `docs/STATUS.md` festhalten. Den Code nach fest eingetragenen Rollenschlüsseln `coach` durchsuchen. Jede Stelle, die danach statt nach einem Recht entscheidet, muss auch für `lead_coach` gelten und wird in Task 1 angepasst. Weicht etwas von den Annahmen dieses Plans ab, anhalten und melden.
- [ ] **Step 2:** Dateien ablegen, Abschluss nach `CLAUDE.md`. Commit: `git commit -m "docs: tournament planning plan and prototype"`

## Teil A: Turniere importieren

### Task 1: Migrationen und Rechte

**Files:**
- Create: `migrations/NNN_calendar.sql`, `migrations/NNN+1_seed_calendar.sql`
- Modify: `tests/DbTest.php`, `tests/TournamentsApiTest.php`, `src/Auth/TestAuthProvider.php` (Testperson `trainer-leitung` nur mit `lead_coach`), `public/js/login.js` (Name der Rolle), betroffene Tests mit der Liste aller Rollen

**Interfaces – Produces:**
- `calendar_events`: `id`, `title VARCHAR(190) NOT NULL`, `place VARCHAR(190) NULL`, `postal_code VARCHAR(12) NULL`, `country VARCHAR(60) NULL`, `start_date DATE NOT NULL`, `end_date DATE NOT NULL`, `entry_deadline DATE NULL`, `organizer VARCHAR(40) NOT NULL`, `event_type VARCHAR(40) NULL`, `category VARCHAR(100) NULL`, `tournament_url VARCHAR(500) NULL`, `announcement_url VARCHAR(500) NULL`, `cancelled TINYINT(1) NOT NULL DEFAULT 0`, `manual_fields VARCHAR(500) NOT NULL DEFAULT ''` (Feldnamen, kommagetrennt), `priority TINYINT UNSIGNED NULL` mit `CHECK (priority BETWEEN 1 AND 5)`, `priority_by INT UNSIGNED NULL` (FK `users`), `priority_at DATETIME NULL`, `tournament_id INT UNSIGNED NULL` (eindeutig, FK `tournaments`, `ON DELETE SET NULL`), `created_by` (FK `users`), `created_at`, `updated_at`, `CHECK (end_date >= start_date)`, `KEY (start_date)`.
- `calendar_event_classes`: `event_id` (FK, `ON DELETE CASCADE`), `ak ENUM('U09','U11','U13','U15','U17','U19','O19')`, `disciplines VARCHAR(60) NULL`, `priority TINYINT UNSIGNED NULL` (Abweichung, 1 bis 5), Primärschlüssel aus beiden.
- `calendar_event_sources`: `id`, `event_id` (FK, `ON DELETE CASCADE`), `source VARCHAR(20) NOT NULL`, `external_id VARCHAR(64) NULL` (Großbuchstaben), `source_key VARCHAR(255) NOT NULL`, `values_json TEXT NOT NULL` (zuletzt gelesene Werte dieser Quelle), `last_import_id` (FK `calendar_imports`), `UNIQUE (source, external_id)`, `KEY (source, source_key)` (nicht eindeutig: zwei Turniere dürfen gleich heißen, wenn ihre Kennungen verschieden sind).
- `calendar_imports`: `id`, `source`, `format VARCHAR(40)`, `list_date DATE NULL` (Stand der Liste), `imported_by` (FK `users`), `imported_at`, `created_count`, `updated_count`, `unchanged_count`, `merged_count`, `skipped_count`.
- `calendar_nominations`: `event_id` (FK, `ON DELETE CASCADE`), `player_id` (FK `players`), `created_by` (FK `users`), `created_at`, Primärschlüssel aus Turnier und Spieler.
- Neue Rolle `lead_coach` und Rechte genau nach S10. Die Anzeige der Rolle in der Verwaltung heißt „Verantwortlicher Trainer“.

- [ ] **Step 1: Write the failing tests** in `tests/DbTest.php`: fünf neue Tabellen mit InnoDB und `utf8mb4_unicode_ci`. Rechte-Matrix und Rollenliste nach S10. Jedes Recht von `coach` hat auch `lead_coach`, mindestens in derselben Stufe. Priorität 0 und 6 scheitern, `NULL` geht. Löschen eines Kalenderturniers löscht AK, Quellen und Vormerkungen. Löschen eines verknüpften `tournaments` setzt `tournament_id` auf `NULL`, das Kalenderturnier bleibt. Zweimal dieselbe Kennung bei derselben Quelle scheitert, `NULL` darf mehrfach vorkommen.
  - `tests/TournamentsApiTest.php`: `trainer-leitung`, mit einem Betreuer verknüpft, legt ein Turnier an (201) und sieht nur eigene Turniere, wie `trainer`.
- [ ] **Step 2: Run** `php tests/run.php Db` und `php tests/run.php TournamentsApi`. Erwartet: FAIL.
- [ ] **Step 3: Implement** beide Dateien. `calendar_imports` vor `calendar_event_sources` anlegen.
- [ ] **Step 4: Run** `php tests/run.php`. Erwartet: alle grün.
- [ ] **Step 5: Commit** `git commit -m "feat: calendar schema and permissions"`

### Task 2: Dateien lesen und abgleichen (ohne Datenbank)

**Files:**
- Create: `src/Calendar/CalendarFormat.php`, `CalendarFileException.php`, `CsvReader.php`, `DbvExport.php`, `TournamentList.php`, `FormatDetector.php`, `CalendarMatcher.php`
- Create: `tests/CalendarFormatsTest.php`, `tests/CalendarMatcherTest.php`, `tests/fixtures/calendar/dbv.csv`, `turnierliste.csv`
- Modify: `tools/git-hooks/pre-commit` (Ausnahme nur für diese zwei erfundenen Dateien, sonst bricht der Schutz gegen echte Daten den Commit ab; dem Projektinhaber melden)

**Interfaces – Produces:**
- `CsvReader::read(string $bytes): array{header: list<string>, rows: list<array<string,string>>}`. Wirft `CalendarFileException` mit `reason` `empty`, `not_utf8` oder `not_csv`. BOM entfernen, CRLF und LF annehmen, Werte in Anführungszeichen dürfen `;` und Zeilenumbrüche enthalten.
- `interface CalendarFormat`:
  - `name(): string` (`DBV-Export` oder `BVBB-Turnierliste-1`)
  - `parse(array $header, list<array<string,string>> $rows): array{source: string, list_date: ?string, rows: list<CalendarRow>, issues: list<array{line:int, code:string, detail:string}>, unknown: list<string>}`
- `FormatDetector::detect(array $header, list<array> $rows): CalendarFormat`. Wirft `CalendarFileException` mit `reason` `unknown_format`, `unsupported_version` (Format beginnt mit `BVBB-Turnierliste-`, andere Nummer), `mixed_sources`, `bad_source` oder `missing_columns` (mit `columns`). `missing_columns` nur, wenn mindestens drei Erkennungsspalten des DBV oder die Spalte `Format` vorhanden sind.
- `CalendarRow` als Array: `line`, `title`, `place`, `postal_code`, `country`, `start_date`, `end_date`, `entry_deadline`, `organizer`, `event_type`, `category`, `tournament_url`, `announcement_url`, `cancelled`, `classes` (`array<string ak, ?string disciplines>`, U09 bis U19 und O19), `external_id`, `source_key`, `in_scope` (bool nach S2), `default_priority` (`null` oder 1 bis 5).
- `CalendarMatcher::sourceKey(string $startDate, string $organizer, string $title): string` = `JJJJ|organizer|titel` in Kleinbuchstaben, Leerraum zu einem Leerzeichen, auf 255 Zeichen begrenzt.
- `CalendarMatcher::rank(string $source): int`: `dbv` 1, `manual` 3, alle anderen 2. Kleiner gewinnt, bei Gleichstand das Alphabet.
- `CalendarMatcher::match(string $source, list<CalendarRow> $rows, list<array> $existing): list<array{row: CalendarRow, result: 'new'|'match'|'suspect'|'duplicate_in_file', event_id: ?int, suspects: list<int>}>`. `$existing` je Turnier: `id, title, place, start_date, end_date, organizer, classes: list<string>, sources: list<{source, external_id, source_key}>`.

- [ ] **Step 1: Fixtures** erfinden, alle 2027.
  - `dbv.csv` mit 10 Zeilen, davon 9 für die Turnierplanung: Name mit Leerzeichen am Anfang, `N. N.`, beide Link-Schreibweisen, ohne Kennung, ohne Meldeschluss, DBV-Meisterschaft U15/U19, `GRN`, zweimal `GRM`, eine Zeile mit U9 und U11, eine mit U19 und U22, eine DBV-Rangliste „12. Int. Muster-Cup U15“ in Musterstadt. Die neunte Zeile ist eine DBV-Meisterschaft nur für O19, die zehnte hat nur O35.
  - `turnierliste.csv` (`Quelle` `BEC`) mit 7 Zeilen: „YONEX Muster Cup U15 2027“ ohne Ort zum selben Termin wie der Muster-Cup, U17, `U11/U13/U15`, `Jugend` ohne AK, `Erwachsene`, `Para`, ein abgesagtes U19-Turnier. Sechs davon gehören zur Turnierplanung, nur `Para` nicht.
- [ ] **Step 2: Write the failing tests:**
  - **Erkennung:** `dbv.csv` ergibt `DBV-Export` mit Quelle `dbv`, `turnierliste.csv` ergibt `BVBB-Turnierliste-1` mit Quelle `bec` und Stand. Vertauschte Spaltenreihenfolge und eine zusätzliche Spalte ändern nichts, die zusätzliche steht in `unknown`. `Quelle` `XYZ` wird angenommen.
  - DBV: führendes Leerzeichen weg, `N. N.` ergibt `place` `null`, beide Links ergeben dieselbe Form der GUID in Großbuchstaben, `U9` wird `U09`, `disciplines` `Einzel/Doppel/Mixed`. U19 und U22 ergibt `U19` und `O19`. U22 und O19 zusammen ergeben einmal `O19`. Nur O19 ist `in_scope` true, nur O35 `in_scope` false. Vorbelegung: DBV-Meisterschaft 1, `GRN` 2, `GRM` 4, DBV-Rangliste `null`.
  - Turnierliste: `U11/U13/U15` ergibt drei AK. `Jugend` ohne AK ist `in_scope` true mit Befund `missing_class`. `Erwachsene` ohne AK ergibt `O19` und ist `in_scope` true, `Para`, `Senioren` und `unklar` sind `in_scope` false. `Abgesagt` `ja` setzt `cancelled`. Eine unbekannte AK `U16` ergibt den Befund `bad_class`, die Zeile bleibt. Vorbelegung 5 bei nur `O19`, sonst `null`.
  - **Review Focus 3:** Eine Kaderliste als CSV ergibt `unknown_format`. `BVBB-Turnierliste-2` ergibt `unsupported_version`. Zwei Quellen in einer Datei ergeben `mixed_sources`, `Quelle` `DBV` ergibt `bad_source`. Fehlt `Beginn`, nennt `missing_columns` genau diese Spalte. Bytes einer ZIP-Datei (`PK\x03\x04…`) ergeben `not_csv`. Windows-1252 mit `ü` ergibt `not_utf8`. Leere Datei ergibt `empty`. `31.02.2027` und Ende vor Anfang überspringen nur diese Zeile mit Befund `bad_date`. Ein Link `javascript:alert(1)` wird `null` mit Befund `bad_url`.
  - **Review Focus 2:** gleicher Name, Termin zwei Wochen später: `match`. Gleiche Kennung, anderer Name: `match`. Ohne Kennung gespeichert, jetzt mit Kennung und gleichem Namen: `match`.
  - Dubletten nach S4: „YONEX Muster Cup U15 2027“ ohne Ort gegen „12. Int. Muster-Cup U15“ in Musterstadt, gleicher Termin: `suspect`. Termin um einen Tag anders: `new`. Beide Orte gefüllt und verschieden: `new`. Keine gemeinsame AK: `new`. Dieselbe Quelle, gleicher Termin, Veranstalter und AK-Menge, anderer Name: `suspect`.
  - Zwei Zeilen mit gleichem Schlüssel, gleichem Termin und ohne verschiedene Kennung in einer Datei: eine davon ist `duplicate_in_file`. Bei anderem Termin sind es zwei Turniere.
- [ ] **Step 3: Run** `php tests/run.php Calendar`. Erwartet: FAIL.
- [ ] **Step 4: Implement.** CSV mit `fgetcsv` auf einem Speicher-Stream und leerem Escape-Zeichen lesen. ZIP-Signatur und NUL-Bytes vor der Zeichensatzprüfung erkennen.
- [ ] **Step 5: Run** denselben Filter. Erwartet: PASS.
- [ ] **Step 6: Commit** `git commit -m "feat: calendar file formats and matching"`

### Task 3: Importschnittstelle

**Files:**
- Create: `src/Repo/CalendarRepo.php`, `src/Api/CalendarImportController.php`, `src/Api/CalendarController.php` (nur die Liste), `tests/CalendarImportApiTest.php`
- Modify: `public/index.php`

**Interfaces:**
- Consumes: Task 2, `AuditRepo`, `PlayerInput::EDGE_SPACE`.
- Produces:
  - `GET /api/calendar/sources` (`calendar.import` write): `{sources:[{key, last_import: null|{at, by, format, list_date, created, updated, unchanged, merged, skipped}}]}`. Immer enthalten: `dbv` und `bec`, dazu jede schon importierte Quelle.
  - `POST /api/calendar/import` (`calendar.import` write) mit `{content_base64, dry_run, decisions:[{line, action:"merge"|"new", event_id?}]}`. `dry_run` ist Pflicht. Höchstens 2 MB nach dem Dekodieren und 2000 Zeilen, sonst 413.
    - Antwort: `{format, source, list_date, source_is_new, items:[{line, title, start_date, end_date, place, classes, result:"new"|"updated"|"unchanged"|"suspect"|"skipped", event_id, changes:[{field, old, new, kept_manual:bool}], suspects:[{event_id, title, start_date, place}], reason}], missing:[{event_id, title, start_date}], issues, unknown_columns, counts}`.
    - Mit `dry_run:false` rechnet der Server alles neu und speichert in einer Transaktion. Fehlt zu einem `suspect` eine Entscheidung, ergibt das 409 `undecided` mit den Zeilen, und nichts wird gespeichert. Eine Entscheidung `merge` mit einer `event_id`, die nicht in `suspects` steht, ergibt 422.
    - Zeilen mit `in_scope` false sind `skipped` mit `reason` `out_of_scope`.
    - Dateifehler ergeben 422 `{error:"bad_file", reason, columns?}`.
  - `GET /api/calendar/events?year=JJJJ` (`calendar` read) in einfacher Form: `{years, events:[{id, title, place, country, start_date, end_date, entry_deadline, organizer, event_type, category, cancelled, tournament_url, announcement_url, sources, classes:[{ak, disciplines, priority}], priority}]}`. Task 7 ergänzt nur Felder.
  - `POST /api/calendar/events`, `PUT /api/calendar/events/{id}` (`calendar.import` write): Felder `title, place, postal_code, country, start_date, end_date, entry_deadline, category, tournament_url, announcement_url, cancelled, classes:[ak]` (mindestens eine AK beim Anlegen). Von Hand angelegt: `organizer` `BVBB` oder frei wählbar (Text 40), Quelle `manual`. Jedes per `PUT` geänderte Feld kommt in `manual_fields`.
  - `DELETE /api/calendar/events/{id}`: nur bei Quelle ausschließlich `manual`, ohne Vormerkungen und ohne Verknüpfung, sonst 409 `not_deletable`.
- Zusammenführen der Werte: je Feld der erste nicht leere Wert nach `rank()` der Quellen aus `values_json`, außer das Feld steht in `manual_fields`. AK: Vereinigung über die Quellen. Eine Abweichung `priority` je AK bleibt erhalten.
- Wird ein Turnier über die Kennung erkannt und heißt jetzt anders, wird `source_key` mit geändert. Wird eine Dublette innerhalb derselben Quelle zusammengeführt (Umbenennung), wird die vorhandene Quellenzeile geändert, keine zweite angelegt.
- Protokoll mit `object_type` `calendar_import` (`import`, Zusammenfassung nur Quelle und Zahlen) und `calendar_event` (`create`, `update` mit Feldnamen, `delete`).

- [ ] **Step 1: Write the failing tests:**
  - `trainer-leitung`: Probelauf von `dbv.csv` meldet 9 neu und 1 `out_of_scope` und speichert nichts. Übernehmen legt 9 an, mit Vorbelegung nach S5.
  - **Review Focus 1:** Priorität und eine Vormerkung setzen, dieselbe Datei noch einmal: 9 `unchanged`, nichts neu, Priorität und Vormerkung unverändert.
  - **Review Focus 2:** Datei mit neuem Termin und neuer Kennung: 1 `updated`, `changes` nennt `start_date`, `end_date`, `tournament_url`.
  - Priorität auf „offen“ zurückgesetzt, danach neuer Import: bleibt offen.
  - Ort von Hand geändert, Import mit anderem Ort: Wert bleibt, `kept_manual` true.
  - `turnierliste.csv`: Para ist `out_of_scope`. Das Turnier für Erwachsene bekommt O19 und Priorität 5. Von Hand auf 2 gesetzt, bleibt es nach neuem Import 2. Der Verdacht ohne Entscheidung ergibt 409. Mit `merge` hat das Turnier zwei Quellen, den Meldeschluss vom DBV und den DBV-Namen. Ein erneuter Import derselben Liste ist danach ohne Rückfrage `unchanged`. Dieselbe Rückfrage mit `new` legt ein eigenes Turnier an und fragt beim nächsten Import nicht wieder.
  - Eine Datei ohne ein vorher importiertes `GRM`-Turnier nennt es in `missing`, wenn die Datei andere `GRM`-Turniere desselben Jahres enthält, sonst nicht. Es bleibt gespeichert.
  - **Review Focus 3:** unbekanntes Format, ungültiges Base64 und eine Datei über 2 MB ergeben 422 beziehungsweise 413, nie 500.
  - `trainer`, `pruefer`, `kaderpflege` und `basis`: 403 bei Quellen, Import, Anlegen, Ändern und Löschen. `trainer`, `pruefer` und `kaderpflege` lesen die Liste (200), `basis` nicht (403). Feld `priority` im `PUT` ergibt 403 `fields:["priority"]`.
  - Von Hand angelegtes Turnier lässt sich löschen, ein importiertes nicht (409).
- [ ] **Step 2: Run** `php tests/run.php CalendarImport`. Erwartet: FAIL.
- [ ] **Step 3: Implement.** Dekodieren mit `base64_decode($s, true)`. Vor dem Speichern `calendar_imports` anlegen, damit `last_import_id` gesetzt werden kann.
- [ ] **Step 4: Run** `php tests/run.php`. Erwartet: alle grün.
- [ ] **Step 5: Commit** `git commit -m "feat: calendar import api"`

### Task 4: Oberfläche – Kachel und „Turniere importieren“, Auslieferung Teil A

**Files:**
- Create: `public/js/planning.js`, `public/js/planning-import.js`
- Modify: `public/js/home.js` (Kachel, Routen), `public/css/app.css`, `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`, `tools/dev-env/seed-preview.php`, `src/Version.php`, `tests/HealthTest.php`, `README.md`, `docs/STATUS.md`

**Interfaces – Produces:**
- Kachel „Turnierplanung“, aktiv mit `calendar` read. Route `#/planung` führt mit `calendar.import` write und leerem Kalender zu `#/planung/import`, sonst zu `#/planung/turniere`.
- `renderPlanning(root, sess, sub)` zeichnet die zwei Unterpunkte und ruft die Ansicht auf. Ohne `calendar.import` write fehlt „Turniere importieren“. Bis Teil B zeigt „Turnierplan“ eine einfache Tabelle: Termin, Name, Ort, AK, Meldeschluss.
- Importseite: ein Feld zum Hochladen, darüber die Anleitung für DBV und für die Turnierliste nach S2 mit dem jeweils letzten Import. Nach dem Hochladen steht dort zum Beispiel „Erkannt: BVBB-Turnierliste-1, Quelle BEC, Stand 27.12.2026“. Darunter die Vorschau mit Zahlen und Filter „nur neue“, „nur geänderte“, „nur zu prüfende“, „nicht für die Turnierplanung“. Jede mögliche Dublette zeigt beide Turniere nebeneinander mit zwei Schaltflächen. „Übernehmen“ ist gesperrt, solange eine Entscheidung fehlt, und nennt die Zahl der offenen.
- Texte zu `bad_file`: „Die Datei ist leer.“ · „Das ist keine CSV-Datei.“ · „Die Datei hat einen anderen Zeichensatz. Bitte unverändert hochladen, nicht vorher in Excel speichern.“ · „Diese Datei ist weder ein DBV-Export noch eine BVBB-Turnierliste.“ · „Dieses Format kennt die App noch nicht: …“ · „Es fehlen die Spalten: …“ · „Die Datei enthält mehrere Quellen.“
- „Turnier von Hand anlegen“ als Dialog. Turniere ohne AK stehen oben in einer eigenen Liste „Altersklasse fehlt“ mit Bearbeiten.

- [ ] **Step 1: Write the failing smoke checks:** Als `trainer-leitung` Kachel öffnen, `dbv.csv` hochladen, „Erkannt: DBV-Export“, Vorschau zeigt 9 neu, übernehmen, die Tabelle zeigt 9. `turnierliste.csv` im selben Feld: „Übernehmen“ gesperrt, nach „ist dasselbe Turnier“ frei. Eine fremde CSV zeigt die Meldung zum unbekannten Format. Jugendturnier ohne AK bekommt U15 und verschwindet aus „Altersklasse fehlt“. `trainer` und `pruefer` sehen nur „Turnierplan“. `basis` sieht die Kachel gesperrt.
- [ ] **Step 2: Run** den Rauchtest. Erwartet: FAIL.
- [ ] **Step 3: Implement.** Datei mit `FileReader` als Data-URL lesen und den Base64-Teil senden, die App dekodiert nichts im Browser.
- [ ] **Step 4: Run** Rauchtest in Chromium, Firefox und WebKit und `php tests/run.php`. Erwartet: grün.
- [ ] **Step 5: Auslieferung:** Seed mit den erfundenen Turnieren, Version erhöhen, `README.md` (Abschnitt „Turniere importieren“ mit beiden Wegen aus S2), `docs/STATUS.md`. Paket mit `tools/package.php` bauen und nach `README.md`, „Version lokal abnehmen“, in der Apache-Vorschau bereitstellen.
- [ ] **Step 6: Commit** `git commit -m "feat: tournament calendar import ui"`
- [ ] **Step 7: Abnahme durch Torsten lokal in der Apache-Vorschau mit den echten Dateien vom 27.12.2026:**
  - DBV-Export (`beispieldaten/turnierkalender/`): 41 Zeilen, 41 neu, darunter 5 reine O19-Turniere, nichts übersprungen. 34 haben einen Ort, 34 einen Meldeschluss und 16 eine turnier.de-Kennung. Vorbelegt sind 2 Turniere mit 1, 2 mit 2 und 19 mit 4, 18 sind offen.
  - `turnierliste_BEC_2027_2026-12-27.csv`: 131 Zeilen, 111 neu: 64 für die Jugend, davon 8 mit „Altersklasse fehlt“, und 47 für O19 mit Priorität 5. 20 übersprungen (10 Senioren, 8 Para, 2 unklar). Gegen diesen DBV-Export gibt es keine Rückfrage zu Dubletten. German Junior und Refrath Cup fehlen in ihm. Enthält ein neuer DBV-Export die internationalen Turniere, muss die App nach beiden fragen.
  - Ein zweiter DBV-Export mit den BVBB-Turnieren (großer Turnierkalender): Kürzel des Veranstalters notieren und in S2 nachtragen.

Task 5 (Hilfsprogramm zum Auslesen) ist zurückgestellt und bewusst nicht beschrieben. Die Nummern der übrigen Tasks bleiben.

## Teil B: Turnierplan

### Task 6: Passende Altersklassen berechnen

**Files:** Create: `src/Domain/SeasonAge.php`, `tests/SeasonAgeTest.php`

**Interfaces:**
- Consumes: `AgeClass` (Signatur aus Task 0).
- Produces:
  - `SeasonAge::classes(?int $birthYear, int $year): array{own: list<string>, up: list<string>}`
  - `SeasonAge::fit(array $classes, list<string> $eventAks): 'own'|'up'|null` (`own` gewinnt)
- Regel: `own` ist die AK aus `AgeClass`, auch O19, und nur ohne brauchbaren Jahrgang leer. `up` ist die nächsthöhere AK, wenn der Athlet im Folgejahr in ihr wäre (letztes Jahr), sonst leer. Aus dem letzten Jahr U19 wird so `O19`. Bei O19 und ohne Jahrgang ist `up` leer.

- [ ] **Step 1: Write the failing tests** (Jahr 2027, **Review Focus 4**): 2015 ergibt `own ['U13']`, `up ['U15']`. 2016 ergibt `own ['U13']`, `up []`. 2011 ergibt `own ['U17']`, `up ['U19']`. 2010 ergibt `own ['U19']`, `up []`. 2009 ergibt `own ['U19']`, `up ['O19']`. 2008 und 1995 ergeben `own ['O19']`, `up []`. Ohne Jahrgang sind `own` und `up` leer, `fit` ergibt dann immer `null`. `fit` für 2015: `['U13','U15']` ergibt `own`, `['U15']` ergibt `up`, `['U17']` ergibt `null`. `fit` für 2009: `['O19']` ergibt `up`, `['U19','O19']` ergibt `own`. `fit` für 2008: `['O19']` ergibt `own`, `['U19']` ergibt `null`.
- [ ] **Step 2: Run** `php tests/run.php SeasonAge`, erwartet: FAIL. **Step 3: Implement.** **Step 4: Run**, erwartet: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat: season age classes including last year rule"`

### Task 7: Schnittstelle für Plan, Prioritäten und Vormerkungen

**Files:**
- Create: `tests/CalendarApiTest.php`
- Modify: `src/Api/CalendarController.php`, `src/Repo/CalendarRepo.php`, `public/index.php`

**Interfaces – Produces:**
- `GET /api/calendar/events?year=JJJJ&ak=U13,U15` (`calendar` read): `{years:[…], roster_counts:{ak: n}, events:[{id, title, place, country, start_date, end_date, entry_deadline, organizer, event_type, category, cancelled, tournament_url, announcement_url, sources:[key], classes:[{ak, disciplines, priority}], priority, priority_by_name, priority_at, fit_own, fit_up, nominated, clashes:[event_id], tournament_id_visible:null|int, linked:bool}]}`.
  - `year` nach `start_date`. Ohne `year`: das laufende Jahr, ab Oktober das folgende, wenn es dort Turniere gibt.
  - `ak` begrenzt Turniere und Zählung auf diese AK. `fit_own` und `fit_up` zählen jeden Spieler einmal. `roster_counts` zählt je AK die aktiven Spieler, auch bei O19.
  - Wirksame Priorität einer AK = Abweichung, sonst Priorität des Turniers. `clashes`: überschneidende Termine, gemeinsame AK, in beiden wirksame Priorität 1 oder 2.
  - `linked` ist für alle sichtbar, `tournament_id_visible` nur, wenn die Person das Turnier nach `TournamentAccess::visible` sehen darf.
- `PUT /api/calendar/events/{id}/priority` (`calendar.priority` write) mit `{priority: 1..5|null}` oder `{ak, priority: 1..5|null}`. `null` heißt offen beziehungsweise keine Abweichung. Antwort: das Turnier wie in der Liste.
- `GET /api/calendar/events/{id}/athletes` (`calendar.nominations` read): `{own:[…], up:[…], exceptions:[…], others:[…]}`, je Spieler `player_id, last_name, first_name, club_short, gender, birth_year, ak, roster_status, nominated, other_events:[{id, title}]` (zeitgleiche Vormerkungen). `exceptions` sind Vorgemerkte, die weder `own` noch `up` sind, `others` alle übrigen Aktiven.
- `PUT` und `DELETE /api/calendar/events/{id}/nominations/{player_id}` (`calendar.nominations` write): idempotent. Passiver Spieler 422, verknüpftes Turnier 409 `linked`.
- `GET /api/calendar/athletes?year=JJJJ` (`calendar.nominations` read): je aktivem Spieler Stammfelder, `up_class`, `matching:[event_id]` (wirksame Priorität 1 oder 2 in der eigenen AK), `nominated:[event_id]`. Sortiert nach Zahl der Vormerkungen, dann `matching`, dann AK.
- Protokoll `calendar_event`: `priority`, `nomination_add`, `nomination_remove`, ohne Namen.

- [ ] **Step 1: Write the failing tests:**
  - Erfundene Spieler der Jahrgänge 2014, 2015 (Sparringkader), 2016, ein passiver 2015, einer ohne Jahrgang (in der Datenbank mit `list_ak` U13, das nicht zählen darf), einer 2009, einer 2010, einer 2006. Turnier U13/U15: `fit_own` 3, `fit_up` 0. Der Spieler ohne Jahrgang steht in `others` und lässt sich als Ausnahme vormerken. Mit `ak=U15`: `fit_own` 1 (2014), `fit_up` 1 (2015). Turnier nur O19: `fit_own` 1 (2006), `fit_up` 1 (2009). Der Spieler 2010 lässt sich dort als Ausnahme vormerken, der Spieler 2006 beim Turnier U13/U15 ebenso. Vormerken des passiven Spielers ergibt 422.
  - Priorität: `trainer-leitung` setzt 2, `pruefer` ändert auf 1, `priority_by_name` ist der Prüfer. `null` ergibt offen. 0, 6 und `"1"` ergeben 422. Abweichung für eine AK, die das Turnier nicht hat, ergibt 422 `ak`. `trainer` und `kaderpflege` bekommen 403. `trainer` und `trainer-leitung` können vormerken, `pruefer` nicht (403).
  - `clashes` erscheint bei zwei zeitgleichen U13-Turnieren mit 1 und 2 und verschwindet, wenn eine Abweichung U13 auf 4 setzt.
  - Vormerken: Spieler 2017 als Ausnahme erscheint in `exceptions`, `fit_own` bleibt gleich. Zweimal vormerken bleibt ein Eintrag. `other_events` nennt das zeitgleiche Turnier.
  - **Review Focus 5:** Als `kaderpflege` enthält die Antwort von `GET /events` keinen Spielernamen, `…/athletes` ergibt 403. In keiner Antwort stehen `email1`, `birth_date` oder `sportmed_note`.
  - **Review Focus 4:** Turnier vom 30.12.2027 bis 02.01.2028 steht unter 2027 und zählt mit 2027.
- [ ] **Step 2: Run** `php tests/run.php CalendarApi`. Erwartet: FAIL.
- [ ] **Step 3: Implement.** Spieler einmal je Anfrage laden und in PHP zählen, keine Abfrage je Turnier.
- [ ] **Step 4: Run** `php tests/run.php`. Erwartet: alle grün.
- [ ] **Step 5: Commit** `git commit -m "feat: calendar planning api"`

### Task 8: Oberfläche – Ansicht „Turniere“

**Files:** Create: `public/js/planning-list.js`. Modify: `public/js/planning.js`, `public/css/app.css`, `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`

**Interfaces – Produces:** `renderPlanList(box, sess)` für `#/planung/turniere`, Aufbau wie im Prototyp:
- Jahreswahl und **Jahresleiste**: ein Kästchen je Turnier in seiner Woche, Farbe nach Priorität, übereinander bei gleicher Woche. Klick springt zum Turnier. Für Vorleseprogramme verborgen, weil die Liste dasselbe enthält.
- Filter: AK mit Zahl im Kader, Priorität (offen, 1 bis 5) mit Zahl der Turniere, **Veranstalter mit Häkchen, mehrere zugleich** (zum Beispiel DBV und Gruppe Nord) **[Du]**, je mit Zahl der Turniere, ohne Häkchen gilt „Alle“, Suche in Name und Ort, Sortierung (Termin, Meldeschluss, Zahl der Athleten). Voreinstellung: alles außer 5. Filter merkt sich der Browser, Zugriff auf `localStorage` nur mit `try/catch`.
- Je Turnier: Termin, Name, Ort, Veranstalter, AK, Meldeschluss (ab 21 Tagen vorher hervorgehoben mit „noch n Tage“, danach „vorbei“), abgesagt, passende Athleten „8 +5“, Zahl der Vorgemerkten, Überschneidung, Prioritätsknöpfe 1 bis 5. Ein zweiter Klick auf dieselbe Zahl setzt auf offen. „zuletzt geändert von …“ als Hinweis am Knopf.
- Ist das Turnier nach dem Bewerten ausgefiltert, erscheint eine Meldung mit „Rückgängig“.
- Aufgeklappt (mit `calendar.nominations` read): Athleten je AK mit Häkchen, „letztes Jahr der AK“, „Ausnahme hinzufügen“ mit Suche, Abweichung der Priorität je AK, Links.
- Kein Bearbeiten ohne das jeweilige Schreibrecht.

- [ ] **Step 1: Write the failing smoke checks:** Als `trainer-leitung`: Filter U13 ändert die Zahl der Athleten. Häkchen bei DBV und Gruppe Nord zeigt genau die Turniere beider zusammen, „Alle“ entfernt die Häkchen, die Auswahl ist nach Neuladen noch da. Priorität 5 blendet das Turnier in Liste und Leiste aus, „Rückgängig“ holt es zurück, ebenso der Filter „5 ausgeblendet“. Athlet vormerken zeigt „1 vorgemerkt“, nach Neuladen noch da. Zeitgleiches Turnier zeigt den Hinweis am Namen. Ausnahme hinzufügen ändert „8 +5“ nicht. `trainer` kann vormerken, die Prioritätsknöpfe sind gesperrt. `pruefer` kann bewerten, die Häkchen sind gesperrt. `kaderpflege` sieht Zahlen, aber kein Aufklappen. Bei 768 px und 390 px läuft nichts über den Rand.
- [ ] **Step 2: Run**, erwartet: FAIL. **Step 3: Implement.** **Step 4: Run** in drei Browsern, erwartet: grün, Checkliste ergänzen.
- [ ] **Step 5: Commit** `git commit -m "feat: tournament plan list"`

### Task 9: Übergabe an die Turnierabrechnung und Einladungstext

**Files:**
- Create: `public/js/invite.js`, `tests/CalendarHandoverTest.php`
- Modify: `src/Api/CalendarController.php`, `src/Repo/CalendarRepo.php`, `src/Repo/TournamentRepo.php` (nur falls eine gemeinsame Methode zum Anlegen fehlt), `public/js/planning-list.js`, `tools/ui-smoke/smoke.py`

**Interfaces – Produces:**
- `POST /api/calendar/events/{id}/tournament` mit `{title, place, start_date, end_date, base_fee_cents, account?}` ergibt 201 `{tournament_id, added:n, skipped:[{player_id, name, reason}]}`.
  - Verlangt `calendar` read und `TournamentAccess::canCreate()`. Ohne Eintrag in der Betreuerliste gilt 403 `no_coach_link` wie in Plan 2a.
  - Prüfung, Sätze und Betreuer wie bei `POST /api/tournaments`. Athleten mit `Fee::defaultCase`. Ist der Betrag nicht berechenbar (Gast ohne Satz), wird der Athlet nicht übernommen und mit `reason` `needs_override` genannt.
  - Alles in einer Transaktion. Schon verknüpft ergibt 409 `linked`, auch bei zwei gleichzeitigen Anfragen (Zeile mit `SELECT … FOR UPDATE` sperren).
- `inviteText(event, today: Date): string` und `inviteDeadline(event, today): Date | null` in `invite.js` (ohne DOM). Aufbau wie im Prototyp: Anrede, Turniername, Termin mit Wochentagen, Ort oder „steht noch nicht fest“, AK, Links, Frist, „Treffpunkt, Unterkunft und Eigenanteil teilen wir euch noch mit.“ Frist = Meldeschluss minus 7 Tage. Liegt sie nicht in der Zukunft: „so schnell wie möglich“.
- Text im Feld bearbeitbar, nicht gespeichert. „Text kopieren“ und „Namen kopieren“ getrennt. Im Text stehen nie Namen.

- [ ] **Step 1: Write the failing tests:** Drei Vorgemerkte, einer ohne Verein: 201, `added` 2, `skipped` 1 mit `needs_override`. Das Turnier hat Status `planning`, den Trainer als Betreuer und die Beträge aus dem Eigenanteil. Zweiter Aufruf 409. Vormerken danach 409. Löschen des Turniers gibt den Plan frei, die Vormerkungen sind noch da. Leerer Ort ergibt 422 `place`. `pruefer` 403. Ein anderer Trainer sieht `linked` true und `tournament_id_visible` `null`.
- [ ] **Step 2: Write the failing smoke checks:** Übergabedialog ist mit Name, Ort und Termin gefüllt, danach führt der Link in das Turnier. `inviteDeadline` für Meldeschluss 19.01.2027 am 27.12.2026 ist der 12.01.2027, am 15.01.2027 lautet der Text „so schnell wie möglich“. Der Text enthält keinen vorgemerkten Namen.
- [ ] **Step 3: Run** beide, erwartet: FAIL. **Step 4: Implement.** **Step 5: Run**, erwartet: alle grün.
- [ ] **Step 6: Commit** `git commit -m "feat: hand over planned tournaments and invitation text"`

### Task 10: Ansichten „Athleten“ und „Plan für Eltern“

**Files:**
- Create: `public/js/planning-athletes.js`, `public/js/planning-print.js`
- Modify: `public/js/planning.js`, `public/js/home.js` (Route), `public/css/print.css` (aus 2b, sonst anlegen), `tools/ui-smoke/smoke.py`, `tests/ui-checklist.md`

**Interfaces – Produces:**
- `#/planung/athleten` (`calendar.nominations` read): Liste aus `GET /api/calendar/athletes`, Filter AK und Name. Wer noch nirgends vorgemerkt ist, steht oben. Farbfelder für passende Turniere, darunter die Vormerkungen als Text.
- `#/planung/druck` allgemein, `#/planung/druck/{player_id}` persönlich (nur mit `calendar.nominations` read). Inhalt nach S9: Titel „Turnierplan JJJJ“, AK oder Name, Stand, je Turnier Termin, Name, Ort, Meldeschluss. Abgesagte Turniere fehlen.
- `document.title` = `Turnierplan_JJJJ` beziehungsweise `Turnierplan_JJJJ_Nachname_Vorname`, danach wiederherstellen.

- [ ] **Step 1: Write the failing smoke checks (Review Focus 5):** Der allgemeine Plan enthält keinen Nachnamen aus dem Seed und nicht das Wort „Prio“. Der persönliche enthält genau einen Namen und nur seine Turniere. Beide zeigen Stand und den Hinweis aus S9. Im Druckmedium sind alle Bedienelemente unsichtbar. Als `kaderpflege` ist der persönliche Plan gesperrt. Ein Athlet ohne Vormerkung zeigt „Noch für kein Turnier vorgemerkt.“
- [ ] **Step 2: Run**, erwartet: FAIL. **Step 3: Implement.** **Step 4: Run** in drei Browsern, erwartet: grün. Checkliste: einmal in Firefox und in Safari auf dem iPad als PDF speichern.
- [ ] **Step 5: Commit** `git commit -m "feat: athletes overview and printable season plan"`

### Task 11: Vorschau-Daten und Auslieferung Teil B

**Files:** Modify: `tools/dev-env/seed-preview.php`, `src/Version.php`, `tests/HealthTest.php`, `README.md`, `docs/STATUS.md`

- [ ] **Step 1:** Seed: erfundene Prioritäten, eine Abweichung je AK, Vormerkungen mit einer Überschneidung und einer Ausnahme, ein schon übernommenes Turnier.
- [ ] **Step 2:** Version erhöhen, `HealthTest` anpassen, `php tests/run.php` und Rauchtest. Erwartet: alles grün.
- [ ] **Step 3:** `README.md` (Abschnitt „Turniere planen und bewerten“ mit Rechten nach S10), `docs/STATUS.md` (Task-Tabelle, Entscheidungen dieses Plans).
- [ ] **Step 4: Commit** `git commit -m "chore: release tournament planning"`
- [ ] **Step 5: Abnahme durch Torsten lokal in der Apache-Vorschau:** Mit den echten Turnieren und erfundenen Athleten ein Jahr bewerten, ein Turnier bis in die Abrechnung bringen, beide Pläne als PDF speichern, danach die DBV-Datei neu importieren und prüfen, dass nichts verloren geht.

---

## Neue Quelle später hinzufügen

1. In `docs/turnierliste-format.md` Kürzel und Anleitung zum Auslesen ergänzen (Projektfassung `claude/turnierliste-format.md`).
2. Liste im Format `BVBB-Turnierliste-1` erstellen und hochladen.

An der App ändert sich nichts. Nur eine Webseite mit einem eigenen, brauchbaren Export bekäme wie der DBV eine eigene Klasse mit `CalendarFormat`.

## Antworten von Torsten (27.12.2026)

| Nr. | Thema | Antwort | Umgesetzt in |
| --- | --- | --- | --- |
| 1 | Badminton Europe | Claude erstellt die Liste im Chat, ein- bis zweimal im Jahr, höchstens einmal im Quartal. Festes, wiedererkennbares Format. Auslesen ist nach Torstens Einschätzung erlaubt, Erlaubnis und Hilfsprogramm später | S2, S3, `docs/turnierliste-format.md` |
| 2 | Prioritäten | drei Vizepräsidenten, drei festangestellte Trainer, eventuell Honorartrainer, dazu Vizepräsident Finanzen. Nachtrag: zwei Stufen, Trainer und verantwortlicher Trainer | S5, S10 |
| 3 | Import | höheres Recht über Rollen, jetzt bei der Stufe verantwortlicher Trainer | S10, Task 1 |
| 4 | Zählung | alle aktiven Spieler, auch Sparringkader, zuerst nur bis U19. Nachtrag: O19-Turniere gehören hinein, und wer schon O19 ist, aber noch im Kader, erscheint überall | S1, S2, S5, S6 |
| 5 | Vorbelegung | passt. Veranstalter müssen mehrfach auswählbar sein | S5, Task 8 |
| 6 | BVBB-Turniere | sollen hinein, über den DBV-Export | S2, Task 4 |
| 7 | Zeitpunkt | bleibt nach Stufe 2c. Nachtrag: Stufe 2c ist zurückgestellt, die Turnierplanung kommt davor | Reihenfolge |

## Meine Auslegung, bitte prüfen

1. Der verantwortliche Trainer darf zusätzlich importieren, Turniere von Hand anlegen und Prioritäten setzen. Der Trainer sieht alles und merkt Athleten vor.
2. Die 47 O19-Turniere von Badminton Europe werden übernommen, beginnen aber ausgeblendet (Priorität 5).

## Geändert beim Ablegen im Repository (27.12.2026)

Mit Torsten abgesprochen. Die Projektfassung `claude/umsetzungsplan-turnierplanung.md` ist entsprechend nachzuziehen.

1. **Ohne Jahrgang bleibt die AK leer** (vorher: AK aus der Liste), wie seit „Kaderliste rund machen“ in der ganzen App. Betrifft S6, Task 6 und Task 7.
2. **Abnahme lokal** in der Apache-Vorschau statt auf dem Test-Webspace. Betrifft Reihenfolge, Task 4 und Task 11.
3. **Reihenfolge:** Stufe 2c ist zurückgestellt, dieser Plan kommt davor.
4. **Prototyp mit echten, öffentlichen Turnierdaten** ist im Repository erlaubt.
5. **Rechte bestätigt:** Importieren dürfen nur Administrator und verantwortlicher Trainer. Prioritäten setzen dürfen zusätzlich die Prüfer.
6. **Gleicher Name, anderer Termin** in einer Datei sind zwei Turniere, auch ohne Kennung (Torsten, beim Bau von Task 2). Vorher galt die zweite Zeile als doppelt. Betrifft Task 2.

Beim Abgleich mit dem Code berichtigt: Der Name der Rolle steht in `public/js/login.js`, nicht in `admin.js`. Der Schutz in `tools/git-hooks/pre-commit` braucht eine Ausnahme für die zwei erfundenen CSV-Dateien aus Task 2.
