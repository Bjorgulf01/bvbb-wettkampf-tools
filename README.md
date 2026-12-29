# BVBB Wettkampf-Tools

Webanwendung des Badminton-Verbands Berlin-Brandenburg für die zentrale Kaderliste (Etappe 1), später Turnierabrechnung. PHP 8.4 ohne Framework, MariaDB, Oberfläche als statisches HTML und JavaScript. Entwurf und Plan: `docs/`. Stand der Arbeit: `docs/STATUS.md`.

## Aufbau auf dem Webspace

Der Webspace hat kein SSH. Hochgeladen wird per SFTP, die Datenbank wird per phpMyAdmin eingerichtet.

**Etappe 1 läuft nur auf dem Test-Webspace (`env` = `staging`) mit der Testanmeldung.** Die echte Anmeldung ist vertagt. Mit `production` gibt es deshalb noch keine Möglichkeit, sich anzumelden.

```
<Startordner des Webspace>/
├── webseiten/          öffentliches Verzeichnis: Inhalt von public/ aus dem Repository
│   ├── .htaccess       (versteckte Datei: Weiterleitung /api/, Sicherheits-Kopfzeilen, Sperren)
│   ├── .user.ini       (versteckte Datei: keine Fehlertexte im Browser)
│   ├── index.html
│   ├── index.php
│   ├── css/  js/  vendor/
└── bvbb-app/           Programmordner, NICHT öffentlich
    ├── .htaccess       (versteckte Datei, aus dem Hauptordner des Repositorys: sperrt alles)
    ├── config.php      (aus config.example.php, mit Zugangsdaten, nie ins Repository)
    ├── sessions/       (leerer Ordner, beschreibbar)
    ├── bin/
    ├── migrations/
    └── src/
```

- `webseiten/index.php` findet `bvbb-app/` neben dem öffentlichen Verzeichnis von selbst.
- **Versteckte Dateien:** SFTP-Programme blenden Dateien mit Punkt am Anfang oft aus. Die Anzeige versteckter Dateien einschalten und prüfen, dass `webseiten/.htaccess`, `webseiten/.user.ini` und `bvbb-app/.htaccess` auf dem Server liegen. Ohne `webseiten/.htaccess` gibt es keine Schnittstelle, keine Sicherheits-Kopfzeilen und keine Sperre versteckter Dateien. Änderungen an `.user.ini` wirken erst nach bis zu 5 Minuten.
- **Annahme:** `webseiten/` ist das Wurzelverzeichnis der Domain (Adressen wie `https://…/api/health`). In einem Unterordner der Domain funktioniert die Schnittstelle nicht.
- Hochgeladen wird nur das Paket aus `php tools/package.php` (Abschnitt „Paket bauen“). Es enthält nie `config.php`, `sessions/`, `.htpasswd`, `tests/`, `tools/`, `docs/` oder `.git/`.

## Paket bauen

```
docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/package.php
```

- Läuft nur auf `main` ohne offene Änderungen, sonst Abbruch mit Meldung. So passt das Paket immer zu einem Commit.
- Ergebnis: `dist/bvbb-wettkampf-<Version>/` und daneben `dist/bvbb-wettkampf-<Version>.zip` mit `webseiten/`, `bvbb-app/` und `HOCHLADEN.txt` (Version, Commit, Datum, Migrationen, Dateiliste). Die Version steht in `src/Version.php`. Ein älteres Paket derselben Version in `dist/` wird vorher gelöscht.
- Die beiden Ordner kommen auf die gleichnamigen Ordner im Webspace. `bvbb-app/config.php` und `bvbb-app/sessions/` bleiben auf dem Server und werden nie überschrieben, weil sie nie im Paket sind. `bvbb-app/config.example.php` ist nur eine Vorlage ohne Zugangsdaten.
- Liegt `config.php`, `.htpasswd` oder ein Ordner `sessions` in einer Quelle (zum Beispiel `public/`), bricht der Bau ab. Ebenso bei jeder von Git ignorierten Datei in einer Quelle (zum Beispiel `.env` oder eine echte Mitgliederliste), weil `git status` sie nicht anzeigt.
- **Hochladen löscht keine alten Dateien.** Die Dateiliste in `HOCHLADEN.txt` zeigt, was dazugehört. Dateien auf dem Server, die dort nicht stehen, werden nicht mehr gebraucht.

## Erstes Einrichten

1. **Datenbank anlegen** im Kundenmenü des Hosters (MariaDB 10.11, Zeichensatz utf8mb4). Name, Benutzer, Passwort und Host notieren.
2. **Migrationen einspielen**: in phpMyAdmin die Datenbank wählen, „Importieren“, nacheinander `migrations/001_core.sql`, `migrations/002_seed_roles.sql` und `migrations/003_birth_year_from_date.sql`, in der Reihenfolge der Nummern. Jede Datei trägt sich am Ende selbst in die Tabelle `schema_migrations` ein. Danach müssen dort alle drei Dateinamen stehen. Ein versehentlicher zweiter Import derselben Datei bricht mit einem Fehler (doppelter Eintrag) ab und ändert nichts.
   - phpMyAdmin führt jede Anweisung einzeln aus, nicht als Ganzes. Bricht der Import von `002_seed_roles.sql` mittendrin ab (zum Beispiel Verbindung weg), im Reiter „SQL“ `DELETE FROM role_permissions; DELETE FROM roles;` ausführen (nur beim ersten Einrichten, solange es noch keine Benutzer gibt) und die Datei neu importieren. Bricht `001_core.sql` ab, die Datei einfach noch einmal importieren.
