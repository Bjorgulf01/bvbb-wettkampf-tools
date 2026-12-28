# Schulbefreiungen aus dem Turnierplan – Entwurf

Stand 28.12.2026 · Ansatz im Gespräch bestätigt vom Projektinhaber („passt so, arbeite es aus“, 28.12.2026) · Dieser Text wartet mit dem Pull-Request auf Freigabe.

**[Du]** = vom Projektinhaber gesagt oder bestätigt. **[Festlegung]** = meine Ergänzung beim Ausarbeiten, bitte prüfen.

## Ziel und Grund

Für vorgemerkte Athleten entsteht aus dem Turnierplan ein Schreiben an die Schule mit der Bitte um Befreiung, statt es jedes Mal von Hand zu schreiben. **[Du]** Turnier, Ort, Termin und Athleten sind mit der Turnierplanung schon in der App. Lehrgänge gehen auch, wenn sie im Plan von Hand angelegt sind.

## Ablauf

1. Turnier aufklappen, Schaltfläche „Schulbefreiungen“. **[Du]** Sie fehlt bei abgesagten Turnieren und solange niemand vorgemerkt ist. **[Festlegung]**
2. Es öffnet sich eine eigene Seite mit den Vorgemerkten (alle angekreuzt) und den Feldern „befreit von“ und „bis“. **[Du]** Vorgeschlagen sind der erste und der letzte Wochentag (Montag bis Freitag) innerhalb des Turniers, die Anreise ergänzt man von Hand. Liegt das Turnier nur am Wochenende, bleiben beide Felder leer, und die Seite weist darauf hin. Die Tage dürfen höchstens 14 Tage vor dem Beginn und 14 Tage nach dem Ende des Turniers liegen, das fängt Tippfehler im Datum ab. **[Festlegung]**
3. „Schreiben erstellen“ zeigt ein Blatt je Athlet. Wird danach oben etwas geändert, verschwinden die Blätter, damit nie ein veralteter Stand gedruckt wird. **[Festlegung]**
4. „Drucken / Als PDF speichern“ gibt alle Blätter zusammen aus, wie beim Plan für Eltern. **[Du]** Der Dateiname enthält das Turnier, aber keine Namen: `Schulbefreiung_JJJJ-MM-TT_Turniername`. **[Festlegung]**

## Das Schreiben

```
Badminton-Verband Berlin-Brandenburg e.V.                 [Logo]

An die Schulleitung
Musterschule, 8b, Frau Beispiel          (Feld „Schule/Klasse/Lehrer“, sonst leere Linie)

                                          Datum: 28.12.2026

Bitte um Befreiung vom Unterricht: Zoé Ankerlund

Sehr geehrte Damen und Herren,

Zoé Ankerlund ist vom Badminton-Verband Berlin-Brandenburg für folgende Veranstaltung vorgesehen:

  Veranstaltung   Muster-RLT U13/U15
  Ort             Übungshausen
  Termin          10.04.2027 – 11.04.2027

Wir bitten Sie, Zoé Ankerlund am Freitag, 09.04.2027, vom Unterricht zu befreien.

Vielen Dank für Ihre Unterstützung.

Mit freundlichen Grüßen

______________________________
Name, Funktion
```

- Mehrere Tage: „von Donnerstag, 08.04.2027, bis einschließlich Freitag, 09.04.2027,“.
- Fehlt der Ort, steht „steht noch nicht fest“.
- Auf dem Blatt stehen nie andere Athleten, keine Kontaktdaten, kein Geburtstag, kein Kaderstatus und nichts zu Gesundheit oder Anti-Doping.
- Fehlt die Schule, bleibt eine leere Linie zum Ausfüllen, und die Seite nennt die Betroffenen. **[Du]**
- Schule, Klasse und Lehrer kommen genau so, wie sie im freien Textfeld der Kaderliste stehen. Die App zerlegt den Text nicht. **[Festlegung]**
- Der Wortlaut ist ein Vorschlag. Eine Vorlage des heutigen Schreibens liegt nicht vor.

## Rechte und Datenschutz

- Zugriff hat zunächst nur der Administrator. Für andere Rollen entscheidet der Projektinhaber. **[Du]**
- Dafür gibt es ein eigenes Recht `calendar.school_letters` (`read`), nur für `admin`. **[Festlegung]** Es gibt genau ein privates Feld frei: `school`. Zusätzlich verlangt der Server `calendar` und `calendar.nominations` zum Lesen.
- Die Schule verlässt den Server nur für die ausgewählten, vorgemerkten Athleten und erst mit „Schreiben erstellen“. `school_contact` wird nicht ausgeliefert.
- Die Schreiben werden nicht gespeichert. Das Protokoll hält fest, wer sie für welches Turnier und für wie viele Athleten erstellt hat, ohne Namen und ohne Schule. **[Du]**

## Nicht enthalten

E-Mail an Schulen, Speichern oder Nachverfolgen der Schreiben, eingefügte Unterschrift, bearbeitbarer Wortlaut in der App, Schulferien und Feiertage, getrennte Felder für Schule und Klasse, unterschiedliche Tage je Athlet (dafür zweimal erstellen).

## Ansätze

| Ansatz | Vorteil | Nachteil |
|---|---|---|
| **A: Druckseite im Browser (gewählt)** | wie der Plan für Eltern, keine Bibliothek, alle Blätter in einem PDF | PDF entsteht über den Druckdialog |
| B: PDF auf dem Server | Datei direkt zum Herunterladen | braucht eine PDF-Bibliothek, gegen die Regel „keine Laufzeit-Abhängigkeiten“ |
| C: Word-Serienbrief mit Export aus der App | Wortlaut frei änderbar | Handarbeit bleibt, Schuldaten liegen als Datei herum |

**Recht: eigenes Recht statt der vorhandenen.** Die Alternative wäre, `player.private` und `calendar.nominations` zusammen zu verlangen. Dann wäre keine Migration nötig, aber auch eine Person mit den Rollen Trainer und Kaderpflege bekäme die Funktion. Außerdem ließe sie sich für andere Rollen nur zusammen mit allen Kontaktdaten freischalten.

## Offen beim Projektinhaber (hält die Umsetzung nicht auf)

1. Vorlage des heutigen Schreibens, ohne echte Namen: Wortlaut und Anschrift oder Kontakt des Verbands im Briefkopf.
2. Wer außer dem Administrator die Schreiben erstellen darf.
