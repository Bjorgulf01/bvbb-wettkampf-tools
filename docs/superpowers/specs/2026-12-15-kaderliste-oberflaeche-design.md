# Kaderliste: Oberfläche überarbeiten (Entwurf)

Stand 15.12.2026. Entstanden im Repository, nicht im Planungsprojekt. Vorschau der Varianten: Artefakt „Kaderliste – drei Varianten“ (Claude), gewählt ist Variante A mit der Seitenleiste aus Variante B.

## Anlass und Ziel

Fachlich passt die Kaderliste. Die Ansicht ist aber eine einzige Tabelle mit bis zu 27 Spalten. Gefiltert wird über sechs Auswahllisten, bearbeitet in einem Dialog, der die Liste verdeckt. Das ist zweckmäßig, aber für die Arbeit im Browser am PC nicht zeitgemäß. Ziel: Die Kaderpflege findet, vergleicht und pflegt Spieler schneller. Trainer und andere Rollen sehen eine aufgeräumte Liste.

## Ziele

- Weniger Spalten auf einmal. Ansichten (Reiter) zeigen jeweils nur zusammengehörige Spalten.
- Häufige Filter (Kaderstatus, AK) mit einem Klick statt über Auswahllisten.
- Bearbeiten in einer Seitenleiste rechts. Die Liste bleibt sichtbar, man kann von Spieler zu Spieler weiterblättern.
- Moderneres, ruhigeres Erscheinungsbild im Stil der Startseite (Kacheln, die dem Projektinhaber gefallen).

## Nicht-Ziele

- Keine Optimierung für Tablet oder Telefon (Aussage des Projektinhabers). Die Seite darf dort nur nicht kaputtgehen.
- Turnierabrechnung, Startseite, Reiter „Vereine“ und „Betreuer“, Import-Vorschau und Datenprüfung bleiben, wie sie sind. Die Turnierabrechnung kommt später dran.
- Keine Änderung am Server, an der Schnittstelle oder an den Rechten.

## Anti-Ziele (wäre ein Fehlschlag, auch wenn es läuft)

- Eine Rolle sieht ein Feld, das sie heute nicht sieht. Ansichten und Seitenleiste zeigen nur Schlüssel aus der Antwort von `GET /api/players`, bearbeitbar nur, was `write_fields` erlaubt (wie heute).
- Ein Feld geht verloren: Jede lesbare Spalte muss in mindestens einer Ansicht vorkommen.
- Ein Framework oder eine neue Laufzeit-Abhängigkeit kommt dazu.
- Der Export ändert sich unbemerkt.

## Rahmen

- Reines JavaScript wie bisher (`public/js/roster.js`, `roster-view.js`, `public/css/app.css`). Kein Build-Schritt.
- Hell und dunkel: Neue Regeln nutzen die vorhandenen CSS-Variablen.
- Bedienbar mit der Tastatur, Fokus sichtbar, Ampel nie nur über die Farbe (Punkt und Wort wie heute).
- Prüfung über den Rauchtest (`tools/ui-smoke/smoke.py`) und die Checkliste (`tests/ui-checklist.md`). Beide müssen angepasst werden.

## Ansätze

| Ansatz | Stärke | Schwäche |
|---|---|---|
| A: Tabelle mit Ansichten, Klick-Filtern und Seitenleiste | Übersicht und Vergleich bleiben, kleinster Umbau | Breite Ansichten brauchen weiter waagerechtes Scrollen |
| B: Liste links, Akte rechts | Sehr bequem für einzelne Personen | Spieler untereinander vergleichen geht schlecht |
| C: Karten, gruppiert | Schöner Überblick für Trainer | Für die Datenpflege ungeeignet |

**Gewählt (Projektinhaber, 15.12.2026): A, bearbeitet wird in der Seitenleiste mit den Abschnitten aus B.**

## Gestaltung

### 1. Kopfbereich

