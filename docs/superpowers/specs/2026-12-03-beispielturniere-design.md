# Beispielturniere für Ausprobieren und erste Nutzertests

Stand 03.12.2026, entstanden im Gespräch mit dem Projektinhaber (Claude Code, Windows-PC). Kurzer Entwurf.

## Absicht

Der Projektinhaber will die Turnierabrechnung selbst ausprobieren und mit ersten Testpersonen durchspielen, lokal und auf dem Test-Webspace. Dafür fehlen Turniere mit realistischem Umfang. Drei erfundene Beispielturniere sollen den Alltag zeigen und je eine Testaufgabe tragen.

**Ziele**
- Drei Turniere in unterschiedlichen Ständen, lokal und auf dem Test-Webspace gleich.
- Vor jeder Testrunde lässt sich der Ausgangsstand wiederherstellen.
- Umfang und Fälle wie in echten Abrechnungen.

**Nicht-Ziele**
- Kein Weg über die Anwendung selbst (keine Schaltfläche „Beispieldaten laden“), nichts im Paket.
- Keine Stufe 2c (Bestätigung, Prüfung, Sperre). Alle Turniere bleiben in `planning`.

**Anti-Ziele** (wäre ein Fehlschlag, auch wenn es technisch läuft)
- Echte Personendaten im Repository. Die Vorlagen (drei echte Abrechnungen aus 2026, liegen nur beim Projektinhaber) enthalten Namen von Kindern. Übernommen werden nur Aufbau, Größenordnung und typische Fälle, nie Namen, Vereinszuordnungen einzelner Personen oder Beträge eins zu eins.
- Beispieldaten im Echtbetrieb.
- Gelöschte oder veränderte Spieler, Vereine oder Einstellungen auf dem Webspace.

## Vorgehen (gewählt: Weg A)

Erwogen:
- **A: eine SQL-Datei** `testdata/beispielturniere.sql`, per phpMyAdmin auf dem Webspace eingespielt, lokal von `seed-preview.php` ausgeführt. **Gewählt vom Projektinhaber (03.12.2026).** Einfach, keine neuen Werkzeuge, auf beiden Seiten dieselbe Datei.
- B: ein PHP-Generator, der die SQL-Datei aus einer Beschreibung erzeugt. Bequemer zu ändern, aber ein Werkzeug mehr; bei drei Turnieren nicht lohnend.
- Verworfen: Laden über die Anwendung oder als Migration, weil es dann im Echtbetrieb mitkäme.

## Die drei Turniere

Alle Namen erfunden, Athleten aus der erfundenen Testkaderliste (`testdata/Testkaderliste_fiktiv.xlsx`). Titel beginnen mit „Beispiel: “.

1. **Frisch geplant** (Vorbild: Ranglistenturnier U11–U13, 3 Tage, rund 11 Athleten). Termin in der Zukunft (Anfang 2027). Zwei Betreuer, davon einer die Testperson „Tina Training“. Erst vier Athleten, keine Ausgaben, Eigenanteil 150 €. Testaufgabe: Athleten nachtragen, Ausgaben erfassen.
2. **Fertig erfasst** (Vorbild: internationales Jugendturnier, 4 Tage, Ausland). Termin in der Vergangenheit (2026). Drei Betreuer, sieben Athleten, davon ein Geschwisterkind, Eigenanteil 250 €, rund 20 Ausgaben mit allen Kostenpunkten, überwiegend Kreditkarte, zwei Betreuer mit kleinen privaten Auslagen (ergibt zwei Erstattungen), Athleten aus Berlin und Brandenburg. Testaufgabe: Abrechnung und Erstattungen nachvollziehen, Druckansicht.
3. **Mit Stolpersteinen** (Vorbild: Ranglistenturnier U15/U17, 3 Tage, ein Betreuer). Termin in der Vergangenheit (2026). Eigenanteil 150 €, Vorschuss in bar am Betreuer (100 €, Automatengebühren als Ausgabe), eine Absage, ein Athlet ohne Verein (zählt nicht, Warnung „ohne Bundesland“), am Turnier kein Satz für „anderer Landesverband“ (`guest_pct` leer). Testaufgabe: Warnungen finden, den Athleten aus dem unbekannten Verein („Lindemann, Yara“) als Gast nachtragen (die Oberfläche fragt den Betrag ab), Vorschuss und Erstattung prüfen.

## Festlegungen

- **Wiederholbar:** Die Datei löscht zuerst die drei Turniere über ihre genauen Titel (Betreuer, Athleten, Ausgaben, Einnahmen fallen per `ON DELETE CASCADE` mit) und legt sie neu an. Andere Turniere bleiben unberührt.
- **Spieler:** über Name und Vorname aus der Testkaderliste gesucht. Gibt es den Spieler (Webspace nach dem Import der Testkaderliste), wird er genommen. Fehlt er (lokal), legt die Datei ihn mit den Grundfeldern an (Name, Vorname, Verein als Text, `club_id` über Vereinsname oder Alias, m/w, Jahrgang, Kaderstatus). Spieler werden nie gelöscht oder geändert.
- **Betreuer:** über Name gesucht, sonst angelegt. Betreuer werden nie gelöscht.
- **Testpersonen:** Fehlen die Benutzer `test:trainer` und `test:trainer-kaderpflege`, legt die Datei sie mit ihren Rollen an (wie `seed-preview.php`). Die Betreuerin „Training, Tina“ wird mit `test:trainer` verknüpft, wenn dieser Benutzer noch mit keinem Betreuer verknüpft ist. So sieht die Testperson Trainer ihre Turniere.
- **Sätze:** Turniere 1 und 2 übernehmen Geschwisterkind und Absage aus `fee_settings`, Turnier 3 setzt `guest_pct` am Turnier leer. `fee_settings` selbst wird nicht geändert.
- **Kein Eintrag im Änderungsprotokoll** (wie die Migration 003). Das steht im Kopf der Datei.
- **Eine Transaktion**, nur Datenänderungen. Ein Fehler lässt alles unverändert.
- **Lokal:** `seed-preview.php` spielt die Datei nach dem bisherigen Inhalt ein, aber nicht mit `--ohne-spieler` (der Rauchtest erwartet beim Import 59 neue Spieler).
- **Webspace:** Hinweis in der Datei und in `README.md`: nur auf dem Test-Webspace, erst nach dem Import der Testkaderliste und der Migration 006.

## Dem Umsetzer überlassen

- Die genauen erfundenen Beträge, Daten und Beschreibungen, in der Größenordnung der Vorlagen.
- Welche Athleten aus der Testkaderliste in welches Turnier kommen (passende Altersklassen, Mischung Berlin und Brandenburg).
- Die Tests: Die Datei läuft zweimal hintereinander gegen die Test-Datenbank ohne Fehler und ohne doppelte Spieler, Betreuer oder Benutzer; die Abrechnung von Turnier 2 und 3 ergibt die im Plan festgehaltenen Summen; ein Turnier mit anderem Titel bleibt erhalten.
