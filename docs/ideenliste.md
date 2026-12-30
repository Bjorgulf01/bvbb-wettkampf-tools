# Ideenliste

Ideen für später, die noch nicht eingeplant sind. Je Idee: Stand, worum es geht, warum, nächster Schritt. Wo eine Idee schon in einem anderen Dokument beschrieben ist, steht hier nur die Kurzfassung mit Verweis. Die Einzelheiten bleiben im Quelldokument.

Stand: offen · in Prüfung · eingeplant (mit Verweis auf Plan oder Etappe) · verworfen (mit Grund)

## Übersicht

| Idee | Bereich | Stand | Quelle |
| --- | --- | --- | --- |
| Entwicklungsumgebung: Editor statt nur Terminal | Entwicklung | in Prüfung (VS Code auf dem PC installiert) | hier |
| Weg B: automatisch zusammenführen | Entwicklung | offen, vorgemerkt | `claude/entwicklungsablauf-design.md` |
| Auslieferung per SSH samt Datenbank automatisieren | Entwicklung | wartet auf den SSH-Zugang (etwa Anfang Januar 2027) | hier, später `claude/design-auslieferung-ssh.md` |
| Turnierabrechnung | Fachlich | Etappe 2 fertig: Stufen 2a, 2b und 2c umgesetzt, 2c mit Version 1.9.0 abgenommen am 30.12.2026 | `claude/design-turnierabrechnung-etappe-2.md`, `claude/umsetzungsplan-turnierabrechnung-2a.md` |
| E-Mail an Betreuer im Turnierablauf (Benachrichtigung, Erinnerung) | Fachlich | offen, nach dem ersten Schritt von Etappe 2 | hier |
| Vier-Augen-Prinzip bei der Prüfung | Fachlich | offen, vorerst nicht nötig | hier |
| NADA und Sportmedizin | Fachlich | offen, später | `entwurf.md` Abschnitt 7.5 |
| Bericht je Turnier | Fachlich | offen, später | `entwurf.md` Abschnitt 7.5 |
| Meldegeldweiterberechnung | Fachlich | offen, Anforderungen fehlen | `entwurf.md` Abschnitt 7.5 |
| Kaderjahr und Nominierungsrunde | Kader | offen, Favorit, nach Etappe 2 | hier |
| Kaderakte mit Pflichten-Checkliste | Kader | offen, Favorit, nach Etappe 2 | hier |
| Saisonplanung je Athlet | Kader | offen, Favorit, nach Etappe 2 | hier |
| Turnierplanung mit Import aus dem DBV-Turnierkalender | Kader, Schnittstelle | umgesetzt mit Version 1.7.0, abgenommen am 28.12.2026 | hier, `claude/umsetzungsplan-turnierplanung.md` |
| Trainingsplanung mit Hallen | Kader | offen, nach Etappe 2 | hier |
| Import aus Spond (Turniere, Lehrgänge, Anmeldungen) | Schnittstelle | offen, nach Etappe 2 | hier |
| Abgleich Kaderliste mit nuLiga-Spielerkader | Schnittstelle | offen, nach Task 9b | hier, `beispieldaten/README.md` |
| Spieler-ID aus nuLiga | Schnittstelle | teilweise eingeplant (Feld von Hand in Etappe 2) | hier, `claude/design-turnierabrechnung-etappe-2.md` 8.14 |
| Schulbefreiungen automatisch | Kader | umgesetzt mit Version 1.8.0 (28.12.2026), lokal abgenommen am 29.12.2026 | `superpowers/specs/2026-12-28-schulbefreiungen-design.md` |
| Bereiche für Verwaltung und Trainer/Athleten trennen (Kacheln nach Freigabe) | Oberfläche | offen, später | hier |

Reihenfolge laut Torsten (26.11.2026): Alle Kader-Ideen kommen erst nach der Turnierabrechnung (Etappe 2). Die Oberfläche wird neu geordnet, wenn es mehr Funktionen gibt. **Geändert am 27.12.2026 (Torsten):** Stufe 2c der Turnierabrechnung ist zurückgestellt, die Turnierplanung kommt davor.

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

