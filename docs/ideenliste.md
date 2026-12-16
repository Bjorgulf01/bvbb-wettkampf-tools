# Ideenliste

Ideen für später, die noch nicht eingeplant sind. Je Idee: Stand, worum es geht, warum, nächster Schritt. Wo eine Idee schon in einem anderen Dokument beschrieben ist, steht hier nur die Kurzfassung mit Verweis. Die Einzelheiten bleiben im Quelldokument.

Stand: offen · in Prüfung · eingeplant (mit Verweis auf Plan oder Etappe) · verworfen (mit Grund)

## Übersicht

| Idee | Bereich | Stand | Quelle |
| --- | --- | --- | --- |
| Entwicklungsumgebung: Editor statt nur Terminal | Entwicklung | in Prüfung (VS Code auf dem PC installiert) | hier |
| Weg B: automatisch zusammenführen | Entwicklung | offen, vorgemerkt | `claude/entwicklungsablauf-design.md` |
| Hochladen auf den Test-Webspace automatisieren | Entwicklung | offen, wenn Trainer auf dem Webspace testen | hier, `superpowers/specs/2026-12-16-lokale-apache-vorschau-design.md` |
| Turnierabrechnung | Fachlich | eingeplant, Etappe 2, Stufe 2a in Umsetzung | `claude/design-turnierabrechnung-etappe-2.md`, `claude/umsetzungsplan-turnierabrechnung-2a.md` |
| E-Mail an Betreuer im Turnierablauf (Benachrichtigung, Erinnerung) | Fachlich | offen, nach dem ersten Schritt von Etappe 2 | hier |
| Vier-Augen-Prinzip bei der Prüfung | Fachlich | offen, vorerst nicht nötig | hier |
| NADA und Sportmedizin | Fachlich | offen, später | `entwurf.md` Abschnitt 7.5 |
| Bericht je Turnier | Fachlich | offen, später | `entwurf.md` Abschnitt 7.5 |
| Meldegeldweiterberechnung | Fachlich | offen, Anforderungen fehlen | `entwurf.md` Abschnitt 7.5 |
| Kaderjahr und Nominierungsrunde | Kader | offen, Favorit, nach Etappe 2 | hier |
| Kaderakte mit Pflichten-Checkliste | Kader | offen, Favorit, nach Etappe 2 | hier |
| Saisonplanung je Athlet | Kader | offen, Favorit, nach Etappe 2 | hier |
| Import aus Spond (Turniere, Lehrgänge, Anmeldungen) | Schnittstelle | offen, nach Etappe 2 | hier |
| Abgleich Kaderliste mit nuLiga-Spielerkader | Schnittstelle | offen, nach Task 9b | hier, `beispieldaten/README.md` |
| Spieler-ID aus nuLiga | Schnittstelle | teilweise eingeplant (Feld von Hand in Etappe 2) | hier, `claude/design-turnierabrechnung-etappe-2.md` 8.14 |
| Schulbefreiungen automatisch | Kader | offen, niedrige Priorität | hier |
| Bereiche für Verwaltung und Trainer/Athleten trennen (Kacheln nach Freigabe) | Oberfläche | offen, später | hier |

Reihenfolge laut Torsten (26.11.2026): Alle Kader-Ideen kommen erst nach der Turnierabrechnung (Etappe 2). Die Oberfläche wird neu geordnet, wenn es mehr Funktionen gibt.

---

## Entwicklung

### Entwicklungsumgebung: Editor statt nur Terminal

**Stand:** in Prüfung · aufgenommen 24.11.2026 · VS Code am 26.11.2026 auf dem Windows-PC installiert

**Worum es geht:** Auf beiden Entwicklungsrechnern (Windows und Mac) eine richtige Arbeitsumgebung einrichten, statt Claude Code nur im Terminal laufen zu lassen. Visual Studio und Xcode passen nicht, weil sie für C#/.NET bzw. Apple-Apps gemacht sind und bei PHP und MySQL nichts bringen.

