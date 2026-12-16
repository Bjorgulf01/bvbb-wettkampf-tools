# Lokale Abnahme mit Apache statt Hochladen auf den Test-Webspace

Stand: Entwurf vom 16.12.2026, entstanden im Repository (nicht im Planungsprojekt). Wartet auf Freigabe durch den Projektinhaber.

## Warum

Jede neue Version muss heute von Hand per SFTP auf den Test-Webspace, die Migrationen per phpMyAdmin. Erst danach geht der Projektinhaber die Checklisten (`tests/ui-checklist.md`) und die Tabelle „Prüfen nach dem Hochladen“ (`README.md`) durch. Das ist zu aufwändig.

Die Checklisten klickt derzeit nur der Projektinhaber durch, oder eine Person direkt an seinem Mac oder PC. Trainer sollen das erst später tun. Der Test-Webspace muss deshalb nicht nach jeder Version aktuell sein.

Die lokale Vorschau (`docker compose … up web`, http://localhost:8080) läuft heute mit dem eingebauten PHP-Server. Sie prüft weder `.htaccess` noch Sicherheits-Kopfzeilen noch `.user.ini` noch den Aufbau mit `webseiten/` und `bvbb-app/`. Deshalb war bisher der Webspace nötig.

## Ziel

Eine zweite lokale Vorschau, die dem Webspace so nahe wie sinnvoll kommt: Apache mit PHP-FPM 8.4, `.htaccess` aktiv, das gebaute Paket im Aufbau `webseiten/` und `bvbb-app/`. Die Abnahme einer Version (Checklisten, Prüftabelle) findet dort statt. Hochgeladen wird nur noch bei größeren Ständen, etwa wenn Trainer testen sollen.

**Erfolg:** Der Projektinhaber baut das Paket, startet die Apache-Vorschau mit einem Befehl, spielt die Beispieldaten ein und geht die Checklisten unter einer lokalen Adresse durch, ohne Dateien hochzuladen. Die technischen Punkte der Prüftabelle, die lokal möglich sind, prüft ein Skript automatisch.

## Nicht-Ziele

- Kein HTTPS lokal. Lokal läuft `env` = `development`, dann ist das Sitzungs-Cookie ohne `Secure` und ohne `__Host-` (`public/index.php`). Cookie-Merkmale, HTTPS-Umleitung, `Strict-Transport-Security` und Passwortschutz prüft weiterhin nur der Webspace beim seltenen Hochladen.
- Kein automatisches Hochladen. Das steht als Idee in `docs/ideenliste.md` und kommt, wenn Trainer mittesten.
- Kein Zugriff von anderen Geräten im Netz. Die Vorschau bleibt an `127.0.0.1` gebunden.
- Die schnelle Vorschau `web` (eingebauter PHP-Server) und der Rauchtest dagegen bleiben unverändert. Sie sind für die Entwicklung, die Apache-Vorschau für die Abnahme.
- Keine echten Daten lokal. Es bleibt bei den erfundenen Daten aus `seed-preview.php`, `testdata/beispielturniere.sql` und `testdata/Testkaderliste_fiktiv.xlsx`.

## Ansätze

1. **Lokal mit Apache testen (gewählt).** Apache-Container mit dem gebauten Paket. Kein Hochladen im Alltag, keine Zugangsdaten für den Server in Skripten, näher am Server als heute. Nachteil: Besonderheiten des Hosters (Einstellungen, HTTPS-Proxy) zeigen sich erst beim seltenen Hochladen.
2. **Zusätzlich automatisch hochladen per SFTP.** Lohnt erst, wenn Trainer auf dem Webspace testen. Zurückgestellt, als Idee aufgenommen.
3. **Alles automatisieren, auch die Migrationen.** Bräuchte eine Funktion in der App, die Migrationen auf dem Server einspielt: neue Angriffsfläche im Echtbetrieb für wenig Gewinn. Verworfen.

Entscheidung des Projektinhabers am 16.12.2026: Ansatz 1, Hochladen später automatisieren (Ansatz 2 als Idee).

## Festlegungen

- **Apache mit PHP-FPM, nicht `mod_php`.** Der Webspace läuft mit `fpm-fcgi`. Nur mit FPM wirkt `webseiten/.user.ini`, und nur so verhält sich `Header unset X-Powered-By` wie auf dem Server (Kommentar in `public/.htaccess`). Apache mit `mod_rewrite`, `mod_headers`, `AllowOverride All` für das öffentliche Verzeichnis.
- **Quelle ist das gebaute Paket** (`dist/bvbb-wettkampf-<Version>/`, `tools/package.php`), nicht das Repository. So fällt auch auf, wenn eine Datei im Paket fehlt. Das Paket wird nur gelesen; die Vorschau schreibt nichts in `dist/`.
- **Aufbau wie auf dem Webspace:** `webseiten/` ist das öffentliche Verzeichnis, `bvbb-app/` liegt daneben, außerhalb des öffentlichen Verzeichnisses. `public/index.php` findet `bvbb-app/` dann von selbst.
- **Konfiguration und Sitzungen** kommen nicht aus dem Paket (es enthält bewusst kein `config.php` und kein `sessions/`). Konfiguration: `env` = `development`, `test_auth` = `true`, Datenbank aus `TEST_DB_*` dieses Rechners, wie `tools/dev-env/config.dev.php`. Sitzungsordner beschreibbar, nur im Container oder in einem ignorierten Ordner, nie im Repository.
- **Datenbank:** die eigene Test-Datenbank dieses Rechners (`bvbb_test_mac`, `bvbb_test_pc`, unterwegs `bvbb_test_local`). Befüllen wie bisher mit `seed-preview.php`, dann `testdata/beispielturniere.sql`. Hinweis in der Anleitung: Ein Testlauf löscht die Tabellen, danach neu befüllen.
- **Paket und Repository müssen zusammenpassen** (Entscheidung des Umsetzers nach dem Builder-Check): Die Vorschau startet nur, wenn die Version des Pakets gleich der Version in `src/Version.php` ist. Sonst bricht sie mit dem Hinweis „Paket neu bauen“ ab. So passt der Code im Paket zum Schema, das `seed-preview.php` aus dem Repository anlegt.
- **Migrationen wie in phpMyAdmin** (Entscheidung des Umsetzers): Das Befüllen für die Apache-Vorschau legt das Schema an, indem es die SQL-Dateien aus `bvbb-app/migrations/` des Pakets der Reihe nach als reines SQL einspielt (wie ein Import in phpMyAdmin, mit `runSqlFile` aus `tools/dev-env/sql-file.php`), nicht über `Migrator`. Danach muss jede Datei in `schema_migrations` stehen. So wird auch geprüft, dass sich jede Migrationsdatei selbst einträgt. Ein Aktualisierungstest von der Vorversion mit vorhandenen Daten gehört nicht dazu.
- **Adresse:** eigener Port neben 8080 (zum Beispiel http://localhost:8090), damit beide Vorschauen gleichzeitig laufen können.
- **Ein Befehl zum Starten**, auf Mac und PC gleich (Docker Compose, Dienst mit eigenem Namen). Welche Paketversion gemeint ist, wird angegeben oder es wird die neueste in `dist/` genommen (nach Versionsnummer).
- **Automatische Prüfung der Prüftabelle**, soweit lokal möglich, gegen die Apache-Vorschau:
  - `/api/health` liefert `{"ok":true,"version":"<Version des Pakets>"}`
  - `/.htaccess`, `/.user.ini` liefern 403
  - `/src/Config.php`, `/migrations/001_core.sql`, `/config.php`, `/bvbb-app/config.php` liefern 403 oder 404
  - Kopfzeilen: `Content-Security-Policy` mit `frame-ancestors 'none'`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, kein `X-Powered-By`
  - `/api/…` wird über die Umschreibung an `index.php` geleitet (zum Beispiel eine unbekannte Route liefert die JSON-Antwort des Routers, keine Apache-Fehlerseite)
  - Fehlertexte von PHP erscheinen nicht im Browser (`display_errors` aus `.user.ini` wirkt)
  - Gegenprobe Echtbetrieb: mit einer zweiten Konfiguration `env` = `production` und `test_auth` = `true` antwortet `/api/health` mit 500
  Ergebnis wie beim Umgebungstest: eine Zeile je Prüfung und am Ende „Alles in Ordnung.“ oder die Zahl der Fehler.
- **Rauchtest gegen Apache:** `tools/ui-smoke/smoke.py` liest schon `BASE_URL`. Die Anleitung zeigt, wie er gegen die Apache-Vorschau läuft. Eine Pflicht ist das nicht.
- **Anleitung:** `README.md`, Abschnitt „Lokale Entwicklung“, und `tools/dev-env/README.md`: Abnahme einer Version lokal (Paket bauen, Apache-Vorschau starten, Daten einspielen, Prüfskript, Checklisten). Der Abschnitt „Prüfen nach dem Hochladen“ sagt, welche Zeilen nur noch auf dem Webspace geprüft werden (HTTPS, Cookie-Merkmale, `Strict-Transport-Security`, Passwortschutz).
- **Ablauf ab jetzt:** In `docs/STATUS.md` lautet der Punkt nach dem Bauen eines Pakets künftig „lokal abnehmen“. Hochladen auf den Webspace nur, wenn der Projektinhaber es will. Die offenen Punkte 14 und 16 im Status (Beispielturniere auf dem Webspace, 1.5.0 hochladen) werden mit der Umsetzung zu lokalen Abnahmen umgeschrieben: Beispielturniere und Checkliste K1 bis K26, D2, E1 in der Apache-Vorschau statt auf dem Webspace (Zustimmung des Projektinhabers am 16.12.2026). Das Hochladen von 1.5.0 auf den Webspace entfällt als offene Aufgabe.

## Dem Umsetzer überlassen

- Welches Image (offizielle Images `httpd` und `php:8.4-fpm` als zwei Dienste, oder ein Image mit beiden). Es muss auf dem Mac (Apple Silicon) und auf dem Windows-PC laufen.
- Wie die Paketversion an den Dienst kommt (Umgebungsvariable, Kopie in einen ignorierten Ordner, Verknüpfung).
- Ob das Prüfskript in PHP oder Python geschrieben ist und wo die Gegenprobe ihre zweite Konfiguration herbekommt.
- Tests: Das Prüfskript ist selbst der Test der Vorschau. Für reine Hilfsfunktionen gilt wie sonst Test zuerst.

## Offene Risiken

- Die Apache-Einstellungen des Hosters (erlaubte Anweisungen in `.htaccess`, Proxy vor HTTPS) kennen wir nur aus dem Hosting-Check. Lokal kann eine `.htaccess` funktionieren, die beim Hoster „not allowed here“ meldet. Ändert sich eine `.htaccess`, wird deshalb weiterhin einmal auf den Webspace hochgeladen.
