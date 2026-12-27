# Turnierliste: festes CSV-Format und Anleitung

Festgelegt am 27.12.2026 mit Torsten. **Format-Kennung: `BVBB-Turnierliste-1`**

**Wofür:** Turniere von Webseiten ohne brauchbaren Export (heute Badminton Europe, später weitere) kommen immer in diesem Format in die Turnierplanung. Claude erstellt die Datei im Projekt-Chat, höchstens einmal im Quartal. Der DBV-Kalender hat einen eigenen Export und braucht dieses Format nicht.

**So fragt man danach:** „Erstelle die Turnierliste für Badminton Europe 2027 nach `claude/turnierliste-format.md`.“

## 1. Datei

- Name: `turnierliste_<QUELLE>_<JAHR>_<STAND als JJJJ-MM-TT>.csv`, zum Beispiel `turnierliste_BEC_2027_2026-12-27.csv`
- UTF-8 mit BOM (damit Excel die Umlaute zeigt), Trennzeichen `;`, eine Kopfzeile. Werte mit `;` oder `"` stehen in Anführungszeichen, `"` darin wird verdoppelt.
- Eine Datei enthält genau eine Quelle.
- Kopfzeile, genau so und in dieser Reihenfolge:

`Format;Quelle;Stand;Kennung;Name;Beginn;Ende;Ort;Land;Veranstalter;Kategorie;Bereich;Altersklassen;Meldeschluss;Abgesagt;Turnier-Link;Ausschreibung-Link`

## 2. Spalten

| Spalte | Pflicht | Inhalt |
| --- | --- | --- |
| Format | ja | immer `BVBB-Turnierliste-1`, in jeder Zeile. Daran erkennt die App die Datei |
| Quelle | ja | Kürzel der Webseite, 2 bis 20 Großbuchstaben oder Ziffern. Vergeben: `BEC` = Badminton Europe. Nicht erlaubt: `DBV`, `MANUAL` |
| Stand | ja | Tag des Auslesens, `TT.MM.JJJJ` |
| Kennung | wenn vorhanden | eindeutige Nummer der Quelle, höchstens 64 Zeichen, in Großbuchstaben. Muss bei jedem Auslesen gleich bleiben |
| Name | ja | wie auf der Webseite, ohne „(CANCELLED)“ |
| Beginn, Ende | ja | `TT.MM.JJJJ` |
| Ort | nein | nur der Ort, leer wenn unbekannt |
| Land | nein | auf Deutsch, zum Beispiel `Tschechien` |
| Veranstalter | ja | zum Beispiel `Badminton Europe` |
| Kategorie | nein | Turnierstufe wie auf der Webseite |
| Bereich | ja | `Jugend`, `Erwachsene`, `Senioren`, `Para` oder `unklar` |
| Altersklassen | nein | mit `/` getrennt, zum Beispiel `U11/U13/U15`. Erlaubt: U09, U11, U13, U15, U17, U19, U22, O19, O35. Leer, wenn sie nicht eindeutig ist. Nicht raten |
| Meldeschluss | nein | `TT.MM.JJJJ` |
| Abgesagt | ja | `ja` oder `nein` |
| Turnier-Link, Ausschreibung-Link | nein | vollständige Adresse mit `https://` |

Ändert sich etwas an den Spalten, bekommt das Format eine neue Nummer (`BVBB-Turnierliste-2`), und die App muss angepasst werden. Die Datei enthält alle Turniere der Quelle, die App übernimmt nur, was zur Turnierplanung gehört: Turniere bis U19 und O19. `Erwachsene` ohne Altersklasse zählt die App als O19, `Senioren`, `Para` und `unklar` überspringt sie.

## 3. Badminton Europe auslesen (`BEC`)

- Seite: https://badmintoneurope.com/web/corporate/calendar (Bereich „Corporate“). **Nicht** `/calendar`, dort fehlen fast alle Jugendturniere.
- Die Daten erscheinen erst im Browser. Cookies ablehnen.
- **Monat für Monat** durchgehen und in jedem Monat alle Seiten aufrufen. Die gefilterte Jahresliste ließ am 27.12.2026 beim Blättern 3 von 30 U19-Turnieren aus.
- Turniere am Monatswechsel stehen in beiden Monaten. Doppelte über die Kennung entfernen.
- Kennung = `tournament_code` im Link „Tournament details“. Turnier-Link = dieser Link.
- Altersklassen: Stufe „Junior International …“ ergibt `U19`. Sonst aus dem Namen (`U17`, `U11-U15` ergibt `U11/U13/U15`). „Youth“ ohne Angabe bleibt leer.
- Bereich: `Para` nach der Stufe. `Jugend` bei „Junior …“ als Stufe oder `U11` bis `U19` oder „Youth“ im Namen. `Senioren` bei „Senior“ oder „Masters“ im Namen ohne Stufe. `Erwachsene` bei den übrigen Stufen und Europameisterschaften. Sonst `unklar`.
- Meldeschluss steht nicht in der Übersicht und bleibt leer.

## 4. Prüfen vor der Übergabe

- Jede Kennung kommt nur einmal vor, kein Ende liegt vor dem Beginn.
- Zahl der Turniere je Monat mit der Webseite vergleichen.
- Zahl der Turniere mit der letzten Liste vergleichen und größere Abweichungen erklären.
- Turniere mit Bereich `unklar` und Jugendturniere ohne Altersklasse im Chat nennen.

**Vergleichswerte für 2027, Stand 27.12.2026:** 131 Turniere (Januar bis Dezember: 8, 6, 17, 19, 13, 16, 4, 7, 8, 16, 11, 6). Bereich: 64 Jugend, 47 Erwachsene, 10 Senioren, 8 Para, 2 unklar. Jugend: 30 U19, 22 U17, 2 U15, 2 U11 bis U15, 8 ohne Altersklasse.

## 5. Weitere Webseite

1. Neues Kürzel in Abschnitt 2 eintragen.
2. Neuen Abschnitt wie 3 schreiben: Adresse, Weg, Fallen, Regeln für Kennung und Altersklassen.
3. Beispiel erstellen und prüfen. An der App muss nichts geändert werden.

## 6. Offen

Torsten geht davon aus, dass die Seiten ausgelesen werden dürfen. Die ausdrückliche Erlaubnis und ein eigenes Hilfsprogramm werden später geklärt.