**Kandidaten:**
- **Visual Studio Code (gewählt, auf dem PC installiert):** kostenlos, läuft gleich auf Windows und Mac. Erweiterungen: Claude Code für VS Code (Änderungen als Vorher/Nachher-Vergleich vor dem Übernehmen), PHP Intelephense (Sprung zur Definition, Vorschläge, Fehler beim Tippen), die eingebaute Git-Ansicht (geänderte Dateien und Diffs) und optional PHP Debug (Xdebug).
- **PhpStorm (JetBrains):** speziell für PHP, mit Datenbankzugriff direkt im Editor statt über phpMyAdmin, Claude Code lässt sich ebenfalls einbinden. Kostet Geld, bei gemeinnützigen Projekten eventuell Lizenz möglich. Schwerer zu lernen.

**Warum:** Passt zum Entwicklungsablauf (Weg A), bei dem Torsten am Ende nur noch prüft. Dateien und Änderungen sind im Editor besser zu überblicken. Was heute im Terminal läuft (`gh`, `php tools/package.php`), bleibt gleich und läuft im eingebauten Terminal weiter.

**Einrichtung (Windows-PC):**
1. Repository-Ordner öffnen (Datei → Ordner öffnen) und dem Ordner vertrauen.
2. Erweiterungen installieren: „Claude Code“ (Anthropic), „PHP Intelephense“, optional „Docker“ und „PHP Debug“.
3. Bei Intelephense den PHP-Pfad prüfen, falls er Warnungen zeigt (Einstellung `intelephense.environment.phpVersion` auf 8.4).
4. Claude Code über das Symbol in der Seitenleiste starten und einmal anmelden. CLAUDE.md und STATUS.md gelten wie im Terminal.
5. Probelauf: einen kleinen Task in VS Code laufen lassen und dabei die Diff-Ansicht und die Git-Ansicht nutzen.

**Nächster Schritt:** Probelauf auf dem PC. Wenn er passt, auf dem Mac genauso einrichten und den Stand auf „erledigt“ setzen.

### Weg B: automatisch zusammenführen

**Stand:** offen, vorgemerkt · Quelle: `claude/entwicklungsablauf-design.md` (Abschnitte „Ansätze“ und „Nicht-Ziele“)

**Worum es geht:** Claude Code führt einen Pull-Request ohne ausdrückliche Freigabe selbst zusammen, wenn Tests und Review grün sind. Heute gilt Weg A: Torsten prüft und gibt frei.

**Warum später:** Erst mehr Erfahrung mit Weg A sammeln.

**Nächster Schritt:** Nach einigen Tasks mit Weg A entscheiden. Dann die Regel „Abschluss eines Tasks“ in `CLAUDE.md` um einen Absatz erweitern.

### Hochladen auf den Test-Webspace automatisieren

**Stand:** offen · aufgenommen 16.12.2026 · Quelle: `superpowers/specs/2026-12-16-lokale-apache-vorschau-design.md` (Abschnitt „Ansätze“)

**Worum es geht:** Ein Befehl lädt das gebaute Paket per SFTP auf den Test-Webspace: `webseiten/` und `bvbb-app/`, dabei `bvbb-app/src/` vollständig ersetzen und `config.php` sowie `sessions/` nicht anfassen. Die SFTP-Zugangsdaten liegen nur lokal auf dem jeweiligen Rechner, nie im Repository. Migrationen bleiben Handarbeit in phpMyAdmin (sie kommen selten vor). Danach ruft der Befehl `/api/health` auf und vergleicht die Version.

**Warum später:** Seit 16.12.2026 wird eine Version lokal mit Apache abgenommen. Den Webspace braucht es erst wieder regelmäßig, wenn Trainer dort testen sollen.

**Verworfen:** Migrationen automatisch über eine Funktion in der App einspielen. Das wäre eine neue Angriffsfläche im Echtbetrieb für wenig Gewinn.

**Nächster Schritt:** Wenn Trainer mittesten sollen, Entwurf schreiben (Werkzeug für SFTP auf Mac und PC, Ablage der Zugangsdaten, Schutz gegen das Hochladen auf den Echtbetrieb).

## Fachlich

### Turnierabrechnung