Überschrift „Spieler“, daneben die Zählung „{n} von {m} Spielern“. Rechts Jahr, Import, Datenprüfung, Export und als hervorgehobene Schaltfläche „Neuer Spieler“. Schaltflächen erscheinen nach denselben Rechten wie heute. Die Reiter Spieler, Vereine und Betreuer darüber bleiben.

### 2. Ansichten

Reiterleiste über der Tabelle. Name und Vorname stehen in jeder Ansicht vorn und bleiben beim waagerechten Scrollen stehen.

| Ansicht | Spalten (nur soweit lesbar) |
|---|---|
| Übersicht (Standard) | AK, Kaderstatus, Verein, Kürzel, Bundesland, Jahrgang, m/w, SpoMed (Ampel), Anti Doping (Ampel), Status |
| Kontakte | E-Mail 1, E-Mail 2, Telefon Spieler, Telefon Mutter, Telefon Vater |
| Schule & Training | Schule/Klasse/Lehrer, Kontakt Schulbefreiungen, Trainingsort, Trainer Mail/Verein |
| Gesundheit | SpoMed (Ampel), SpoMed, Anti Doping (Ampel), Anti Doping |
| Alle Spalten | alle lesbaren Spalten in der heutigen Reihenfolge (wie die Tabelle heute) |

- Ein Reiter erscheint nur, wenn die Rolle mindestens eine seiner Spalten (außer Name und Vorname) lesen darf. Bleibt außer „Alle Spalten“ nur eine Ansicht übrig, entfällt die Reiterleiste.
- Spalten, die in keiner Ansicht stehen (heute Nummer, nuLiga-ID, Geburtstag, T-Shirt-Größe, künftig neue Felder), erscheinen unter „Alle Spalten“ und in der Seitenleiste. Damit geht kein Feld verloren.
- Die gewählte Ansicht bleibt erhalten, solange die Seite offen ist (wie Filter und Sortierung), sie wird nicht dauerhaft gespeichert.

### 3. Filter

- Suche (Name oder Vorname, Teiltext) wie heute.
- **Kaderstatus und AK als Schaltflächen.** Mehrfachauswahl: Innerhalb einer Gruppe gilt „oder“ (LK oder SK), zwischen den Gruppen „und“. Keine Auswahl heißt „alle“. Es erscheinen nur vorkommende Werte in fachlicher Reihenfolge, dazu „(leer)“, wenn es leere Werte gibt.
- **Verein, Jahrgang, m/w** bleiben Auswahllisten (viele Werte), kleiner gesetzt in derselben Zeile.
- **Status** als Umschalter „aktiv | passiv | alle“, Standard „aktiv“.
- „Filter zurücksetzen“ wie heute. Filter nur für lesbare Spalten (wie heute, K21).

Die Mehrfachauswahl ist neu (heute ein Wert je Filter). Sie folgt aus den Klick-Schaltflächen.

### 4. Tabelle

- Kopfzeile bleibt beim Scrollen stehen. Sortieren per Klick auf den Spaltenkopf wie heute (▲ ▼, Tastatur, leere Werte am Ende).
- Ruhigere Zeilen: mehr Abstand, nur waagerechte Linien, Hervorhebung beim Überfahren, gewählte Zeile farbig. Passive Spieler grau.
- Kaderstatus als farbiges Kürzel, Ampel als Punkt mit Wort (wie heute).
- Klick auf eine Zeile öffnet die Seitenleiste. Für die Tastatur ist der Name eine Schaltfläche. Die Spalte „Bearbeiten“ entfällt.
- Sprung aus der Datenprüfung: Zeile hervorheben, hinscrollen und die Seitenleiste öffnen.

### 5. Seitenleiste

Ersetzt den Dialog beim Bearbeiten und bei „Neuer Spieler“.

