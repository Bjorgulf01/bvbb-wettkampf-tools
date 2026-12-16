# Lokale Abnahme mit Apache – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Eine zweite lokale Vorschau mit Apache und PHP-FPM 8.4, die das gebaute Paket im Aufbau des Webspace ausliefert, dazu ein Prüfskript, damit eine Version lokal statt auf dem Test-Webspace abgenommen wird.

**Architecture:** Ein Vorbereitungsskript kopiert ein Paket aus `dist/` in einen von Git ignorierten Ordner `tools/dev-env/abnahme/` (`webseiten/`, `bvbb-app/`, `bvbb-app/sessions/`). Zwei neue Compose-Dienste liefern ihn aus: `abnahme-php` (PHP-FPM 8.4) und `abnahme` (Apache 2.4 mit `mod_rewrite`, `mod_headers`, `proxy_fcgi`, `AllowOverride All`). Apache hat zwei Ports: 8090 für die Abnahme (`env` = `development`) und 8091 für die Gegenprobe mit unsicherer Konfiguration (`env` = `production`, `test_auth` = `true`). Die Datenbank füllt `seed-preview.php`, auf Wunsch mit den Migrationen des Pakets als reines SQL.

**Tech Stack:** PHP 8.4 (CLI und FPM), Apache httpd 2.4, Docker Compose, MariaDB 10.11 (Test-Datenbank dieses Rechners), der eigene Test-Runner `tests/run.php`.

**Spec:** `docs/superpowers/specs/2026-12-16-lokale-apache-vorschau-design.md`

## Global Constraints

- PHP 8.4 ohne Deprecation-Hinweise; keine Frameworks, keine Laufzeit-Abhängigkeiten. Docker-Images nur offizielle (`php:8.4-fpm`, `httpd:2.4`).
- Läuft auf dem MacBook (Apple Silicon) und dem Windows-PC mit denselben Befehlen.
- Nur die Test-Datenbank dieses Rechners (`TEST_DB_*`, Name beginnt mit `bvbb_test`). Keine Zugangsdaten im Repository.
- Ports nur an `127.0.0.1`: 8090 Abnahme, 8091 Gegenprobe. Die Vorschau `web` (8080) und der Rauchtest bleiben unverändert.
- Das Paket in `dist/` wird nur gelesen. Alles Erzeugte liegt in `tools/dev-env/abnahme/` (in `.gitignore`).
- Das Paket ändert sich nicht: `tools/` gehört nicht hinein, `src/Version.php` bleibt `1.5.0`.
- Meldungen und Anleitung auf Deutsch, Bezeichner englisch. Ergebniszeile des Prüfskripts wie beim Umgebungstest: „Alles in Ordnung.“ oder „<n> Fehler.“
- Ein Commit je Task (`feat: …` oder `docs: …`), Zweig `lokale-apache-vorschau`.
- „Ein Befehl zum Starten“ (Entwurf): Starten ist `docker compose … up -d abnahme`. Ein neues Paket bereitzustellen ist ein eigener Befehl, einmal je Paket (`abnahme-vorbereiten.php`), damit das Starten die Daten und das Paket nicht ungefragt austauscht.

## Review Focus

- **Kein Paket in `dist/` oder angegebene Version fehlt:** Abbruch mit „Kein Paket in dist/ gefunden. Zuerst tools/package.php ausführen.“ oder „Paket <Version> nicht in dist/.“ (Test in Task 2).
- **Paket älter als das Repository:** Abbruch mit „Paket <x> passt nicht zum Repository (<y>). Paket neu bauen.“ (Test in Task 2).
- **Alte Dateien aus einer früheren Abnahme bleiben liegen:** Das Bereitstellen leert `tools/dev-env/abnahme/` vorher vollständig, eine Datei, die im neuen Paket fehlt, ist danach weg (Test in Task 2).
- **Sitzungsordner nicht beschreibbar für FPM (`www-data`) auf einem eingebundenen Ordner:** `/api/health` muss `ok:true` melden; das Bereitstellen setzt `sessions/` auf 0777 (Test in Task 2, Prüfung live in Task 3).
- **Eine Migration trägt sich nicht selbst in `schema_migrations` ein:** Das Einspielen als reines SQL bricht mit dem Dateinamen ab, statt stillschweigend weiterzumachen (Test in Task 1).

---

### Task 1: Migrationen als reines SQL einspielen

**Files:**
- Modify: `tools/dev-env/sql-file.php`
- Modify: `tools/dev-env/seed-preview.php`
- Test: `tests/SqlMigrationsTest.php`