**Stand:** eingeplant, Etappe 2 · Design: `claude/design-turnierabrechnung-etappe-2.md` (Brainstorming 29.11.2026, freigegeben am 29.11.2026) · Plan Stufe 2a: `claude/umsetzungsplan-turnierabrechnung-2a.md` · Vorlage: Prototyp „Wettkampf-Tools“ (Artefakt auf claude.ai, v1.5.1)

**Kurzfassung:** Ablauf je Turnier von Planung über Abrechnung und Prüfung bis zum geprüften PDF, in drei Stufen (2a Planung, 2b Abrechnung, 2c Ablauf). Eigenanteil aus Grundbetrag und zentralen Sätzen, Betreuerliste, Turnierübersicht als Liste mit Filter, Export für netXP. Absagen und Spieler aus anderen Landesverbänden zählen bei der Aufteilung Berlin/Brandenburg nicht mit. Die Abnahmewerte für Friedrichsdorf stehen im Design (Berlin 538,22 €, Brandenburg 76,89 €).

**Hinweis 26.11.2026:** Lehrgänge sind rechnerisch fast wie Turniere. Das Datenmodell sieht deshalb eine Veranstaltungsart (Turnier, Lehrgang, Sichtung) vor, damit Lehrgänge später ohne Umbau dazukommen.

**Nächster Schritt:** Stufe 2a in Claude Code umsetzen (am Stück, Entscheidung Torsten 29.11.2026). Danach die Pläne für 2b und 2c schreiben.

### E-Mail an Betreuer im Turnierablauf

**Stand:** offen · aufgenommen 29.11.2026 (Brainstorming Turnierabrechnung) · nicht im ersten Schritt von Etappe 2

**Worum es geht:** Springt ein Turnier auf „in Abrechnung“, bekommen alle Betreuer des Turniers eine E-Mail, damit sie wissen, dass sie ihre Auslagen eintragen und bestätigen müssen. Später kommen Erinnerungen dazu, zum Beispiel an Betreuer, die nach einigen Tagen noch nicht bestätigt haben. Die Benachrichtigungen sollen sich auswerten lassen (wer wurde wann benachrichtigt oder erinnert).

**Warum:** Laut Torsten für einen sauberen und ordentlichen Ablauf. Das Turnier geht erst zur Prüfung, wenn alle Betreuer bestätigt haben. Ohne Erinnerung bleibt es leicht liegen.

**Zu bedenken:** Versand über den Webspace (PHP-Mail oder SMTP des Hosters). Die Betreuer brauchen eine hinterlegte E-Mail-Adresse. Ein Zeitplan auf dem Webspace fehlt eventuell, Erinnerungen müssten dann beim nächsten Aufruf der App ausgelöst werden. Passt zur allgemeinen Idee „Erinnerungen und Fristen per E-Mail“ unten bei den Kader-Ideen.

**Nächster Schritt:** Nach dem ersten Schritt von Etappe 2 aufgreifen, wenn der Ablauf Planung → in Abrechnung → zur Prüfung → geprüft läuft.

### Vier-Augen-Prinzip bei der Prüfung

**Stand:** offen, vorerst nicht nötig · aufgenommen 29.11.2026 (Brainstorming Turnierabrechnung)

**Worum es geht:** Ein Turnier prüft einer der beiden Vizepräsidenten (Finanzen oder Leistungssport). Wer selbst Betreuer eines Turniers ist, soll es nicht prüfen dürfen, dann muss der andere ran.

**Warum später:** Laut Torsten im ersten Schritt nicht nötig. In Etappe 2 darf jeder Prüfer jedes Turnier prüfen. Die App speichert aber, wer wann geprüft hat, damit die Regel später ohne Umbau dazukommen kann.

**Zu bedenken:** Ist der andere Vizepräsident länger nicht erreichbar, blockiert die Regel. Eventuell eine Vertretung (Administrator) vorsehen.

**Nächster Schritt:** Wieder aufgreifen, wenn der Prüfablauf eine Weile läuft.

### NADA und Sportmedizin

**Stand:** offen, später · Quelle: `entwurf.md` Abschnitt 7.5