3. **Konfiguration**: `config.example.php` lokal nach `config.php` kopieren und ausfüllen:
   - `env`: `staging` auf dem Test-Webspace, `production` im Echtbetrieb.
   - `db`: Zugangsdaten aus Schritt 1.
   - `test_auth`: `true` nur auf dem Test-Webspace. Mit `production` und `true` startet der Server nicht (Antwort 500).
   - `first_admin_subject`: Kennung der Person, die bei ihrer **ersten** Anmeldung die Rolle admin bekommt. Auf dem Test-Webspace zum Beispiel `test:kaderpflege` (Testpersonen: `test:` plus Schlüssel). Hat sich die Person schon einmal angemeldet, wirkt der Eintrag nicht mehr; dann die Rolle in der Verwaltung vergeben.
   - `session_max_age`: Dauer einer Sitzung in Sekunden (Standard 8 Stunden).
   - `session_save_path`: eigener Ordner für Sitzungsdateien (Vorgabe `bvbb-app/sessions`).
4. **Hochladen** per SFTP: Paket bauen (Abschnitt „Paket bauen“), `webseiten/` und `bvbb-app/` aus dem Paket hochladen, `config.php` nach `bvbb-app/` legen. Den Ordner `bvbb-app/sessions/` anlegen.
5. **Prüfen** (Abschnitt „Prüfen nach dem Hochladen“).

## Aktualisieren

1. Neue Migrationsdateien (höhere Nummer als in `schema_migrations`) per phpMyAdmin importieren, in der Reihenfolge der Nummern. Zuerst, weil Migrationen das Schema nur erweitern und der alte Code damit weiterläuft.
2. Paket bauen und `webseiten/` und `bvbb-app/` aus dem Paket auf die gleichnamigen Ordner hochladen. `bvbb-app/src/` dabei vollständig ersetzen (alten Ordner vorher löschen), damit keine alten Dateien liegen bleiben. `config.php` und `sessions/` bleiben. **Nicht den ganzen Ordner `bvbb-app/` ersetzen** (sonst fehlen auch `config.php`, dann Status 500, und `sessions/`): Fehlt danach `bvbb-app/sessions/`, meldet `/api/health` `{"ok":false}`. Dann den leeren Ordner neu anlegen (Rechte 755, notfalls 775).
3. `GET /api/health` aufrufen.

**Von 1.0.0 auf 1.1.0:** neu ist `migrations/003_birth_year_from_date.sql`. Sie ändert kein Schema, sondern setzt bei jedem Spieler mit Geburtstag den Jahrgang auf das Jahr des Geburtstags (ohne Eintrag im Änderungsprotokoll). Danach steht `003_birth_year_from_date.sql` in `schema_migrations`. Sie läuft auch mit dem alten Code und kann deshalb wie üblich zuerst eingespielt werden. Zwischen dem Import der Migration und dem Hochladen niemanden Spieler bearbeiten lassen: 1.0.0 könnte sonst noch einen abweichenden Jahrgang speichern. Ist das doch passiert, das `UPDATE` aus der Datei nach dem Hochladen im Reiter „SQL“ noch einmal ausführen (ohne die letzte Zeile mit `schema_migrations`); es ändert nur abweichende Zeilen. `/api/health` meldet danach `"version":"1.1.0"`.

**Von 1.1.0 auf 1.2.0:** keine neue Migration. Neu ist der Vereinsimport aus nuLiga (Abschnitt „Vereine aus nuLiga importieren“). `/api/health` meldet danach `"version":"1.2.0"`.

**Von 1.2.0 auf 1.3.0:** zuerst `migrations/004_tournaments.sql`, dann `migrations/005_seed_tournaments.sql` importieren. 004 legt die Tabellen für Betreuer, Sätze, Listen, Turniere, Athleten und Ausgaben an und ergänzt bei den Spielern die Spalte `nuliga_id`. 005 trägt die Rechte, die Sätze (Geschwisterkind 75 %, Absage 50 %, anderer Landesverband leer) und die Listen der Kostenpunkte und Konten ein. Neu ist die Planung von Turnieren (Abschnitt „Turniere planen“). `/api/health` meldet danach `"version":"1.3.0"`. Danach in der Verwaltung den Satz für „anderer Landesverband“ eintragen.

**Von 1.3.0 auf 1.4.0:** zuerst `migrations/006_tournament_incomes.sql` importieren. Sie legt die Tabelle für sonstige Einnahmen eines Turniers an. Neu ist die Abrechnung von Turnieren (Abschnitt „Turniere abrechnen“). `/api/health` meldet danach `"version":"1.4.0"`.