**Interfaces:**
- Consumes: `runSqlFile(PDO $pdo, string $path): int` (vorhanden), `testPdo(): PDO` (`tests/support/db.php`).
- Produces: `applySqlMigrations(PDO $pdo, string $dir): array` in `tools/dev-env/sql-file.php`: spielt alle `*.sql` aus `$dir` in Namensreihenfolge mit `runSqlFile` ein, prüft nach jeder Datei, dass ihr Dateiname in `schema_migrations` steht, und gibt die Dateinamen in Reihenfolge zurück. Wirft `RuntimeException` mit „Migration <Datei> trägt sich nicht in schema_migrations ein.“ oder „Keine Migrationen in <Ordner>.“. `seed-preview.php` bekommt die Option `--migrationen=<Ordner>`: dann `applySqlMigrations` statt `Migrator`.

- [ ] **Step 1: Tests schreiben** (`tests/SqlMigrationsTest.php`, jeder Test mit `testPdo()`)
  - „spielt die Migrationen des Repositorys als reines SQL ein“: `applySqlMigrations($pdo, <repo>/migrations)` liefert `['001_core.sql', …, '006_tournament_incomes.sql']` (6 Einträge), `SELECT filename FROM schema_migrations ORDER BY filename` ergibt dieselbe Liste, Tabelle `tournament_incomes` existiert.
  - „bricht ab, wenn sich eine Migration nicht einträgt“: temporärer Ordner mit `001_a.sql` (`CREATE TABLE IF NOT EXISTS schema_migrations (filename VARCHAR(255) PRIMARY KEY) …; INSERT INTO schema_migrations (filename) VALUES ('001_a.sql');`) und `002_b.sql` (`CREATE TABLE t_b (id INT) …;` ohne Eintrag) → `RuntimeException`, Meldung enthält `002_b.sql`.
  - „Reihenfolge nach Dateiname“: Dateien `002_b.sql` (braucht Tabelle aus 001) und `001_a.sql` im Ordner, Ergebnis `['001_a.sql', '002_b.sql']`.
  - „leerer Ordner“: `RuntimeException` mit „Keine Migrationen“.
- [ ] **Step 2: Ausführen, Tests scheitern.** `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tests/run.php SqlMigrations` → FAIL (Funktion fehlt).
- [ ] **Step 3: `applySqlMigrations` umsetzen** und `--migrationen=<Ordner>` in `seed-preview.php` (Kopfkommentar ergänzen: „für die Apache-Vorschau: --migrationen=tools/dev-env/abnahme/bvbb-app/migrations“). Die Ausgabe nennt dann zusätzlich „Migrationen als SQL eingespielt: 6“.
- [ ] **Step 4: Ausführen, Tests grün**, dann den Gesamtlauf `php tests/run.php`: alle grün, 0 übersprungen.
- [ ] **Step 5: Commit** `feat: Migrationen als reines SQL einspielen (wie phpMyAdmin)`

### Task 2: Paket auswählen und bereitstellen

**Files:**
- Create: `tools/dev-env/abnahme-lib.php`
- Create: `tools/dev-env/abnahme-vorbereiten.php`
- Modify: `.gitignore` (Zeile `/tools/dev-env/abnahme/`)
- Test: `tests/AbnahmeTest.php`

**Interfaces:**
- Consumes: `App\Version::NUMBER`.
- Produces (alle in `tools/dev-env/abnahme-lib.php`, ohne Datenbank):
  - `findPackage(string $distDir, ?string $version): string` – Pfad zu `bvbb-wettkampf-<Version>/`. Ohne Version das höchste nach `version_compare` (nur Ordner, ZIP-Dateien zählen nicht). Fehlermeldungen wie im Review Focus.
  - `packageVersion(string $packageDir): string` – liest `NUMBER = '…'` aus `bvbb-app/src/Version.php` des Pakets (Regex, kein `require`).
  - `assertPackageMatchesRepo(string $packageDir, string $repoVersion): void` – Meldung wie im Review Focus.
  - `stagePackage(string $packageDir, string $targetDir): void` – leert `$targetDir` vollständig (nur wenn der Pfad auf `/tools/dev-env/abnahme` endet, sonst Abbruch), kopiert `webseiten/` und `bvbb-app/` samt versteckter Dateien, legt `bvbb-app/sessions/` mit 0777 an.
  - `abnahme-vorbereiten.php [Version]`: ruft die vier Funktionen auf, gibt „Abnahme vorbereitet: Paket <Version> (<n> Dateien)“ aus, Exit-Code 1 bei Fehler.