**Kurzfassung:** Je Athlet und Kalenderjahr das Datum der NADA-Schulung, der letzten sportmedizinischen Untersuchung und der nächste Termin. Daraus folgt der Stand erledigt, terminiert oder offen. Trainer sehen nur die Ampel. Es werden keine Befunde gespeichert. Datenmodell vorgesehen als Tabellen `nada` und `sportmedizin`. Wird später Teil der „Kaderakte mit Pflichten-Checkliste“.

### Bericht je Turnier

**Stand:** offen, später · Quelle: `entwurf.md` Abschnitt 7.5

**Kurzfassung:** Ergebnisprotokoll und fünf bis sechs Zeilen zur Entwicklung der Athleten, später eventuell mit KI-Zusammenfassung. Setzt eine datenschutzrechtliche Klärung voraus. Im Datenmodell ist ein Berichtstext am Turnier vorgesehen.

**Nächster Schritt:** Datenschutzfrage klären, bevor spezifiziert wird.

### Meldegeldweiterberechnung

**Stand:** offen · Quelle: `entwurf.md` Abschnitt 7.5

**Kurzfassung:** Anforderungen fehlen noch. Hinweis 29.11.2026: Das Artefakt „Turnierrechnungen für netxP aufbereiten“ (v4.3) bereitet heute Meldegelder und Mannschaftsnenngelder für netXP auf und ist eine mögliche Vorlage.

**Nächster Schritt:** Klären, wer Meldegeld an wen weiterberechnet und auf welcher Grundlage.

## Kader

Aufgenommen am 26.11.2026 nach einer Recherche zu Kaderverwaltung in Landesverbänden (DBV, Bayern, Baden-Württemberg, Rheinland-Pfalz, LSB NRW). Ziel: Die Wettkampf-Tools werden der zentrale Anlaufpunkt für Trainer und Verwaltung, mit der Kaderverwaltung als Grundlage für Turnierabrechnung, NADA und Sportmedizin. Alle drei Favoriten kommen erst nach Etappe 2.

**Begriffe (Recherche):** NK1 = Nachwuchskader 1 (Bundeskader, früher C-Kader). NK2 = Nachwuchskader 2 (früher DC-Kader, Schnittstelle zwischen Landes- und Bundeszuständigkeit). LK = Landeskader (früher D-Kader). Quelle: Kaderdefinitionen des DOSB für olympische Sportarten. **Zu tun für Torsten:** die Begriffe in den Projektanweisungen anpassen (dort steht noch „NK2 Bundeskader“, NK1 fehlt).

### Kaderjahr und Nominierungsrunde

**Stand:** offen, Favorit, nach Etappe 2 · aufgenommen 26.11.2026

**Worum es geht:** Der Kaderstatus bekommt ein „gültig ab / bis“, damit eine Kaderhistorie entsteht: wer seit wann in welchem Kader ist, Aufstieg, Abstieg, Austritt. Dazu kommt eine jährliche Nominierungsrunde (Vorschlag der Trainer, Beschluss, fertige Liste). Aus der Historie entstehen die Meldung an den DBV und eine Nominierungsliste mit Ein- und Austritten zum Veröffentlichen.

**Warum:** Laut den bundeseinheitlichen Landeskaderkriterien des DBV (gültig ab 2025) beruft der Landesverband in der Regel jährlich zum 01.01. und meldet die benannten Landeskader sofort an den DBV. Heute steht nur der aktuelle Status in der Liste, die Vergangenheit geht verloren. Vorbild sind die Nominierungslisten des Bayerischen Badminton-Verbands („Aus Landeskader zum …“, „Neu im NK2 zum …“).

**Zu bedenken:** Die AK und die Turnierabrechnung rechnen schon in Kalenderjahren, das passt zum Kaderjahr. Das Einfrieren ab Etappe 2 sollte den Kaderstatus zum Turniertermin übernehmen.

**Nächster Schritt:** Mit Torsten klären, wie die Nominierung heute abläuft (wer schlägt vor, wer beschließt, wann, an wen geht die Liste).