**Von 1.4.0 auf 1.5.0:** keine neue Migration. Neu ist die Oberfläche der Kaderliste: Reiter für Ansichten, Klick-Filter für AK und Kaderstatus und eine Seitenleiste zum Lesen und Bearbeiten statt des Dialogs (neue Datei `webseiten/js/roster-panel.js`). `/api/health` meldet danach `"version":"1.5.0"`.

**Von 1.5.0 auf 1.6.0:** zuerst `migrations/007_calendar.sql`, dann `migrations/008_seed_calendar.sql` importieren. 007 legt die Tabellen für den Turnierkalender an, 008 die Rolle „Verantwortlicher Trainer“ und die Rechte. Neu ist die Kachel „Turnierplanung“ (Abschnitt „Turniere importieren“). Danach in der Verwaltung den verantwortlichen Trainern die neue Rolle geben. `/api/health` meldet danach `"version":"1.6.0"`.

**Von 1.6.0 auf 1.7.0:** keine neue Migration. Neu ist der Turnierplan mit Prioritäten, Vormerkungen, Übergabe an die Turnierabrechnung, Einladungstext und Plan für Eltern (Abschnitt „Turniere planen und bewerten“). `/api/health` meldet danach `"version":"1.7.0"`.

**Von 1.7.0 auf 1.8.0:** zuerst `migrations/009_school_letters.sql` importieren. Sie legt das Recht für die Schulbefreiungen an, zunächst nur für `admin`. Neu ist die Seite „Schulbefreiungen“ im Turnierplan (Abschnitt „Turniere planen und bewerten“). `/api/health` meldet danach `"version":"1.8.0"`.

**Von 1.8.0 auf 1.9.0:** zuerst `migrations/010_tournament_flow.sql`, dann `migrations/011_seed_tournament_flow.sql`, dann `migrations/012_frozen_club.sql` importieren. 010 legt Bestätigungen, eingefrorene Daten und Exporte an, 011 die Rechte zum Prüfen und Exportieren für `admin` und `reviewer`, 012 merkt sich beim Einfrieren den Verein. Neu ist der Ablauf eines Turniers vom Bestätigen bis „Geprüft“ mit der Liste für netXP (Abschnitt „Turnier abrechnen und prüfen“). **Achtung:** Alle vergangenen Turniere springen beim ersten Öffnen von „Planung“ auf „In Abrechnung“ und lassen sich dann nicht mehr löschen. Vereine ohne Vereinsnummer vorher ergänzen, sonst geht die Liste für netXP nicht. `/api/health` meldet danach `"version":"1.9.0"`.

Gibt es später SSH, ersetzt `php bvbb-app/bin/migrate.php` Schritt 1.

## Vereine aus nuLiga importieren

Im Reiter „Vereine“ der Kaderliste (Rolle `kaderpflege` oder `admin`) über „Vereine aus nuLiga importieren“.

- **Welcher Export:** In nuLiga der Export „Vereine (Stammdaten und Adressen)“ als CSV. Die Datei unverändert hochladen, nicht vorher in Excel öffnen und speichern. Die Spalten werden über ihren Namen in der Kopfzeile gefunden. Fehlt eine benötigte Spalte, bricht der Import ab und nennt sie.
- **Zeichensatz:** nuLiga exportiert Windows-1252. Das wird erkannt, ebenso UTF-8 (mit oder ohne BOM). Umlaute und ß kommen richtig an.
- **Was übertragen wird:** nur sieben Spalten (Vereinsnummer, DBV-Nummer, Name, Kurzname, Druckname, Status, „Verein ist Verband …“). **Bank-, Adress- und Kontaktdaten verlassen den Browser nicht.**
- **Was passiert:** Die DBV-Nummer (`08-` plus vierstellige Vereinsnummer) wird Vereinsnummer in der App. Fehlt sie, wird sie aus der Vereinsnummer gebildet. Archiv-Vereine kommen als inaktiv dazu, Verbände nicht. Kurz- und Druckname werden Aliasnamen. Kürzel und Bundesland ändert der Import nie. Von Hand angelegte Vereine ohne Vereinsnummer werden über den Namen verknüpft.
- **Vereinsnummer von Hand:** Wer einen Verein anlegt oder einen aktiven Verein ohne Nummer ändert, muss seine Vereinsnummer eintragen (Format `08-0000`). Ein Tippfehler lässt sich berichtigen, bis ein Import den Verein unter dieser Nummer findet. Danach ist sie fest. Stimmt eine von Hand eingetragene Nummer nicht, würde der Import den Verein in den umbenennen, dem sie gehört. Die Vorschau warnt davor („Achtung, die Vereinsnummer wurde von Hand eingetragen“).
- **Ablauf:** Zuerst zeigt eine Vorschau, was neu, geändert, unverändert und übersprungen ist, mit Hinweisen (zum Beispiel „umbenannt: alt → neu“). Bei einer Umbenennung bleibt der alte Name als Alias erhalten, damit Spieler mit diesem Vereinstext beim Verein bleiben. Erst „Übernehmen“ speichert. Danach bei allen aktiven Vereinen das Bundesland pflegen (Kästchen „nur ohne Bundesland“) und die Datenprüfung der Kaderliste aufrufen.
- Die echte Exportdatei gehört nie ins Repository. Zum Ausprobieren gibt es die erfundene Datei `tests/fixtures/nuliga/vereine-test.csv`.