- [ ] **Step 1: Tests schreiben** (`tests/AbnahmeTest.php`, temporäre Ordner unter `sys_get_temp_dir()`; für `stagePackage` ein Zielordner `<tmp>/x/tools/dev-env/abnahme`)
  - „nimmt die höchste Version“: Ordner `bvbb-wettkampf-1.4.0`, `bvbb-wettkampf-1.10.0`, `bvbb-wettkampf-1.5.0` und Datei `bvbb-wettkampf-2.0.0.zip` → Ergebnis endet auf `bvbb-wettkampf-1.10.0`.
  - „angegebene Version“ → `1.4.0`; „angegebene Version fehlt“ → Meldung „Paket 9.9.9 nicht in dist/.“; „leeres dist“ → Meldung „Kein Paket in dist/ gefunden“.
  - „liest die Version aus dem Paket“: `bvbb-app/src/Version.php` mit `public const NUMBER = '1.5.0';` → `'1.5.0'`.
  - „Paket passt nicht“: Paket 1.4.0, Repository 1.5.0 → Meldung enthält „Paket neu bauen“; gleiche Version → keine Ausnahme.
  - „stellt bereit samt versteckter Dateien“: Paket mit `webseiten/.htaccess`, `webseiten/.user.ini`, `webseiten/index.php`, `bvbb-app/src/Version.php` → alle vier im Ziel, `bvbb-app/sessions/` existiert, `fileperms & 0777 === 0777`.
  - „entfernt alte Dateien“: Ziel enthält vorher `webseiten/alt.js` → danach nicht mehr da.
  - „schützt fremde Ordner“: Ziel `<tmp>/anderswo` → Ausnahme, Ordner unverändert.
- [ ] **Step 2: Ausführen, Tests scheitern** (`php tests/run.php Abnahme`).
- [ ] **Step 3: Funktionen und `abnahme-vorbereiten.php` umsetzen**, `.gitignore` ergänzen.
- [ ] **Step 4: Tests grün**, dann echt ausführen: `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/package.php` (falls 1.5.0 noch nicht aus dem aktuellen Stand gebaut) und `… run --rm php php tools/dev-env/abnahme-vorbereiten.php` → „Abnahme vorbereitet: Paket 1.5.0 (78 Dateien)“; `git status` zeigt nichts aus `tools/dev-env/abnahme/`.
- [ ] **Step 5: Commit** `feat: Paket für die lokale Abnahme bereitstellen`

### Task 3: Apache und PHP-FPM in Compose

**Files:**
- Create: `tools/dev-env/Dockerfile.abnahme-php` (`php:8.4-fpm`, `pdo_mysql`, Pool mit `clear_env = no`)
- Create: `tools/dev-env/abnahme-httpd.conf` (vollständige `httpd.conf` für `httpd:2.4`)
- Create: `tools/dev-env/config.abnahme.php`, `tools/dev-env/config.abnahme-production.php`
- Modify: `tools/dev-env/docker-compose.dev.yml` (Dienste `abnahme-php`, `abnahme`)

**Interfaces:**
- Consumes: `tools/dev-env/abnahme/` aus Task 2.
- Produces: http://localhost:8090 (Abnahme) und http://localhost:8091 (Gegenprobe); im Compose-Netz `http://abnahme:8090` und `http://abnahme:8091` für Task 4.

Festlegungen:
- Beide Dienste binden `./abnahme/webseiten` als `/srv/webseiten` und `./abnahme/bvbb-app` als `/srv/bvbb-app` ein, dazu die zwei Konfigurationsdateien nach `/srv/config/` (nur lesend). `index.php` findet `/srv/bvbb-app` selbst (Ordner neben dem öffentlichen Verzeichnis).
- Apache: `DocumentRoot /srv/webseiten`, `<Directory /srv/webseiten> AllowOverride All`, `.php` per `SetHandler "proxy:fcgi://abnahme-php:9000"`. Zwei `VirtualHost`: 8090 mit `SetEnv BVBB_CONFIG /srv/config/config.abnahme.php`, 8091 mit `…/config.abnahme-production.php`. Module: `rewrite`, `headers`, `proxy`, `proxy_fcgi`, `setenvif`, `authz_core`, `dir`, `mime`, `log_config`.
- `config.abnahme.php`: wie `config.dev.php`, dazu `'session_save_path' => '/srv/bvbb-app/sessions'`. `config.abnahme-production.php`: gleich, aber `env` = `production`, `test_auth` = `true` (absichtlich unsicher, nur für die Gegenprobe). Kommentar oben in beiden Dateien: wozu, keine Zugangsdaten.
- `abnahme-php` erhält `TEST_DB_*` aus `.env` wie `php`.
- Ports `127.0.0.1:8090:8090` und `127.0.0.1:8091:8091`.