### Kaderakte mit Pflichten-Checkliste

**Stand:** offen, Favorit, nach Etappe 2 · aufgenommen 26.11.2026

**Worum es geht:** Je Athlet und Kaderjahr eine Checkliste der Pflichten mit Stand: sportmedizinische Untersuchung, NADA (erst ab U15 Pflicht, aus der AK berechnet), Athletenvereinbarung unterschrieben, Anerkennung der Fair-Play-Regeln, Umfeldfragebogen. Eine Übersicht „Kaderakte vollständig?“ zeigt alle Kaderathleten auf einen Blick. Erweitert die heutige Ampel und die Idee „NADA und Sportmedizin“.

**Warum:** Der DBV nennt als formale Voraussetzungen für den Landeskader: sportmedizinische Untersuchung bei Aufnahme, Anerkennung der Anti-Doping-Regeln, Anerkennung der Fair-Play-Regeln und eine ausgewogene Wettkampfplanung. Laut IAT-Factsheet Badminton gilt das NADA-Zertifikat ab U15. Andere Verbände arbeiten mit Athletenvereinbarungen (Baden-Württemberg) und Umfeldfragebögen bei der Sichtung.

**Zu bedenken (Datenschutz):** Es werden nur Status und Datum gespeichert, keine Befunde und keine Inhalte der Fragebögen. Trainer sehen nur die Ampel, wie heute. Für weitergehende Daten (Testwerte, Körpermaße) ist eine Einwilligung der Eltern nötig. Vorbild: Der LSB NRW holt für seine Leistungssport-Datenbank (DaLiD) eine ausdrückliche Einwilligung ein.

**Nächster Schritt:** Mit Torsten die Liste der Pflichten im BVBB festlegen (Gibt es eine Athletenvereinbarung? Welche Unterlagen werden heute eingesammelt?).

### Saisonplanung je Athlet

**Stand:** offen, Favorit, nach Etappe 2 · aufgenommen 26.11.2026

**Worum es geht:** Aus Turnieren (Etappe 2) und Lehrgängen entsteht ein Jahreskalender je Athlet und je Kadergruppe: wer wann wo ist, wer sehr viele Termine hat und wer gar nicht eingeplant ist. Filter wie in der Kaderliste (AK, Kaderstatus, Verein).

**Warum:** Der DBV verlangt eine Wettkampfplanung, die Turniere, Training, Lehrgänge und persönliche Entwicklung ausbalanciert. Mit der Anmeldung über Spond (siehe unten) wären die Daten schon vorhanden.

**Nächster Schritt:** Hängt an Etappe 2 und am Import aus Spond.

### Import aus Spond (Turniere, Lehrgänge, Anmeldungen)

**Stand:** offen, nach Etappe 2 · aufgenommen 26.11.2026

**Worum es geht:** Turniere und Lehrgänge stehen heute in Spond, und die Athleten melden sich dort an. Diese Daten sollen in die App kommen, damit Termine und Teilnehmer nicht doppelt gepflegt werden.

**Recherche (26.11.2026):**
- Spond bietet keine offene Schnittstelle für Dritte an. Direkte Anbindungen gibt es nur mit ausgewählten Partnerorganisationen.
- Offiziell möglich ist ein **Excel-Export**: je Event die Teilnehmerliste (Web: „…“ → „Export participant list“) und je Gruppe die Anwesenheitshistorie aller Events (Web: „…“ → „Download attendance history“). Die Historie enthält Name, Datum und Name des Events sowie Teilnahme, Warteliste, Einladung, Verspätung und entschuldigtes Fehlen. Veranstalter sind nicht enthalten. Für Kalenderdaten gibt es eine Synchronisation mit dem Kalender.
- Es gibt eine inoffizielle Python-Bibliothek (`spond` auf PyPI), die sich mit Benutzername und Passwort eines Spond-Kontos anmeldet. **Nicht empfohlen:** Zugangsdaten müssten auf dem Server liegen, die Schnittstelle kann sich ohne Ankündigung ändern, und unser Server läuft mit PHP ohne SSH.