## Turniere importieren

Kachel „Turnierplanung“, Unterpunkt „Turniere importieren“ (Rolle `lead_coach` oder `admin`). Alle mit Zugriff auf den Kalender sehen den „Turnierplan“ (Abschnitt „Turniere planen und bewerten“).

- **DBV-Turnierkalender:** https://turniere.badminton.de/ öffnen, Jahr und Filter wählen, „Download Liste“, die Datei unverändert hochladen. Der voreingestellte JWS-Kalender enthält keine Turniere des BVBB. Dafür den großen Turnierkalender wählen und ein zweites Mal exportieren.
- **Badminton Europe und andere Webseiten:** Liste im Format `BVBB-Turnierliste-1` (`docs/turnierliste-format.md`) im Projekt-Chat von Claude erstellen lassen, höchstens einmal im Quartal, dann hochladen.
- **Ein Feld für beide Dateien:** Die App erkennt das Format am Inhalt, nicht am Dateinamen. Höchstens 2 MB und 2000 Turniere.
- **Vorschau:** Nichts wird ohne „Übernehmen“ gespeichert. Sieht ein Turnier wie ein vorhandenes aus, stehen beide nebeneinander, und die Schaltfläche bleibt gesperrt, bis entschieden ist, ob es dasselbe ist.
- **Was der Import nie tut:** von Hand geänderte Felder überschreiben, Turniere löschen, Prioritäten eines Turniers oder Vormerkungen ändern.
- **Altersklasse fehlt:** Solche Turniere stehen oben auf der Importseite und lassen sich dort bearbeiten.
- **Von Hand:** „Turnier von Hand anlegen“ für alles, was in keiner Liste steht. Nur solche Turniere lassen sich wieder löschen.
- Die echten Listen gehören nicht ins Repository. Zum Ausprobieren gibt es `tests/fixtures/calendar/dbv.csv` und `turnierliste.csv` (erfunden).

## Turniere planen und bewerten

Kachel „Turnierplanung“, Unterpunkt „Turnierplan“ (Plan `docs/superpowers/plans/2026-12-27-turnierplanung.md`). Er gilt für alle aktiven Kaderathleten und hat drei Ansichten: „Turniere“, „Athleten“ und „Plan für Eltern“.

- **Priorität:** 1 sehr interessant, 2 interessant, 3 möglich für einzelne, 4 uninteressant, 5 ausgeblendet, sonst offen. Sie gilt für alle gemeinsam, je Altersklasse ist eine Abweichung möglich. Die App zeigt, wer zuletzt geändert hat.
- **Passende Altersklasse:** „8 +5“ heißt: acht Athleten sind im Jahr des Turniers in einer seiner Altersklassen, fünf weitere sind im letzten Jahr der Klasse darunter und können höher spielen. Ohne Jahrgang zählt ein Athlet nirgends mit.
- **Vormerken:** Turnier aufklappen und Athleten ankreuzen. Über „Ausnahme hinzufügen“ geht auch jeder andere aktive Athlet. Überschneidungen werden angezeigt, verhindern aber nichts.
- **Übergabe:** „In Turnierabrechnung übernehmen“ legt das Turnier dort in Planung an, mit den vorgemerkten Athleten. Danach führt die Abrechnung, die Vormerkungen sind gesperrt. Wird das Turnier dort gelöscht, ist der Plan wieder frei. Übernehmen kann nur, wer Turniere anlegen und Vormerkungen sehen darf. Trainer brauchen dafür einen mit ihrem Konto verknüpften Eintrag in der Betreuerliste. Athleten ohne Verein werden nur übernommen, wenn der Satz für „anderer Landesverband“ eingetragen ist, sonst nennt die App sie.
- **Einladungstext für Spond:** zum Bearbeiten und Kopieren, die Namen getrennt davon. Der Text wird nicht gespeichert.
- **Schulbefreiungen:** Beim aufgeklappten Turnier mit Vorgemerkten. Athleten und Tage wählen, dann entsteht je Athlet ein Schreiben an die Schule zum Drucken oder Speichern als PDF (`Schulbefreiung_JJJJ-MM-TT_Turnier`). Vorgeschlagen sind die Turniertage von Montag bis Freitag, den Tag der Anreise ergänzt man selbst. Ferien und Feiertage kennt die App nicht. Die Schule kommt aus der Kaderliste, fehlt sie, bleibt auf dem Blatt eine Linie. Die Schreiben werden nicht gespeichert, das Protokoll nennt Person, Turnier, Zahl der Athleten und Zeitraum, aber keine Namen.
- **Athleten:** Wer noch für kein Turnier vorgemerkt ist, steht oben.
- **Plan für Eltern:** allgemein (Turniere mit Priorität 1 oder 2, ohne Namen) oder persönlich (ein Athlet mit seinen Vormerkungen), über den Browser drucken oder als PDF speichern. Der Dateiname ist `Turnierplan_JJJJ` oder `Turnierplan_JJJJ_Nachname_Vorname`. Athleten und Eltern bekommen keinen Zugang.