### Auslieferung per SSH samt Datenbank automatisieren

**Stand:** wartet auf den SSH-Zugang · aufgenommen 16.12.2026 als „Hochladen auf den Test-Webspace automatisieren“ (Quelle: `superpowers/specs/2026-12-16-lokale-apache-vorschau-design.md`, Abschnitt „Ansätze“) · geändert 27.12.2026

**Worum es geht (Torsten, 27.12.2026):** Der SSH-Zugang zum Webspace kommt voraussichtlich Anfang Januar 2027. Danach soll die Auslieferung insgesamt anders und automatisch laufen, auch für die Datenbank. Das ersetzt die frühere Idee, nur die Dateien per SFTP hochzuladen und Migrationen von Hand einzuspielen.

**Was aus der früheren Idee weiter gilt:** `bvbb-app/src/` vollständig ersetzen, `config.php` und `sessions/` nicht anfassen. Zugangsdaten liegen nur lokal auf dem jeweiligen Rechner, nie im Repository. Danach `/api/health` aufrufen und die Version vergleichen. Schutz gegen das Hochladen auf den Echtbetrieb. Migrationen laufen nicht über eine Funktion in der App, das wäre eine neue Angriffsfläche.

**Bis dahin:** Abnahme lokal in der Apache-Vorschau, wie seit 16.12.2026.

**Nächster Schritt:** Wenn der Zugang da ist, den Entwurf `claude/design-auslieferung-ssh.md` fertigstellen und ins Repository holen. Erst dann die Angaben „kein SSH“ in `CLAUDE.md` und `README.md` ändern.

## Fachlich

### Turnierabrechnung

**Stand:** eingeplant, Etappe 2 · Design: `claude/design-turnierabrechnung-etappe-2.md` (Brainstorming 29.11.2026, freigegeben am 29.11.2026) · Plan Stufe 2a: `claude/umsetzungsplan-turnierabrechnung-2a.md` · Vorlage: Prototyp „Wettkampf-Tools“ (Artefakt auf claude.ai, v1.5.1)

**Kurzfassung:** Ablauf je Turnier von Planung über Abrechnung und Prüfung bis zum geprüften PDF, in drei Stufen (2a Planung, 2b Abrechnung, 2c Ablauf). Eigenanteil aus Grundbetrag und zentralen Sätzen, Betreuerliste, Turnierübersicht als Liste mit Filter, Export für netXP. Absagen und Spieler aus anderen Landesverbänden zählen bei der Aufteilung Berlin/Brandenburg nicht mit. Die Abnahmewerte für Friedrichsdorf stehen im Design (Berlin 538,22 €, Brandenburg 76,89 €).

**Hinweis 26.11.2026:** Lehrgänge sind rechnerisch fast wie Turniere. Das Datenmodell sieht deshalb eine Veranstaltungsart (Turnier, Lehrgang, Sichtung) vor, damit Lehrgänge später ohne Umbau dazukommen.

**Nächster Schritt:** 2a und 2b sind umgesetzt. Stufe 2c war zurückgestellt (27.12.2026), die offenen Punkte sind am 28.12.2026 mit Torsten geklärt (Entwurf, Abschnitt 8.15). Plan: `superpowers/plans/2026-12-28-turnierabrechnung-2c.md`. Umgesetzt mit Version 1.9.0, abgenommen am 30.12.2026.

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

### Turnierplanung mit Import aus dem DBV-Turnierkalender

**Stand:** Plan freigegeben am 27.12.2026, in Umsetzung vor Stufe 2c · aufgenommen 27.12.2026

**Worum es geht (Torsten):** Turniere planen, ohne sie von Hand einzutragen. Die Turniere sollen automatisch aus einer Liste oder Webseite kommen, sonst ist der Aufwand zu hoch.