- [ ] **Step 1: Dateien anlegen** wie oben.
- [ ] **Step 2: Bauen und starten:** `docker compose -f tools/dev-env/docker-compose.dev.yml up -d --build abnahme`.
- [ ] **Step 3: Live prüfen** (vom Rechner aus):
  - `curl -s http://localhost:8090/api/health` → `{"ok":true,"version":"1.5.0"}`
  - `curl -s -o /dev/null -w '%{http_code}' http://localhost:8090/.htaccess` → `403`
  - `curl -sI http://localhost:8090/` enthält `Content-Security-Policy` und kein `X-Powered-By`
  - `curl -s -o /dev/null -w '%{http_code}' http://localhost:8091/api/health` → `500`
  Scheitert eine Zeile: `docker compose … logs abnahme abnahme-php`, Ursache beheben (superpowers:systematic-debugging), nicht an `.htaccess` des Pakets drehen.
- [ ] **Step 4: Anhalten:** `docker compose -f tools/dev-env/docker-compose.dev.yml stop abnahme abnahme-php`.
- [ ] **Step 5: Commit** `feat: Apache-Vorschau mit PHP-FPM für die Abnahme`

### Task 4: Prüfskript

**Files:**
- Modify: `tools/dev-env/abnahme-lib.php`
- Create: `tools/dev-env/check-abnahme.php`
- Test: `tests/AbnahmeTest.php`

**Interfaces:**
- Consumes: `packageVersion()` aus Task 2, Adressen aus Task 3.
- Produces:
  - `abnahmeChecks(string $version): array` – Liste der Prüfungen, je `['label' => string, 'base' => 'main'|'prod', 'path' => string, 'expect' => callable(int $status, array $headers, string $body): ?string]` (null = erfüllt, sonst Fehlertext). Kopfzeilennamen kleingeschrieben.
  - `runChecks(array $checks, callable $fetch): array` – `$fetch(string $base, string $path): array{0:int,1:array,2:string}`; Ergebnis je Prüfung `['label' => …, 'error' => ?string]`.
  - `check-abnahme.php`: Version aus `tools/dev-env/abnahme/bvbb-app/src/Version.php`, Basisadressen aus `ABNAHME_URL` (Vorgabe `http://abnahme:8090`) und `ABNAHME_PROD_URL` (Vorgabe `http://abnahme:8091`), Abruf mit `file_get_contents` und `ignore_errors`, keine Umleitungen folgen. Ausgabe „OK    <label>“ oder „FEHLER <label>: <Text>“, Schlusszeile „Alles in Ordnung.“ oder „<n> Fehler.“, Exit-Code 1 bei Fehlern.

Die Prüfungen (aus dem Entwurf, Abschnitt „Automatische Prüfung“):
1. `/api/health` → 200, Text genau `{"ok":true,"version":"<Version>"}`
2. `/.htaccess` → 403; 3. `/.user.ini` → 403
4. `/src/Config.php`, `/migrations/001_core.sql`, `/config.php`, `/bvbb-app/config.php` → je 403 oder 404 (vier Zeilen)
5. `/` → `content-security-policy` enthält `frame-ancestors 'none'`; `x-frame-options` = `DENY`; `x-content-type-options` = `nosniff`; kein `x-powered-by`
6. `/api/gibt-es-nicht` → `content-type` beginnt mit `application/json` (Umschreibung an `index.php`, keine Apache-Seite)
7. `/api/health` auf `prod` → 500, Text enthält weder `Exception` noch `Stack` noch `/srv/` (Fehlertexte bleiben verborgen)

- [ ] **Step 1: Tests schreiben** mit einem Schein-`$fetch`, der feste Antworten liefert:
  - „alles erfüllt“: Antworten wie oben → kein Ergebnis mit `error`.
  - „Version falsch“: Health liefert `1.4.0` → genau ein Fehler, Text nennt `1.5.0`.
  - „.htaccess ausgeliefert“: `/.htaccess` → 200 → Fehler bei „.htaccess gesperrt“.
  - „X-Powered-By vorhanden“ → Fehler.
  - „Gegenprobe läuft durch“: prod-Health 200 → Fehler.
  - „Fehlertext sichtbar“: prod-Health 500 mit `/srv/bvbb-app/src/…` im Text → Fehler.