| | `admin` | `lead_coach` | `coach` | `reviewer` | `roster_editor` |
|---|---|---|---|---|---|
| Turniere sehen | ja | ja | ja | ja | ja |
| importieren, von Hand anlegen und ändern | ja | ja | – | – | – |
| Priorität | setzen | setzen | sehen | setzen | – |
| Athleten vormerken | ja | ja | ja | sehen | – |
| in die Turnierabrechnung übernehmen | ja | ja | ja | – | – |
| Plan für Eltern | ja | ja | ja | ja | – |
| Schulbefreiungen erstellen | ja | – | – | – | – |

`health_staff` und `basic` haben keinen Zugriff. Jeder Trainer bekommt genau eine der beiden Stufen, `coach` oder `lead_coach`.

## Turniere planen

Stufe 2a der Turnierabrechnung (Entwurf `docs/superpowers/specs/2026-11-29-turnierabrechnung-design.md`). Die Abrechnung beschreibt der Abschnitt „Turniere abrechnen“, Bestätigen, Prüfen und Export der Abschnitt „Turnier abrechnen und prüfen“.

- **Rollen:** `trainer` (ebenso `trainer-leitung`) sieht und bearbeitet nur Turniere, bei denen er Betreuer ist, und legt neue an (er wird dabei selbst Betreuer). `pruefer` sieht alle Turniere und ändert keine Eingaben, darf aber bestätigen, prüfen und exportieren (Abschnitt „Turnier abrechnen und prüfen“). `admin` sieht und bearbeitet alle. Löschen kann ein Turnier nur, wer es angelegt hat, oder `admin`, und nur in der Planung.
- **Betreuerliste:** Reiter „Betreuer“ in der Kaderliste, gepflegt von `kaderpflege` und `admin`. Ein Betreuer wird mit dem Benutzerkonto verknüpft, über das er sich anmeldet; ohne Verknüpfung kann ein Trainer keine Turniere anlegen. Optional ist die Verknüpfung mit einem Kaderspieler (Warnung, wenn jemand im selben Turnier Athlet und Betreuer ist). Betreuer werden nicht gelöscht, nur passiv gesetzt. Kontodaten gehören nicht hierher, sie liegen in DiGS.
- **Sätze und Listen:** Verwaltung, Abschnitt „Eigenanteile und Listen“ (nur `admin`). Die Sätze für Geschwisterkind, Absage und anderen Landesverband in Prozent vom Grundbetrag werden beim Anlegen in das Turnier kopiert; spätere Änderungen gelten nur für neue Turniere. In den Stammdaten des Turniers erscheinen sie ab 1.4.0 nicht mehr; Einzelfälle löst das Überschreiben des Betrags je Athlet. Das Konto wird beim Anlegen gewählt und steht im Ausdruck. Kostenpunkte und Konten werden nie gelöscht, nur inaktiv gesetzt.
- **Eigenanteil:** Je Athlet ein Fall (normal, Geschwisterkind, Absage, anderer Landesverband, Sonderregelung). Der Betrag wird auf dem Server berechnet und kann mit Grund von Hand überschrieben werden. Eine Änderung des Grundbetrags rechnet nur nicht überschriebene Beträge neu. Spieler ohne Verein der Vereinsliste kommen als „anderer Landesverband“ dazu.
- **Ausgaben:** Kostenpunkt, Betrag (Gutschriften mit Minus) und Zahler: „Kreditkarte (BVBB)“ oder ein Betreuer des Turniers. Ein Trainer trägt nur Kreditkarte oder sich selbst ein und ändert nur eigene Einträge, deren Zahler die Kreditkarte oder er selbst ist.

## Turniere abrechnen

Stufe 2b der Turnierabrechnung (Plan `docs/superpowers/plans/2026-12-02-turnierabrechnung-2b.md`). Alle Summen rechnet der Server in ganzen Cent; Turnieransicht, Übersicht und Druckansicht zeigen dieselben Werte. Bestätigen der Betreuer, Prüfung und Sperre beschreibt der Abschnitt „Turnier abrechnen und prüfen“.