**Recherche (27.12.2026):**
- Der DBV-Turnierkalender (https://turniere.badminton.de/) hat Filter für Jahr, Landesverband (auch Berlin-Brandenburg), Altersklasse und Kategorie, dazu BWF und Badminton Europe als Ausrichter.
- Laut Anleitung des DBV (Stand 01.12.2024) lassen sich Suchergebnisse als CSV und als Kalenderdatei (`Turniere.ics`) exportieren. Die Schaltflächen dafür sind auf der Seite vorhanden.
- **CSV geprüft am 27.12.2026** (Export 2027 von Torsten, 41 Turniere von DBV und Gruppen, 29 Spalten, UTF-8, Trennzeichen `;`, Datum `TT.MM.JJJJ`):
  - Mehr als auf der Webseite: Turnierart, Ordnungsnummer, Land, Postleitzahl, Link zu turnier.de, Link zur Ausschreibung, je Altersklasse eine Spalte mit den Disziplinen.
  - Immer gefüllt: Start, Ende, Name, Turnierart, Land, Veranstalter (Kürzel `DBV`, `GRN`, `GRW`, `GRM`, `GRSO`), Kategorie.
  - Lückenhaft: Ort 35 von 41 (einmal davon „N. N.“), Meldeschluss 34, Postleitzahl 29, Ausschreibung-Link 17, turnier.de-Link 16.
  - **Keine eindeutige Turniernummer.** Die turnier.de-Kennung im Link ist eindeutig, fehlt aber bei 25 Turnieren und kommt oft erst später dazu. Sie steht in zwei Schreibweisen im Link (`/tournament/…` und `tournament.aspx?id=…`).
  - Name am Anfang teils mit Leerzeichen (13 Zeilen), beim Import entfernen. `Ausschreibung-PDF` sagt nur ja oder nein. `Erstell-Datum` reicht bis 2019 zurück und taugt nicht, um neue Turniere zu erkennen.
- Eine offene Schnittstelle (API) ist nicht beschrieben.
- Die Seite „Turnierkalender und Ausschreibungen“ auf badminton.de enthält selbst keine Termine, sie bindet nur diesen Kalender ein.
- **Probe am 27.12.2026 (im Browser gelesen):** Für 2027 zeigt der JWS-Kalender 43 Turniere (DBV, Gruppen, Badminton Europe) mit Datum, Name, Ort, Veranstalter, Kategorie, AK/Disziplin und Meldeschluss. Ort und Meldeschluss fehlen bei einigen noch.
- **Falle:** Der JWS-Kalender zeigt die Turniere des BVBB nicht, auch wenn Berlin-Brandenburg angehakt ist. Sie erscheinen mit abgeschalteter JWS-Ansicht (`jws=0` in der Adresse, vermutlich „großer Turnierkalender“): 23 Turniere für 2026, für 2027 bisher nur eines (Landesmeisterschaften O35, 27./28.02.2027).
- Die Filter stehen vollständig in der Adresse. Ein automatischer Abruf wäre technisch möglich, die Erlaubnis des DBV ist zu klären.

**Vorschlag (noch nicht entschieden):**
- Stufe 1: CSV aus dem DBV-Kalender hochladen, mit Vorschau wie beim Kaderimport. Die Turniere landen in einer eigenen Kalenderliste, getrennt von den Turnieren der Abrechnung. Ein neuer Import ergänzt und meldet Änderungen (Termin, Ort), ohne die eigene Planung zu überschreiben.
- Stufe 2: Trainer merken Turniere vor und ordnen Athleten zu. Mit „Turnier übernehmen“ entsteht daraus ein Turnier in Planung (Etappe 2), Maßnahme, Ort und Termin sind schon ausgefüllt.
- Stufe 3: automatischer Abruf, nach Rücksprache mit dem DBV.

**Zweite Quelle Badminton Europe (geprüft am 27.12.2026):**
- Vollständig ist nur der Kalender im Bereich „Corporate“ (https://badmintoneurope.com/web/corporate/calendar). Der normale Kalender (`/calendar`) zeigt keine Jugendturniere außer den U17-Europameisterschaften.
- Für 2027 stehen dort 131 Turniere, davon 64 für die Jugend (30 U19, 22 U17, 2 U15, 2 U11 bis U15, 8 „Youth“ ohne genaue AK).
- Je Turnier: Termin, Name, meist Ort und Land, Stufe und eine eindeutige Kennung (`tournament_code`). Altersklassen stehen nur im Namen oder in der Stufe, Meldeschluss gibt es in der Übersicht nicht.
- Kein Export gefunden. Die Seite lädt Daten erst im Browser nach. Die gefilterte Liste lässt beim Blättern Turniere aus (3 von 30 bei U19), die Monatsansicht war vollständig.
- Doppelte Turniere: German Junior und Refrath Cup U15 stehen 2027 in beiden Kalendern, mit gleichem Termin, aber anderem Namen. Der Import muss sie über Termin, AK und Ort als mögliche Dublette anzeigen und zusammenführen lassen, nicht über den Namen. Der Meldeschluss kommt dann vom DBV, die Kennung von Badminton Europe.
- Folge: Für einen regelmäßigen Import nicht so geeignet wie das CSV des DBV. Möglich ist eine CSV, die ein- bis zweimal im Jahr außerhalb der App erstellt und dann hochgeladen wird. Nutzungsbedingungen vorher klären.

**Prototyp (27.12.2026):** „Turnierplanung Prototyp“, https://claude.ai/artifact/1f9rZirp3L1EFPsBGRmdeg (nur für Torsten sichtbar). 144 echte Turniere 2027 (DBV und Badminton Europe, U11 bis O19), erfundene Athleten. Dient als Anschauung, nicht als Produktivcode.

**Turnierauswahl mit Prioritäten (Torsten, 27.12.2026):**
- Eine Ansicht, in der man die interessanten Turniere auswählt und mit einer Priorität versieht: 1 sehr interessant, 2 interessant, 3 möglich für einzelne, 4 uninteressant, 5 ausgeblendet. Standardmäßig sind alle Turniere außer Prio 5 sichtbar, damit der Überblick über das ganze Jahr bleibt.
- Man wählt die AK der Turniere aus und sieht je Turnier, wie viele Kaderathleten des BVBB es betrifft.

**Festgelegt mit Torsten (27.12.2026):**
- Trainer merken in der Turnierplanung schon Athleten für ein Turnier vor.
- Prioritäten gelten zentral. Der Landestrainer schlägt vor, die Funktionäre ergänzen.
- Trainer und Funktionäre sehen dasselbe. Ein abgespeckter Plan für Athleten und Eltern ist zurückgestellt.
- Höher spielen: Wer im letzten Jahr seiner AK ist, zählt auch zur nächsthöheren AK (letztes Jahr U13 kann U15 spielen). Wer im ersten Jahr ist, in der Regel nicht. Beispiel 2027: Jahrgang 2015 ist letztes Jahr U13 und zählt auch für U15, Jahrgang 2016 nicht.
- Ausnahmen: Ein Trainer kann jeden Kaderathleten zusätzlich vormerken, auch zwei Jahre jüngere. Solche Athleten zählen nicht in der Zahl der passenden Athleten.
- Spond: Die App erzeugt aus dem Turnier einen kurzen Einladungstext zum Kopieren. Die Veranstaltung wird in Spond angelegt, Zu- und Absagen laufen dort.
- Die vorgemerkten Athleten gehen mit in die Turnierabrechnung über.
- Athleten und Eltern bekommen keinen Zugang, sondern regelmäßig die Turnierplanung als PDF, möglichst per Knopf an die hinterlegten E-Mail-Adressen der Kaderathleten.
- Noch offen: Was gilt, wenn Landestrainer und Funktionäre bei einer Priorität verschiedener Meinung sind?

**Zum PDF-Versand (Vorschläge, noch nicht entschieden):**
- Zwei Fassungen: allgemeiner Plan ohne Namen und persönlicher Plan je Athlet, in dem nur die eigenen Turniere stehen. Keine Liste mit Namen anderer Kinder verschicken.
- Je Empfänger eine eigene E-Mail, nie ein offener Verteiler. Vor dem Senden eine Vorschau mit Zahl der Empfänger und Liste der Athleten ohne Adresse.
- Die Adressen gibt es schon (`email1`, `email2`), sie sind für Trainer nicht sichtbar. Der Server verschickt, der Trainer sieht nur, ob eine Adresse vorhanden ist. Wer senden darf, ist zu klären.
- Stufe 1: PDF über den Browser speichern und selbst verschicken. Stufe 2: Versand aus der App. Dafür fehlen noch ein E-Mail-Weg und die Erzeugung von PDFs auf dem Server (heute nur über den Browser).
- Datenschutz: Zweck der E-Mail-Adressen und Einwilligung klären. Auf jedem Plan stehen Stand und „vorläufig“.

**Ergänzungen dazu (Vorschläge, noch nicht entschieden):**
- Neue Turniere stehen auf „noch nicht bewertet“, damit sie nach einem Import auffallen. Turniere mit Priorität 5 sind ausgeblendet, bleiben aber gespeichert und tauchen beim nächsten Import nicht wieder als neu auf.
- Priorität je Turnier, bei Bedarf je AK abweichend (ein U13/U15-Turnier kann für U13 Priorität 1 und für U15 Priorität 3 haben).
- Vorbelegung nach Regeln, zum Beispiel Deutsche Meisterschaften 1, B-Turniere anderer Gruppen 4. Jede Vorbelegung lässt sich ändern.
- Betroffene Kaderathleten: nur aktive, AK im Jahr des Turniers berechnet, aufgeteilt nach AK, Kaderstatus und m/w. Klick auf die Zahl zeigt die Namen. Die Zahl heißt „passende AK“, nicht „startberechtigt“ oder „nominiert“.
- Athleten, die höher spielen können, getrennt ausweisen, zum Beispiel „8 +5“.
- Hinweis, wenn ein Athlet für zwei Turniere am selben Wochenende vorgemerkt ist. Beim Übernehmen in die Abrechnung kommen die vorgemerkten Athleten mit.
- Hinweis auf Turniere am selben Wochenende mit gleicher AK, und auf Kaderathleten, für die kein Turnier mit Priorität 1 oder 2 vorgesehen ist.
- Meldeschluss sichtbar machen, solange noch keine Entscheidung getroffen ist.
- Kostenschätzung für den Jahresplan aus abgerechneten Turnieren (Etappe 2), im Vergleich mit der Fördersumme.
- Zu klären: U22 und O35 gibt es im DBV-Kalender, die App kennt nur U09 bis U19 und O19.

**Zu bedenken:**
- Kein Auslesen der Webseite selbst: Es bricht bei jeder Änderung der Seite, und die Erlaubnis ist ungeklärt. Der Export ist der vorgesehene Weg.
- Wiedererkennen beim zweiten Import: zuerst über die turnier.de-Kennung, sonst über Jahr, Veranstalter und Name (in der Probe eindeutig). Das Datum gehört nicht in den Schlüssel, sonst wird ein verschobenes Turnier doppelt angelegt. Unsichere Treffer zeigt die Vorschau, die App rät nicht.
- Ausländische Turniere, die nicht im Kalender stehen, werden weiter von Hand angelegt.
- Liefert die Turniere für „Saisonplanung je Athlet“. Die Anmeldungen kämen weiter aus Spond.

**Geklärt am 27.12.2026 (Torsten):** Turnierplanung für alle aktiven Kaderathleten (auch SK und wer schon O19 ist), mit Turnieren bis U19 und O19. Zwei Stufen für Trainer: „Trainer“ sieht den Plan und merkt vor, „Verantwortlicher Trainer“ importiert zusätzlich und setzt Prioritäten. Prioritäten ändern auch die Vizepräsidenten. Veranstalter sind mehrfach auswählbar. BVBB-Turniere kommen über den DBV-Export. Listen anderer Webseiten erstellt Claude im Chat nach `claude/turnierliste-format.md`, höchstens einmal im Quartal. Beginn vor Stufe 2c, sobald der Plan freigegeben ist. Ohne Jahrgang bleibt die AK leer. Abnahme lokal.

**Nächster Schritt:** `claude/umsetzungsplan-turnierplanung.md` freigeben. Bei Widerspruch gilt der Plan. Einmal die BVBB-Turniere (großer Turnierkalender) exportieren und das Kürzel des Veranstalters nachtragen. Später: Erlaubnis und Hilfsprogramm zum Auslesen.

### Trainingsplanung mit Hallen

**Stand:** offen, nach Etappe 2 · aufgenommen 27.12.2026

**Worum es geht (Torsten):** Trainer erstellen die Trainingsplanung, Athleten können sie einsehen, Funktionäre haben lesende Rechte. Geplant werden kann über verschiedene Hallen.

**Prototyp (27.12.2026):** „Trainingsplanung Prototyp“, https://claude.ai/artifact/EhLAjqQ61qGDFAhK5j5y9n (nur für Torsten sichtbar). Alles erfunden, dient als Anschauung, nicht als Produktivcode. Zeigt:
- Wochenplan mit vier Hallen (Schule vormittags), sieben Gruppen, fünf Trainern, sortiert nach Halle, Trainer oder Gruppe, dazu Tagesplan und Auslastung.
- Wöchentliche Einheiten mit Schwerpunkt, Änderung oder Absage nur für eine Woche, ganze Woche absagen (Ferien).
- Hinweise: Trainer oder Gruppe doppelt eingeplant, zu wenig Felder, Halle nicht frei, weniger als 30 Minuten für den Hallenwechsel, kein Trainer.
- Turniere am Wochenende aus der Turnierplanung. Ansicht für Trainer (bearbeiten), Funktionär (lesen) und Athlet (nur eigene Gruppe).

**Papershift (Torsten, 27.12.2026):** Die Dienstpläne der Trainer werden heute in Papershift geplant. Die Trainingsplanung muss damit verbunden werden, damit nichts doppelt gepflegt wird.

Recherche (27.12.2026, Dokumentation der API v1.0 auf developers.papershift.com, nicht mit echtem Konto getestet):
- Schichten lassen sich je Standort und Zeitraum lesen, anlegen, ändern und löschen. Felder: Beginn, Ende, Arbeitsbereich, benötigte Personen, Notiz, Tags, sichtbar. 25 Schichten je Seite.
- Wer eingeteilt ist, muss je Schicht einzeln abgefragt werden. Zuweisen und Entfernen geht ebenfalls.
- Standorte, Arbeitsbereiche, Benutzer und Abwesenheiten sind ebenfalls abrufbar.
- Voraussetzung ist ein kostenpflichtiges API-Add-on. Schlüssel haben standardmäßig Lese- und Schreibrecht, das lässt sich bearbeiten. Webhooks und Abfragegrenzen sind auf den gelesenen Seiten nicht beschrieben.

Vorschlag (noch nicht entschieden):
- Papershift führt bei Trainer, Zeit und Ort. Die App liest nur und ergänzt Gruppe, Schwerpunkt, Felder und den Bezug zu Turnieren. In der App lassen sich übernommene Zeiten und Trainer nicht ändern.
- Abruf regelmäßig (zum Beispiel stündlich oder nachts) und per Knopf, die App zeigt „Stand“. Änderungen und gelöschte Schichten werden angezeigt, die Inhalte dazu gehen nicht verloren.
- Zuordnung einmalig einrichten: Arbeitsbereich oder Tag zu Halle und Gruppe, Papershift-Benutzer zu Betreuerliste.
- Der Schlüssel liegt nur in `config.php` auf dem Server, möglichst mit reinem Leserecht, nie im Chat oder im Repository.
- Abwesenheiten nur als „nicht verfügbar“ zeigen, nie Art, Titel oder Notiz. Mitarbeiterdaten: mit dem Verband klären.
- Erst wenn das läuft: Schreiben nach Papershift prüfen.

Zu klären: Ist das API-Add-on im Vertrag? Wie ist Papershift aufgebaut (Standort = Halle? Arbeitsbereich = Gruppe?)? Steht jedes Training als Schicht darin?

**Anforderung (Torsten, 27.12.2026):** mindestens drei Trainingsorte, darunter die Schule am Vormittag, 5 bis 8 Trainingsgruppen, etwa 5 Trainer.

**Vorschlag für den Zuschnitt (noch nicht entschieden):**
- Stufe 1: Hallenliste und Trainingstermine (Halle, Zeit, Gruppe, Trainer), auch als Serie mit Ausfällen. Trainer schreiben, Funktionäre lesen. Hinweis, wenn Halle oder Trainer doppelt belegt sind.
- Stufe 2: Zugang für Athleten, nur lesend. Setzt die echte Anmeldung und eine Rolle für Athleten voraus.
- Stufe 3: Trainingsinhalte (Schwerpunkte, Übungen), falls gewünscht.

**Zu bedenken:**
- Athleten haben heute keinen Zugang zur App. Ausgelegt ist sie auf 5 bis 7 Nutzer, mit den Athleten wären es etwa 60 mehr, viele davon minderjährig. Siehe „Bereiche für Verwaltung und Trainer/Athleten trennen“.
- Überschneidung mit Spond: Dort stehen heute Turniere und Lehrgänge. Termine sollen nicht doppelt gepflegt werden.
- Individuelle Pläne je Athlet sind persönliche Daten. Verletzungen oder Belastungswerte gehören nicht hinein.
- „Funktionär“ ist noch keine Rolle der App. Zu klären, wer gemeint ist (zum Beispiel der Prüfer).
- Verwandt mit „Saisonplanung je Athlet“: Beide könnten denselben Kalender nutzen.

**Nächster Schritt:** Mit Torsten klären, was „Planung“ umfasst (Termine und Hallen, Trainingsinhalte oder beides) und wie das Training heute geplant wird.

### Import aus Spond (Turniere, Lehrgänge, Anmeldungen)

**Stand:** offen, nach Etappe 2 · aufgenommen 26.11.2026

**Worum es geht:** Turniere und Lehrgänge stehen heute in Spond, und die Athleten melden sich dort an. Diese Daten sollen in die App kommen, damit Termine und Teilnehmer nicht doppelt gepflegt werden.

**Recherche (26.11.2026):**
- Spond bietet keine offene Schnittstelle für Dritte an. Direkte Anbindungen gibt es nur mit ausgewählten Partnerorganisationen.
- Offiziell möglich ist ein **Excel-Export**: je Event die Teilnehmerliste (Web: „…“ → „Export participant list“) und je Gruppe die Anwesenheitshistorie aller Events (Web: „…“ → „Download attendance history“). Die Historie enthält Name, Datum und Name des Events sowie Teilnahme, Warteliste, Einladung, Verspätung und entschuldigtes Fehlen. Veranstalter sind nicht enthalten. Für Kalenderdaten gibt es eine Synchronisation mit dem Kalender.
- Es gibt eine inoffizielle Python-Bibliothek (`spond` auf PyPI), die sich mit Benutzername und Passwort eines Spond-Kontos anmeldet. **Nicht empfohlen:** Zugangsdaten müssten auf dem Server liegen, und die Schnittstelle kann sich ohne Ankündigung ändern. (Das frühere Argument „kein SSH“ entfällt demnächst, die Empfehlung bleibt.)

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

**Stand:** eingeplant · aufgenommen 26.11.2026 · geändert 28.12.2026 (Torsten: passt zur Turnierplanung, daraus statt aus Spond) · Entwurf `superpowers/specs/2026-12-28-schulbefreiungen-design.md`, Plan `superpowers/plans/2026-12-28-schulbefreiungen.md`

**Worum es geht:** Aus den Terminen von Turnieren und Lehrgängen und den vorhandenen Spalten „Schule/Klasse/Lehrer“ und „Kontakt Schulbefreiungen“ erzeugt die App je Athlet ein Befreiungsschreiben als PDF (Name, Termin, Grund, Unterschrift des Verbands). Optional als Sammel-PDF je Veranstaltung.

**Warum:** Spart wiederkehrende Handarbeit, sobald Veranstaltungen und Teilnehmer in der App sind.

**Nächster Schritt:** Plan ist freigegeben, in Umsetzung. Vorlage des heutigen Schreibens besorgen (hält die Umsetzung nicht auf).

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