- [ ] **Step 2: Tests scheitern** (`php tests/run.php Abnahme`).
- [ ] **Step 3: Umsetzen.**
- [ ] **Step 4: Tests grün**, dann live: `docker compose … up -d abnahme`, `docker compose … run --rm php php tools/dev-env/check-abnahme.php` → nur „OK“-Zeilen, „Alles in Ordnung.“. Gegenprobe: in `tools/dev-env/abnahme/webseiten/.htaccess` den `Header`-Block auskommentieren, erneut ausführen → „FEHLER“ bei den Kopfzeilen, Exit-Code 1; danach `abnahme-vorbereiten.php` neu ausführen und wieder „Alles in Ordnung.“. Gesamtlauf `php tests/run.php` grün, 0 übersprungen.
- [ ] **Step 5: Commit** `feat: Prüfskript für die lokale Abnahme`

### Task 5: Anleitung und Status

**Files:**
- Modify: `README.md` (Abschnitte „Prüfen nach dem Hochladen“, „Lokale Entwicklung“)
- Modify: `tools/dev-env/README.md`
- Modify: `tools/dev-env/docker-compose.dev.yml` (Kopfkommentar: die neuen Befehle)
- Modify: `docs/STATUS.md`

- [ ] **Step 1: `README.md`, neuer Unterabschnitt „Version lokal abnehmen“** unter „Lokale Entwicklung“, in dieser Reihenfolge: Paket bauen; `abnahme-vorbereiten.php [Version]`; Datenbank füllen mit `seed-preview.php --migrationen=tools/dev-env/abnahme/bvbb-app/migrations` (löscht alle Tabellen der Test-Datenbank dieses Rechners); `up -d abnahme`; `check-abnahme.php`; http://localhost:8090 öffnen, Testanmeldung, `tests/ui-checklist.md` durchgehen; danach `stop abnahme abnahme-php`. Hinweise: Ein Testlauf löscht die Daten (dann neu füllen); für den Rauchtest gegen Apache `BASE_URL=http://abnahme:8090` und `seed-preview.php --ohne-spieler --migrationen=…`.
- [ ] **Step 2: Abschnitt „Prüfen nach dem Hochladen“:** Satz davor, dass die Zeilen zu `/api/health`, gesperrten Dateien, Kopfzeilen außer `Strict-Transport-Security` und der Gegenprobe lokal mit `check-abnahme.php` geprüft werden; nur auf dem Webspace bleiben HTTPS-Umleitung, Cookie-Merkmale (`Secure`, `__Host-`), `Strict-Transport-Security`, Passwortschutz und Fehler „not allowed here“ des Hosters. Hochladen nur bei größeren Ständen oder wenn sich eine `.htaccess` ändert.
- [ ] **Step 3: `tools/dev-env/README.md`:** Satz „Das Verhalten von Apache und `.htaccess` wird erst auf dem Test-Webspace geprüft“ ersetzen durch Verweis auf die Apache-Vorschau (8090/8091) und den Abschnitt in `README.md`.
- [ ] **Step 4: Selbst durchspielen** nach der neuen Anleitung, Schritt für Schritt, mit Paket 1.5.0 und Beispieldaten; `GET http://localhost:8090/api/tournaments` als `trainer` liefert T1, T2, T3 (Testanmeldung per HTTP wie im Status Abschnitt „Beispielturniere“). Optional Rauchtest gegen Apache; Ergebnis (Zahl grüner Prüfungen) in den Status.
- [ ] **Step 5: `docs/STATUS.md`:** neuer Abschnitt „Lokale Abnahme mit Apache“ (Tasks, Tests, Abweichungen). Punkt 14 umschreiben: Beispielturniere lokal in der Apache-Vorschau prüfen (`seed-preview.php` ohne `--ohne-spieler` spielt sie schon ein), als `trainer` T1, T2, T3 sichtbar. Punkt 16 umschreiben: 1.5.0 lokal abnehmen (Checkliste K1 bis K26, D2, E1 in Firefox und Safari unter http://localhost:8090), Hochladen entfällt. Kopf „In Arbeit“ entsprechend.
- [ ] **Step 6: Commit** `docs: Version lokal abnehmen statt hochladen`