**Vorschlag:** Stufe 1: Excel-Export aus Spond hochladen, mit Vorschau wie beim Kaderimport. Die Namen werden den Spielern der Kaderliste zugeordnet (Abweichungen per Alias, wie bei den Vereinen). Stufe 2: Bei Spond nachfragen, ob eine offizielle Anbindung für Verbände möglich ist.

**Nächster Schritt:** Torsten exportiert einmal eine Teilnehmerliste und eine Anwesenheitshistorie aus Spond (mit erfundenen oder unkenntlich gemachten Namen), damit die Spalten feststehen.

### Abgleich Kaderliste mit nuLiga-Spielerkader

**Stand:** offen, nach Task 9b · aufgenommen 26.11.2026 · Grundlage: `beispieldaten/nuliga/kader-spielerkader-2026-11-26-anonym.csv` und `beispieldaten/README.md`

**Worum es geht:** Der Spielerkader aus nuLiga (CSV-Export, später Schnittstelle) wird in einer eigenen Tabelle abgelegt. Bei jedem Import wird dieser Stand komplett ersetzt, mit Importdatum. Die Kaderliste der App wird weiter selbst gepflegt und nie automatisch überschrieben. Eine Abgleich-Ansicht für die Kaderpflege zeigt drei Listen:
- in nuLiga, aber nicht in der App
- in der App, aber nicht in nuLiga
- in beiden, aber mit anderem Kader oder Verein

Die Kaderpflege entscheidet je Fall, ob sie den Wert in die App übernimmt oder ihn in nuLiga korrigiert.

**Warum:** Vorschlag von Torsten. nuLiga ist nicht vollständig genug, um die Kaderliste zu ersetzen: kein Geburtsdatum, 31 Einträge gegen etwa 60 in der Liste. Ein Abgleich hält aber beide Seiten sauber. Das Datum „Mitglied von“ kann Startwert der Kaderhistorie werden (siehe „Kaderjahr und Nominierungsrunde“).

**Festgelegt (26.11.2026):**
- Verein über `LizenzVereinNr` = `VereinNr` (in der `DBVNr` enthalten). Passt für alle Vereine aus Berlin-Brandenburg genau zum Vereinsexport. Setzt deshalb Task 9b voraus.
- Kader über die Kürzel der App (NK1, NK2, LK, SK). Die Kürzel in nuLiga werden daran angepasst, die heutigen sind nur testweise angelegt.
- Personen über Nachname, Vorname und Verein, solange es keine Spieler-ID gibt. Unsichere Treffer (Geschwister, Schreibvarianten) werden angezeigt, nicht geraten. Ist das Feld nuLiga-ID (Etappe 2) gepflegt, gleicht der Abgleich zuerst darüber ab.

**Nächster Schritt:** Nach Task 9b spezifizieren. Testdaten werden erfunden, im Aufbau wie der Export (Windows-1252, `;`, 26 Spalten).

### Spieler-ID aus nuLiga

**Stand:** teilweise eingeplant · aufgenommen 26.11.2026 · aktualisiert 29.11.2026

**Worum es geht:** Der Kaderexport aus nuLiga enthält keine eindeutige Nummer je Spieler. Mit einer Spieler-ID würde der Abgleich sicher, auch bei Geschwistern und Namensänderungen.

**Neu 29.11.2026:** Die netXP-Importdatei hat eine Spalte `SpielerID`. Laut Torsten ist das die nuLiga-ID (Format `08-000000`). Etappe 2 bekommt deshalb ein freiwilliges Spielerfeld `nuliga_id`, das die Kaderpflege von Hand pflegt (Design Turnierabrechnung, 8.14).

**Nächster Schritt:** Torsten prüft weiter, ob nuLiga die Nummer exportiert. Dann kann der Abgleich das Feld automatisch füllen.

### Schulbefreiungen automatisch

**Stand:** offen, niedrige Priorität · aufgenommen 26.11.2026