- Rechts neben der Tabelle, etwa 400 px breit, eigene Scrollleiste. Die Tabelle wird schmaler, nichts wird verdeckt.
- Kopf: Name, darunter AK, Kaderstatus, Verein (Bundesland). Schließen (✕, auch mit Esc), „Vorheriger“ und „Nächster“ in der aktuell gefilterten und sortierten Liste.
- Abschnitte wie in Variante B: Stammdaten, Kader & Training, Kontakte, Schule, Gesundheit. Jeder Abschnitt zeigt nur Felder aus der Antwort, leere Abschnitte entfallen.
- Bearbeitbar sind nur Felder aus `write_fields`. Die übrigen lesbaren Felder stehen als Text daneben. Rollen ohne Schreibrecht (zum Beispiel Trainer) bekommen die Seitenleiste nur zum Lesen.
- Unverändert übernommen: Hinweis „Nur Datum und Status eintragen, keine Befunde oder medizinischen Angaben.“ an beiden Gesundheitsfeldern, Sperre des Jahrgangs bei gesetztem Geburtstag, nur geänderte Felder werden geschickt, Fehler am Feld markiert, Auswahl Kaderstatus wie heute (K15).
- Fußleiste bleibt sichtbar: „Abbrechen“ und „Speichern“. Nach dem Speichern bleibt die Leiste offen und meldet „Gespeichert.“. Filter und Sortierung bleiben (K19).
- Ungespeicherte Änderungen: Beim Wechsel zu einem anderen Spieler oder beim Schließen kommt die Rückfrage „Änderungen verwerfen?“.

### 6. Erscheinungsbild

Weiße Flächen mit runden Ecken (wie die Kacheln der Startseite), ruhigere Linien, Akzentfarbe wie bisher. Schrift und Farbvariablen der App bleiben, damit Kaderliste und übrige Seiten zusammenpassen.

### 7. Was gleich bleibt

- Export: alle lesbaren Spalten in der heutigen Reihenfolge, angezeigte Zeilen in angezeigter Reihenfolge (E1), **unabhängig von der gewählten Ansicht**. So bleibt die Datei wie gewohnt.
- Import mit Vorschau, Datenprüfung, Jahr-Auswahl, Reiter Vereine und Betreuer.

## Rechte und Datenschutz

Keine Änderung am Server. Die Oberfläche zeigt weiterhin nur, was die Antwort enthält. Die Ansichten blenden nur aus und geben nichts frei. Rohtexte zu SpoMed und Anti Doping erscheinen nur, wenn sie geliefert werden (Kaderpflege, Admin).

## Prüfung

- Rauchtest: Ansichten je Rolle (welche Reiter, welche Spalten), Klick-Filter mit Mehrfachauswahl und Zählung, Seitenleiste öffnen, speichern (nur geänderte Felder), weiterblättern, Rückfrage bei ungespeicherten Änderungen, Lesemodus für Trainer, Export unverändert.
- Die Prüfungen, die heute Dialog, „Bearbeiten“ und `.filters label` voraussetzen, werden umgestellt.
- Checkliste: K1, K6, K11, K15, K19 bis K22 und D2 anpassen, neue Punkte für Ansichten und Seitenleiste.
- Reine Funktionen (Spalten je Ansicht, Mehrfachfilter) liegen in `roster-view.js` ohne DOM-Zugriffe und werden über den Rauchtest geprüft.

## Dem Umsetzenden überlassen

Genaue Abstände, Farben der Kaderstatus-Kürzel (Kontrast mindestens 4,5:1 hell und dunkel), Breite der Seitenleiste, Aufteilung in Dateien.

## Von Claude festgelegt (bitte prüfen)

1. Ansicht „Alle Spalten“ als Rückfallebene und Ort für Nummer, nuLiga-ID, Geburtstag, T-Shirt-Größe.
2. Mehrfachauswahl bei Kaderstatus und AK.
3. Status als Umschalter statt Auswahlliste.
4. Export unabhängig von der Ansicht (wie heute).
5. Seitenleiste auch zum Lesen für Rollen ohne Schreibrecht.
6. Kein Hinweis „Verein nicht in der Vereinsliste“ in der Zeile (war nur in der Vorschau). Das meldet weiter die Datenprüfung.
7. Schrift bleibt wie in der übrigen App.