- **Einnahmen:** Die Eigenanteile der Athleten (auch von Absagen und Gästen) und sonstige Einnahmen, zum Beispiel ein Zuschuss eines Vereins (Korrekturen mit Minus). Sonstige Einnahmen trägt jeder ein, der das Turnier bearbeiten darf.
- **Vorschuss und Erstattung:** Jeder Betreuer trägt seinen eigenen Vorschuss ein, `admin` für alle. Je Betreuer gilt Auslagen minus Vorschuss: positiv ist eine Erstattung, negativ eine „Rückzahlung an den Verband“. Auslagen eines Zahlers, der inzwischen kein Betreuer mehr ist, bleiben mit „(nicht mehr Betreuer)“ in der Liste.
- **Aufteilung Berlin/Brandenburg:** pro Kopf nach dem Bundesland des Vereins. Abgesagte Athleten und Gäste aus anderen Landesverbänden zählen nicht, Athleten ohne Bundesland auch nicht (Hinweis in der Abrechnung). Berlin wird kaufmännisch auf den Cent gerundet, Brandenburg erhält den Rest. Zählt niemand, zum Beispiel weil das Turnier ausgefallen ist, trägt der BVBB den Rest: Statt der beiden Länder steht die Spalte „BVBB“.
- **Übersicht:** Die Spalte „Zuschuss“ zeigt Ausgaben minus Einnahmen.
- **Druckansicht:** Schaltfläche „Druckansicht“ im Turnier, dann „Drucken / Als PDF speichern“. Der Browser schlägt als Dateinamen `JJJJ-MM-TT_Ort_Maßnahme` vor. Jede Seite trägt „Entwurf, nicht geprüft“, bis das Turnier geprüft ist. Danach stehen Name und Datum des Prüfers im Feld „sachlich und rechnerisch richtig“. Eine korrigierte Fassung nennt auf jeder Seite die Fassung, die sie ersetzt, und der Dateiname endet auf `_Fassung-2`. Im Ausdruck stehen nie Kontaktdaten, Geburtsdatum oder SpoMed- und Anti-Doping-Texte.

## Turnier abrechnen und prüfen

Stufe 2c der Turnierabrechnung (Plan `docs/superpowers/plans/2026-12-28-turnierabrechnung-2c.md`). Der Abschnitt „Ablauf“ steht oben im Turnier.

1. **In Abrechnung:** ab dem Tag nach dem Enddatum, beim nächsten Öffnen. Ein falsches Enddatum auf heute oder später gesetzt bringt das Turnier zurück in die Planung.
2. **Bestätigen:** Jeder Betreuer setzt „Meine Eingaben sind vollständig“. Danach sind seine Ausgaben und sein Vorschuss gesperrt, bis er es zurücknimmt. Für andere lässt sich „Reicht nichts ein“ festhalten, solange sie weder Auslagen noch Vorschuss haben. Mindestens ein Betreuer muss etwas einreichen.
3. **Zur Prüfung:** von selbst, sobald alle bestätigt sind, mindestens ein Athlet eingetragen ist und keinem zählenden Athleten das Bundesland fehlt. Dann sind alle Daten eingefroren.
4. **Geprüft:** Der Prüfer markiert das Turnier als geprüft oder gibt es mit Kommentar zurück. „Wieder öffnen“ geht auch danach, ebenfalls mit Kommentar. Dabei bleiben Vereine und Kaderdaten auf dem Stand der ersten Prüfung, und es entsteht eine korrigierte Fassung.

- **Liste für netXP:** CSV aller Athleten mit einem Betrag über 0 €, ohne Gastspieler. Fehlt eine Vereinsnummer, wird nicht exportiert, und die App nennt die Vereine. Gastspieler stehen in einer eigenen Liste zum Abrechnen von Hand. Ändert sich nach dem Export etwas, zeigt das Turnier alt und neu. Exportierte und schon einmal geprüfte Turniere lassen sich nicht mehr löschen.

| | `admin` | `reviewer` | `coach`, `lead_coach` |
|---|---|---|---|
| eigene Eingaben bestätigen | ja | ja | ja |
| „Reicht nichts ein“ für andere | ja | ja | im eigenen Turnier |
| „Eingaben vollständig“ für andere | ja | ja | – |
| prüfen, zurückgeben, wieder öffnen | ja | ja | – |
| Listen für netXP und Gastspieler | ja | ja | – |

## Beispielturniere (nur Test-Webspace)

Drei erfundene Turniere zum Ausprobieren der Turnierabrechnung (Entwurf `docs/superpowers/specs/2026-12-03-beispielturniere-design.md`). **Nur auf dem Test-Webspace einspielen, nie im Echtbetrieb.** Alle Namen sind erfunden.