**Worum es geht:** Aus den Terminen von Turnieren und Lehrgängen und den vorhandenen Spalten „Schule/Klasse/Lehrer“ und „Kontakt Schulbefreiungen“ erzeugt die App je Athlet ein Befreiungsschreiben als PDF (Name, Termin, Grund, Unterschrift des Verbands). Optional als Sammel-PDF je Veranstaltung.

**Warum:** Spart wiederkehrende Handarbeit, sobald Veranstaltungen und Teilnehmer in der App sind.

**Nächster Schritt:** Hängt an Etappe 2 und am Import aus Spond. Vorlage des heutigen Schreibens besorgen.

### Weitere Ideen aus der Recherche (nicht ausgewählt, zur Erinnerung)

- **Motorische Tests:** DBV-Tests ab 2025 (Agility T-Test, Counter Movement Jump bzw. Jump & Reach, Bourban-Rumpfkrafttest, Shuttle Run, Seilspringen, Kniebeugetest) je Termin erfassen, Punktwerte berechnen, Verlauf zeigen. Der DBV erwartet die Erfassung der Testergebnisse je Athlet. Braucht eine Einwilligung.
- **Lehrgänge mit Abrechnung:** Einladung nach AK oder Status, Zu- und Absagen, Kosten mit oder ohne Kaderstatus, Ausfallkosten. Teilweise durch den Import aus Spond abgedeckt, die Abrechnung über Etappe 2.
- **Erinnerungen und Fristen** per E-Mail (Sportmedizin fällig, NADA fehlt, Meldeschluss). Für den Turnierablauf siehe „E-Mail an Betreuer im Turnierablauf“.
- **Selbstauskunft für Eltern** per persönlichem Link (Kontaktdaten, T-Shirt-Größe), die Kaderpflege bestätigt.
- **Entwicklungsbogen** des Trainers einmal im Jahr (Technik, Taktik, Umfeld; „Talentpuzzle“ des IAT). Passt zu „Bericht je Turnier“, Datenschutz klären.
- **Trainer mit Lizenzstufe** (C, B, A) und Gültigkeit.
- **Zahlen für die Förderung:** Kaderathleten je AK, Kaderstatus und Bundesland auf Knopfdruck (Senat, Landessportbund, Behördenstatistik).

## Oberfläche

### Bereiche für Verwaltung und Trainer/Athleten trennen

**Stand:** offen, später · aufgenommen 26.11.2026 · Priorität: erst mehr Funktionen, dann die Oberfläche neu ordnen

**Worum es geht:** Mit Turnieren, Lehrgängen, Kaderakte und Saisonplanung wird die App größer. Die Verwaltung (Kaderpflege, Abrechnung, Prüfung, Benutzer) und die Trainer (später vielleicht auch Athleten oder Eltern) brauchen unterschiedliche Einstiege. Spontane Idee von Torsten: Die Kacheln auf der Startseite ordnen das. Jede Person sieht nur die Kacheln, die für sie freigegeben sind.

**Heutiger Stand:** Die Startseite (`home.js`, Task 11) zeigt schon Kacheln nach Rolle: Turniere, Kaderliste, Jahresübersicht, NADA/Sportmedizin, Verwaltung. Aktiv sind Kaderliste und Verwaltung, die übrigen erscheinen gesperrt als „folgt“. Was eine Person darf, liefert `GET /api/me` (`permissions`). Der Server prüft jede Anfrage weiterhin selbst.

**Gedanken für später:**
- Nicht freigegebene Kacheln ganz ausblenden statt gesperrt anzeigen.
- Kacheln in zwei Gruppen ordnen: „Verwaltung“ und „Training und Wettkampf“. Wer nur eine Gruppe sieht, bekommt keine Überschrift.
- Freigabe je Kachel über ein Recht in `role_permissions` (zum Beispiel `area.tournaments`), damit der Admin Bereiche ohne Programmänderung freischalten kann.
- Ein eigener Zugang für Athleten oder Eltern wäre eine neue Rolle mit eigenen Datenschutzfragen (nur die eigenen Daten, Minderjährige). Erst klären, wenn es konkret wird.

**Nächster Schritt:** Wieder aufgreifen, wenn Etappe 2 steht und es mehr als zwei aktive Kacheln gibt.