- **Voraussetzungen:** Migrationen bis `006` eingespielt, die Testkaderliste importiert (dann nimmt die Datei die vorhandenen Spieler; fehlen sie, legt sie diese mit den Grundfeldern an) und `test_auth` an.
- **Einspielen:** vorher in phpMyAdmin die Datenbank exportieren (Sicherung). Dann die Datenbank wählen, „Importieren“, Datei `testdata/beispielturniere.sql`. Die Datei ist jederzeit wiederholbar: Sie setzt nur die drei Turniere „Beispiel: Ranglistenturnier U11/U13 (geplant)“, „Beispiel: Internationales Jugendturnier U13/U15“ und „Beispiel: Ranglistenturnier U15/U17 (Stolpersteine)“ zurück. Andere Turniere, auch andere „Beispiel: …“-Turniere, und alle sonstigen Daten bleiben unberührt. Titel der Beispielturniere und Namen der Beispielbetreuer nicht ändern, sonst entsteht beim nächsten Einspielen eine Kopie daneben. Die Datei legt die Testpersonen `test:trainer` und `test:trainer-kaderpflege` an, falls sie fehlen, und verknüpft die Betreuerin „Training, Tina“ mit `test:trainer` (ist `test:trainer` schon mit einem anderen Betreuer verknüpft, wird dieser mit seinem eigenen Namen genommen). Ein Eintrag im Änderungsprotokoll entsteht nicht.
- **Kontrolle:** Die Turnierübersicht zeigt standardmäßig nur das laufende Jahr. „Ranglistenturnier U11/U13 (geplant)“ beginnt am 19.02.2027, also den Jahresfilter auf „alle“ (oder 2027) stellen, sonst fehlt es. Dann stehen die drei Beispielturniere in der Übersicht, dazu der Zuschuss von „Beispiel: Internationales Jugendturnier U13/U15“ mit 3.164,75 €. Dieser Gesamtbetrag gilt immer; nur die Aufteilung auf Berlin und Brandenburg hängt vom Bundesland der Vereine ab (auf dem Webspace sind es die echten nuLiga-Vereine). Lokal zeigt `tools/dev-env/seed-preview.php` die Zuschüsse am Ende der Ausgabe.
- **Testaufgaben:** (Jahresfilter dafür auf „alle“ stellen.)
  1. „Ranglistenturnier U11/U13 (geplant)“: Athleten nachtragen und Ausgaben erfassen.
  2. „Internationales Jugendturnier U13/U15“: Abrechnung und Erstattungen nachvollziehen, Druckansicht öffnen.
  3. „Ranglistenturnier U15/U17 (Stolpersteine)“: die Warnungen finden, den Athleten aus dem unbekannten Verein („Lindemann, Yara“) als Gast nachtragen (die Oberfläche fragt den Betrag ab) sowie Vorschuss und Erstattung prüfen. „Lindemann, Yara“ gibt es in der lokalen Vorschau erst nach dem Import der Testkaderliste (Testaufgabe 3); der Import nach dem Einspielen ist unbedenklich, er ordnet nach dem Namen zu.

## Prüfen nach dem Hochladen

Lokal prüft `tools/dev-env/check-abnahme.php` die Zeilen zu `/api/health`, zu gesperrten Dateien, die Kopfzeilen außer `Strict-Transport-Security` und die Gegenprobe (Abschnitt „Version lokal abnehmen“). Nur auf dem Webspace lassen sich prüfen: die Umleitung auf HTTPS, das Sitzungs-Cookie (`Secure`, `__Host-`), `Strict-Transport-Security`, der Passwortschutz und Anweisungen in `.htaccess`, die der Hoster nicht erlaubt („not allowed here“).

| Prüfung | Erwartet |
|---|---|
| `https://…/api/health` | `{"ok":true,"version":"1.9.0"}` (die Version des Pakets). Bei einem Datenbankfehler oder fehlendem Sitzungsordner `{"ok":false}` mit Status 503, ohne Details |
| `http://…` (ohne s) | leitet auf `https://…` um, **bevor** nach einem Passwort gefragt wird (siehe unten) |
| `https://…/.htaccess`, `https://…/.user.ini` | 403 |
| `https://…/src/Config.php`, `https://…/migrations/001_core.sql`, `https://…/config.php`, `https://…/bvbb-app/config.php` | 403 oder 404 |
| `config.php` kurz auf `env` = `production` und `test_auth` = `true` stellen | Seite meldet „Fehler auf dem Server“, `/api/health` antwortet 500, keine Testanmeldung. Danach zurückstellen |
| Entwicklerwerkzeuge, Speicher, Cookies | Sitzungs-Cookie `__Host-bvbb_session` mit `Secure`, `HttpOnly`, `SameSite=Lax` |
| Entwicklerwerkzeuge, Netzwerk, Antwort-Kopfzeilen | `Content-Security-Policy` mit `frame-ancestors 'none'`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Strict-Transport-Security`, kein `X-Powered-By` |
| Anmeldung als jede Testperson, Import von `testdata/Testkaderliste_fiktiv.xlsx` | wie in `tests/ui-checklist.md` |

- Fehlen alle Sicherheits-Kopfzeilen, ist `mod_headers` beim Hoster nicht aktiv. Dann beim Hoster nachfragen.
- Fehlt nur `Strict-Transport-Security`, endet HTTPS wahrscheinlich bei einem Proxy des Hosters, und Apache sieht die Anfrage als `http`. Dann beim Hoster nachfragen.
- Antworten **alle** Seiten mit 500, im Fehlerprotokoll des Hosters nach „not allowed here“ suchen. Dann erlaubt der Hoster eine Anweisung in der `.htaccess` nicht (zum Beispiel `Options` oder `Require`), und die Zeile muss angepasst werden.
- **Die Anwendung braucht HTTPS.** Das Sitzungs-Cookie trägt `Secure` und das Präfix `__Host-`. Über `http://` nimmt der Browser es nicht an, und die Anmeldung scheitert ohne Meldung.

**HTTPS erzwingen:** Am besten mit dem HTTPS-Zwang im Kundenmenü des Hosters. Sonst in `webseiten/.htaccess` die zwei auskommentierten Zeilen einschalten. Danach `http://…` aufrufen: Es muss auf `https://…` umleiten. Gibt es eine Umleitungsschleife, die Zeilen wieder auskommentieren und beim Hoster nachfragen.

## Test-Webspace schützen

Mit eingeschalteter Testanmeldung kann sich jeder, der die Adresse kennt, als admin anmelden. Die Daten sind erfunden, trotzdem den Test-Webspace mit einem Passwort schützen. **Erst HTTPS erzwingen (oben), dann das Passwort einrichten.** Sonst fragt der Webserver das Passwort auch über `http://` ab, also unverschlüsselt.

- Am einfachsten über den „Verzeichnisschutz“ im Kundenmenü des Hosters für `webseiten/`.
- Oder von Hand: eine `.htpasswd` im Programmordner anlegen (Generator des Hosters) und in `webseiten/.htaccess` den auskommentierten Block am Ende einschalten. `AuthUserFile` braucht den absoluten Pfad auf dem Server. Den nennen das Kundenmenü oder die Hilfeseiten des Hosters.

Der Health-Check liegt dann ebenfalls hinter dem Passwort.

## Lokale Entwicklung

PHP 8.4 läuft in Docker, die Test-Datenbank auf dem NAS (`tools/dev-env/README.md`). Tests: `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tests/run.php`. Vorschau der Oberfläche: `tools/dev-env/seed-preview.php` (mit dem Abnahmefall Friedrichsdorf; `--ohne-spieler` ohne ihn), dann `docker compose -f tools/dev-env/docker-compose.dev.yml up web` und http://localhost:8080. Rauchtest im Browser: `tools/ui-smoke/README.md`. Die Tests und `seed-preview.php` löschen alle Tabellen der Test-Datenbank dieses Rechners.

### Version lokal abnehmen

Eine neue Version wird lokal in einer Apache-Vorschau abgenommen, nicht mehr nach jedem Paket auf dem Test-Webspace. Apache 2.4 mit PHP-FPM 8.4 liefert das gebaute Paket im Aufbau des Webspace aus (`webseiten/`, daneben `bvbb-app/`, `.htaccess` und `.user.ini` wirken). Entwurf: `docs/superpowers/specs/2026-12-16-lokale-apache-vorschau-design.md`. Alle Befehle im Projektordner, auf Mac und PC gleich:

1. **Paket bauen** (Abschnitt „Paket bauen“): `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/package.php`
2. **Paket bereitstellen:** `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/dev-env/abnahme-vorbereiten.php` (ohne Angabe das neueste Paket in `dist/`, sonst die Version dahinter, zum Beispiel `1.5.0`). Das Paket muss zum Repository passen, Datei für Datei (auch bei gleicher Versionsnummer), sonst kommt „Paket neu bauen“ mit den geänderten Dateien. Kopiert wird nach `tools/dev-env/abnahme/` (nicht im Repository). Das geht auch, während die Vorschau läuft.
3. **Datenbank füllen:** `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/dev-env/seed-preview.php --migrationen=tools/dev-env/abnahme/bvbb-app/migrations`. Die Migrationen des Pakets laufen dabei als reines SQL wie beim Import in phpMyAdmin, jede muss sich selbst in `schema_migrations` eintragen. Die Beispielturniere sind dabei, ebenso sechs erfundene Turniere im Kalender der Turnierplanung (Juli und August 2027) mit Prioritäten, Vormerkungen und einem schon übernommenen Turnier, dazu fünf Turniere für Ablauf und Ausdruck (in Planung, zur Prüfung, geprüft, ausgefallen, korrigierte Fassung). **Löscht alle Tabellen der Test-Datenbank dieses Rechners**, ebenso jeder Testlauf: Danach diesen Schritt wiederholen.
4. **Starten:** `docker compose -f tools/dev-env/docker-compose.dev.yml up -d abnahme`
5. **Technik prüfen:** `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/dev-env/check-abnahme.php`. Erwartet: nur „OK“-Zeilen und „Alles in Ordnung.“
6. **Durchklicken:** http://localhost:8090 öffnen, über die Testanmeldung anmelden und `tests/ui-checklist.md` durchgehen (Firefox und Safari). Wer an diesem Rechner sitzt, kann das übernehmen; von anderen Geräten ist die Vorschau nicht erreichbar.
7. **Anhalten:** `docker compose -f tools/dev-env/docker-compose.dev.yml stop abnahme abnahme-php`

Port 8091 ist die Gegenprobe: dieselbe Vorschau mit unsicherer Konfiguration (Echtbetrieb mit Testanmeldung). Sie muss mit „Fehler auf dem Server“ antworten; das prüft Schritt 5. Rauchtest gegen Apache (freiwillig): Datenbank mit `seed-preview.php --ohne-spieler --migrationen=tools/dev-env/abnahme/bvbb-app/migrations` füllen und den Rauchtest wie in `tools/ui-smoke/README.md` mit `-e BASE_URL=http://abnahme:8090` starten.

**Auf den Test-Webspace** kommt eine Version nur noch bei größeren Ständen (zum Beispiel wenn Trainer testen sollen) oder wenn sich eine `.htaccess` oder `.user.ini` geändert hat. Dann gilt der Abschnitt „Prüfen nach dem Hochladen“ für die Punkte, die nur dort gehen.
