# Checkliste Oberfläche (Task 11, ergänzt um „Kaderliste rund machen“)

Durchführung mit der lokalen Vorschau und erfundenen Daten:

1. `docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/dev-env/seed-preview.php` (löscht die Test-Datenbank dieses Rechners und legt erfundene Vereine an)
2. `docker compose -f tools/dev-env/docker-compose.dev.yml up web`, dann http://localhost:8080
3. Als `Ada Verwaltung` (admin) `testdata/Testkaderliste_fiktiv.xlsx` importieren, danach die Rollen durchgehen.

Jeder Punkt in Firefox und Safari. Für „Netzwerk“ die Entwicklerwerkzeuge öffnen (Antwort von `GET /api/players`).

## Anmeldung und Sitzung

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| A1 | Seite ohne Sitzung öffnen | Anmeldeseite mit den Testpersonen und ihren Rollen, Hinweis „Testanmeldung“ | | |
| A2 | Testanmeldung ausgeschaltet (`test_auth` false) | keine Personenliste, nur der Hinweis, dass die Anmeldung über den Anmeldedienst folgt | | |
| A3 | Als Person anmelden | Startseite mit Name und Rollen oben rechts | | |
| A4 | Abmelden | zurück zur Anmeldeseite; „Zurück“ im Browser zeigt keine Daten | | |
| A5 | Sitzung im Hintergrund beenden (zweiter Tab abmelden), dann im ersten Tab etwas laden | Anmeldeseite statt Fehlermeldung | | |
| A6 | Als `ohne-rolle` anmelden | Startseite ohne aktive Kachel, Hinweis „Keine Rolle zugewiesen“ | | |

## Startseite

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| S1 | admin | Turniere, Turnierplanung, Kaderliste und Verwaltung aktiv; Jahresübersicht, NADA/Sportmedizin gesperrt mit „folgt“ | | |
| S2 | `trainer` (coach), `basis`, `pruefer`, `nada` | Kaderliste aktiv, Verwaltung nur für `pruefer` (nur Protokoll) | | |

## Kaderliste

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| K1 | admin oder `kaderpflege` | unter „Alle Spalten“ alle Spalten (auch Kontakt, Schule, SpoMed, Anti Doping), AK und Ampel; Schaltflächen Import, Datenprüfung, Export, Neuer Spieler; Klick auf eine Zeile öffnet den Spieler | | |
| K2 | `trainer` (coach) | in Tabelle **und** Netzwerk-Antwort kein Kontaktfeld (keine E-Mail, kein Telefon, keine Schule, kein SpoMed-/Anti-Doping-Text), nur Ampel; keine Schaltflächen Neuer Spieler, Import, Datenprüfung; Reiter Übersicht, Schule & Training, Gesundheit, Alle Spalten | | |
| K3 | `basis` | nur Name, Vorname, Verein, Vereinskürzel; keine AK, keine Ampel; keine Reiterleiste | | |
| K4 | `trainer-kaderpflege` (zwei Rollen) | wie Kaderpflege | | |
| K5 | Spalten | Name und Vorname vorn, dann die Spalten der Ansicht; unter „Alle Spalten“ die übrigen in der Reihenfolge der Kaderliste; Spalten entstehen aus der Antwort, nicht aus einer festen Liste | | |
| K6 | Filterleiste: Suche (Name oder Vorname, Teiltext), AK und Kaderstatus (Schaltflächen), Jahrgang, Verein, m/w (Auswahl), Status (aktiv, passiv, alle) | Liste filtert ohne neue Anfrage; Filter wirken zusammen; Zählung „{n} von {m} Spielern“ stimmt; Standard für Status ist „aktiv“; Schaltflächen und Auswahl zeigen nur vorkommende Werte, dazu, falls vorhanden, „(leer)“ | | |
| K7 | Jahr ändern (zum Beispiel 2028) | AK wird neu berechnet (Jahrgang 2015: 2026 U13, 2028 U15) | | |
| K8 | Zeile anklicken, in der Seitenleiste ein Feld ändern, speichern | Leiste bleibt offen und meldet „Gespeichert.“; Wert bleibt nach dem Neuladen; im Protokoll steht nur der Feldname | | |
| K9 | Seitenleiste: SpoMed oder Anti Doping | deutlicher Hinweis „Nur Datum und Status eintragen, keine Befunde oder medizinischen Angaben.“ | | |
| K10 | Seitenleiste: ungültiger Wert (Nummer „abc“) | Meldung am Feld, nichts gespeichert | | |
| K11 | „Neuer Spieler“ ohne Nachname | Seitenleiste „Neuer Spieler“; Meldung, nichts gespeichert, Leiste bleibt offen | | |
| K12 | Umlaute und ß (Müßig, Grünwald) | korrekt in Tabelle, Bearbeiten und Export | | |
| K13 | Spaltenköpfe | „Geburtstag“ (Anzeige `TT.MM.JJJJ`) statt „JG (Datum)“; keine Spalte „AK (Liste)“; Spieler ohne Jahrgang haben keine AK | | |
| K14 | Schrift | Inhalt und Überschriften eine Stufe größer als bisher (Tabelle 13,5 statt 12 px); auf dem iPad quer scrollt die Tabelle weiter waagerecht, nichts überlappt | | |
| K15 | Seitenleiste: Kaderstatus | Auswahl leer, NK1, NK2, LK, SK in dieser Reihenfolge; ein anderer gespeicherter Wert bleibt als zusätzliche Option erhalten | | |
| K16 | Seitenleiste: Geburtstag eintragen, dann leeren | mit Geburtstag ist der Jahrgang gesperrt, zeigt dessen Jahr und den Hinweis „wird aus dem Geburtstag übernommen“; geleert sofort wieder bearbeitbar; Speichern schickt den gesperrten Jahrgang nicht mit | | |
| K17 | Klick auf eine Spaltenüberschrift, zweiter Klick | sortiert aufsteigend (▲), dann absteigend (▼); Standard Name, dann Vorname; mit der Tastatur bedienbar; Umlaute richtig (Müßig vor Özdemir vor Weißkopf); AK U09 bis O19, Kaderstatus NK1, NK2, LK, SK; leere Werte in beiden Richtungen am Ende | | |
| K18 | „(leer)“ bei Jahrgang oder AK | zeigt die Spieler ohne Jahrgang (Datenprüfung: `missing_birth_year`) | | |
| K19 | Filter gesetzt, Spieler in der Seitenleiste bearbeiten und speichern (zum Beispiel bei Status „aktiv“ auf passiv setzen) | Filter, Sortierung und Ansicht bleiben; der Spieler verschwindet aus der Tabelle, bleibt in der Seitenleiste offen; Zählung sinkt um 1 | | |
| K20 | „Filter zurücksetzen“ | keine Schaltfläche bei AK und Kaderstatus gedrückt, Auswahllisten auf „alle“, Status auf „aktiv“, Suche leer; die Ansicht bleibt | | |
| K21 | `trainer` und `basis` | Filter nur für sichtbare Spalten: `trainer` alle außer privaten (es gibt keinen Filter für Geburtstag), `basis` nur Suche und Verein | | |
| K22 | iPad | Filterleiste bricht um und bleibt bedienbar (kein Tablet-Ziel, nur nichts kaputt) | | |
| K24 | Reiter Übersicht, Kontakte, Schule & Training, Gesundheit, Alle Spalten | jede Ansicht zeigt nur ihre Spalten; nur Reiter mit lesbaren Spalten; die Ansicht bleibt bei Filter, Sortierung und Speichern erhalten; Name und Vorname bleiben beim waagerechten Scrollen stehen | | |
| K25 | AK U13 und U15 anklicken, dann Kaderstatus LK | zeigt Spieler mit U13 oder U15 und LK; erneuter Klick hebt die Auswahl auf; „(leer)“ lässt sich mit anderen Werten kombinieren | | |
| K26 | Seitenleiste | Abschnitte Stammdaten, Kader & Training, Kontakte, Schule, Gesundheit (nur mit Inhalt); „Vorheriger“ und „Nächster“ folgen der angezeigten Liste; geänderter Wert und Wechsel zu einem anderen Spieler, ✕, Esc oder „Neuer Spieler“: Rückfrage „Änderungen verwerfen?“, „Abbrechen“ behält den Wert; `trainer` und `basis` sehen die Leiste nur zum Lesen, ohne „Speichern“; „Neuer Spieler“ mit Name und Vorname legt den Spieler an und zeigt ihn (Doppelklick auf „Speichern“ legt ihn nur einmal an); dieselbe Rückfrage beim Wechsel des Jahres, bei „Übernehmen“ im Import und beim Wechsel auf eine andere Seite; Esc schließt auch, wenn der Fokus in der Tabelle steht; mit der Tastatur: Enter auf dem Namen öffnet die Leiste mit Fokus auf der Überschrift, „Nächster“ lässt sich mehrmals drücken, Schließen gibt den Fokus an den Namen zurück | | |

## Import

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| I1 | `Testkaderliste_fiktiv.xlsx` wählen | Vorschau ohne Speichern: 59 neu, 0 geändert, übersprungen „Lübbe, Arvid“ (doppelt in der Datei) und die Platzhalterzeile; Befunde wie im Blatt „Hinweise“ (ohne `health_note_unclear`; seit „Kaderliste rund machen“ kein `ak_mismatch` mehr, Fuchsberger, Henri und Dreher, Nils mit leerer AK) | | |
| I2 | Hinweis im Import | „Nur Datum und Status eintragen, keine Befunde oder medizinischen Angaben.“ | | |
| I3 | „Übernehmen“ | Liste zeigt 59 Spieler; Jahrgänge aus der Spalte JG stimmen (Aberle, Britta: 2005) | | |
| I4 | dieselbe Datei erneut, Vorschau | 0 neu, 59 geändert, nichts doppelt angelegt | | |
| I5 | Datei ohne Kopfzeile „Name“/„Vorname“, mit fehlender oder zusätzlicher Spalte (A bis V), oder keine Excel-Datei | verständliche Meldung mit der abweichenden Spalte, keine Anfrage an den Server | | |
| I6 | Vorschau abbrechen | nichts gespeichert | | |
| I7 | Import der Testkaderliste (Netzwerk: `POST /api/players/import`) | Antwort 200, keine 403; die Zeilen enthalten kein `list_ak` (die Spalte AK wird wie „Alter“ nicht übernommen) | | |

## Datenprüfung und Export

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| D1 | Datenprüfung öffnen | Befunde mit deutschem Text, Name und Detail (zum Beispiel „Verein nicht in der Vereinsliste (Neuer Verein e.V.)“); kein Befund zur AK aus der Liste | | |
| D2 | Klick auf einen Befund | springt zum Spieler, hebt die Zeile hervor und öffnet ihn in der Seitenleiste | | |
| E1 | Export (auch mit gesetztem Filter und anderer Sortierung) | `.xlsx` mit genau den angezeigten Zeilen in der angezeigten Reihenfolge und allen lesbaren Spalten in der Reihenfolge der Kaderliste mit deutschen Überschriften, unabhängig von der gewählten Ansicht; coach-Export enthält keine Kontaktfelder und keinen Geburtstag | | |

## Vereine

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| V1 | Reiter „Vereine“ als `trainer` | Liste nur lesend | | |
| V2 | als `kaderpflege`: Bundesland, Kürzel, Aliasnamen ändern, Verein anlegen, auf inaktiv setzen | gespeichert; kein Löschen möglich | | |
| VN1 | als `kaderpflege`: Verein ohne Vereinsnummer anlegen, dann mit vergebener, dann mit freier Nummer | Meldung und markiertes Feld; „schon vergeben“; gespeichert, die Nummer bleibt änderbar; nach einem Import, der den Verein findet, ist sie nur noch Text | | |
| V3 | Alias „Neuer Verein e.V.“ beim passenden Verein eintragen | Befund `unknown_club` für Lindemann, Yara verschwindet | | |
| N1 | als `kaderpflege`: „Vereine aus nuLiga importieren“, Datei `tests/fixtures/nuliga/vereine-test.csv` | Vorschau: 9 neu, 2 geändert, 0 unverändert, 2 übersprungen; Umlaute richtig („Köpenicker“, „Weißensee“); Zeilen mit Zeilennummer und Grund; Hinweise (verknüpft, Nummer gebildet, Alias-Konflikt) | | |
| N2 | dabei Netzwerk-Tab: Anfrage an `/api/clubs/import` | enthält weder `DE00` noch `@` noch „Musterstraße“ | | |
| N3 | „Abbrechen“, dann erneut und „Übernehmen“ | nach Abbrechen nichts gespeichert; nach Übernehmen Vereine mit Vereinsnummer in der Liste, Archiv-Vereine inaktiv, Kürzel und Bundesland unverändert | | |
| N4 | dieselbe Datei noch einmal | 0 neu, 0 geändert, 11 unverändert | | |
| N5 | Datei mit umbenannter Spalte `DBVNr` (zum Beispiel in einem Texteditor) | Meldung „Spalte DBVNr fehlt“, nichts gesendet | | |
| N6 | Hinweis „Bei 6 aktiven Vereinen fehlt das Bundesland“, Kästchen „nur ohne Bundesland“ | zeigt genau diese Vereine; nach dem Pflegen des Bundeslands verschwindet der Verein aus dem Hinweis | | |
| N7 | als `trainer` | keine Schaltfläche für den Import | | |
| N8 | iPad (Safari): Datei aus „Dateien“ wählen | Vorschau erscheint wie am PC | | |

## Verwaltung

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| U1 | admin: Rollen einer Person ändern | gespeichert, Eintrag „roles“ im Protokoll | | |
| U2 | admin: sich selbst als letztem admin die Rolle nehmen | Meldung „Der letzte aktive admin …“, nichts geändert | | |
| U3 | admin: Person deaktivieren | Person kann sich nicht mehr anmelden („inaktiv“) | | |
| U4 | `pruefer` | nur Protokoll, keine Benutzerliste | | |
| U5 | Protokoll | Zeit als `TT.MM.JJJJ HH:MM` in deutscher Zeit, wer, was, Objekt, nur Feldnamen | | |

## Eigenanteile und Listen (Turnierabrechnung 2a)

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| W1 | admin: Verwaltung öffnen | Abschnitt „Eigenanteile und Listen“ mit Hinweis „Änderungen gelten nur für neu angelegte Turniere.“; Zahlenfelder zeigen die Zifferntastatur (iPad) | | |
| W2 | Geschwisterkind auf 80, Speichern, Seite neu laden | 80 steht im Feld | | |
| W3 | Kostenpunkt hinzufügen, Speichern; danach inaktiv setzen, Speichern | neuer Eintrag am Ende; inaktiv abgeblendet | | |
| W4 | Konto mit „hoch“/„runter“ verschieben, Speichern, neu laden | neue Reihenfolge bleibt | | |
| W5 | als `kaderpflege` `#/verwaltung` aufrufen | kein Abschnitt „Eigenanteile und Listen“ (Startseite) | | |
| W6 | anderer Landesverband leeren, Speichern | gespeichert; Gäste brauchen dann einen Betrag von Hand | | |

## Betreuerliste (Turnierabrechnung 2a)

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| B1 | als `trainer` und `basis`: Kaderliste, Reiter „Betreuer“ | Tabelle Name, Vorname, aktiv, Benutzerkonto, Kaderspieler; keine Schaltflächen zum Bearbeiten | | |
| B2 | als `kaderpflege`: „Betreuer hinzufügen“ | Dialog mit Hinweis „Keine Kontodaten eintragen, sie liegen in DiGS.“; Auswahl Benutzerkonto und Kaderspieler mit Suche und „keine Verknüpfung“ | | |
| B3 | Betreuer anlegen und mit „Tina Training“ verknüpfen | erscheint in der Liste mit Benutzerkonto | | |
| B4 | zweiten Betreuer mit „Tina Training“ verknüpfen | Meldung „Dieses Benutzerkonto gehört schon zu einem anderen Betreuer.“, nichts gespeichert | | |
| B5 | Betreuer auf passiv setzen | bleibt in der Liste, abgeblendet; kein Löschen möglich | | |

## Turniere planen (Turnierabrechnung 2a)

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| T1 | als `trainer`: Kachel „Turniere“ | Übersicht; „nur meine“ angehakt und gesperrt; Jahr steht auf dem laufenden Jahr; Zählung „n von m Turnieren“ | | |
| T2 | „Neues Turnier“: Ende vor Anfang | Feld heißt „Eigenanteil je Athlet (€)“; Meldung „Das Ende liegt vor dem Anfang.“, nichts gesendet | | |
| T3 | Grundbetrag `12,345` | Meldung „Bitte einen Betrag wie 12,50 eingeben.“, im Netzwerk-Tab keine Anfrage | | |
| T4 | Friedrichsdorf, 27.02. bis 01.03.2026, `150,00` | Turnier öffnet sich; Stammdaten ohne Prozentfelder und ohne Konto (2b); Tina als Betreuerin ohne „entfernen“ | | |
| T5 | zwei Athleten hinzufügen (Suche im Auswahlfeld) | erscheinen in der Tabelle, sind in der Auswahl nicht mehr enthalten | | |
| T6 | Fall „Absage“ | Betrag 75,00 €; Zeile abgeblendet (nicht teilgenommen) | | |
| T7 | „Betrag ändern“: `41,00`, Grund „Stornokosten“ | 41,00 € markiert (✎), „zurücksetzen“ vorhanden | | |
| T8 | Eigenanteil je Athlet `120,00` speichern | normaler Athlet 120,00 €, Absage bleibt 41,00 € | | |
| T9 | Fall „Sonderregelung“ oder Gast ohne Satz | Betragsfeld öffnet sich sofort | | |
| T10 | Ausgabe `5,20`, Zahler | Auswahl nur „Kreditkarte (BVBB)“ und man selbst; Ausgabe erscheint mit 5,20 € | | |
| T11 | Turnier 30.12.2026 bis 02.01.2027 | erscheint unter Jahr 2026, kein Jahr 2027 in der Auswahl | | |
| T12 | „Turnier löschen“ bei einem Turnier, das noch nicht vorbei ist | Rückfrage; danach Übersicht ohne das Turnier | | |
| T12a | Turnier mit vergangenem Enddatum öffnen (2c) | Status „In Abrechnung“, „Turnier löschen“ fehlt, Übersicht nennt „0 von n bestätigt“; Enddatum auf heute gesetzt: wieder „Planung“ und löschbar | | |
| T13 | als `trainer-kaderpflege` ohne Zuordnung | Turnier fehlt in der Liste; direkter Aufruf zeigt „Turnier nicht gefunden.“ | | |
| T14 | als `pruefer` | Turnier sichtbar, alles nur lesend, kein Löschen | | |
| T15 | als `basis` | Kachel „Turniere“ gesperrt | | |
| T16 | iPad quer: Tabelle der Athleten | scrollt waagerecht, Auswahl „Fall“ und „Betrag ändern“ bedienbar | | |
| T17 | Stammdaten am PC (2b) | Maßnahme allein über die volle Breite, darunter Ort, darunter von, bis und „Eigenanteil je Athlet (€)“ nebeneinander, dann Hinweise | | |
| T18 | Maßnahme mit 150 Zeichen speichern | ganz gespeichert, in der Überschrift ganz zu sehen | | |
| T19 | iPad hochkant: Stammdaten | alles untereinander, nichts läuft über den Rand | | |
| T20 | Ausgabe mit Zahler „Kreditkarte (BVBB)“ | Tabelle zeigt „Kreditkarte (BVBB)“; nirgends „Kreditkarte“ allein | | |

## Turniere abrechnen (Turnierabrechnung 2b)

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| T21 | als `trainer`: sonstige Einnahme „Zuschuss Verein“ `20,00` | erscheint unter „Einnahmen“; „Gesamteinnahmen“ steigt um 20,00 € | | |
| T22 | Abschnitt „Abrechnung“ | Gesamt / Berlin (x/n) / Brandenburg (y/n) mit Ausgaben, Einnahmen, Zuschuss; Berlin + Brandenburg = Gesamt | | |
| T23 | eigenen Vorschuss `100,00` ohne Auslagen | „Rückzahlung an den Verband 100,00 €“; Vorschuss anderer Betreuer nicht bearbeitbar | | |
| T24 | Turnier nur mit einer Absage | Spalten „Gesamt“ und „BVBB“ statt der Länder, Hinweis „… Den Rest trägt der BVBB.“ | | |
| T25 | Übersicht „Turniere“ | Spalte „Zuschuss“ zeigt denselben Betrag wie die Abrechnung | | |
| T26 | als `pruefer` | Einnahmen, Abrechnung und Erstattungen sichtbar, nichts bearbeitbar | | |
| T27 | als `admin`: Betreuer mit Vorschuss entfernen | Meldung „Dieser Betreuer hat einen Vorschuss. Bitte erst den Vorschuss auf 0 setzen.“, Betreuer bleibt | | |

## Bestätigen, prüfen, exportieren (Turnierabrechnung 2c: AB)

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| AB1 | Übersicht „Turniere“, ein Betreuer von zweien ist bestätigt | „In Abrechnung 1 von 2 bestätigt“ | | |
| AB2 | als `trainer` im eigenen, vergangenen Turnier: „Meine Eingaben sind vollständig“ | „bestätigt am TT.MM.JJJJ“; Ausgaben und Vorschuss gesperrt mit Hinweis; bei anderen Betreuern nur „Reicht nichts ein“ | | |
| AB2 | alle auf „Reicht nichts ein“ | „Mindestens ein Betreuer muss etwas einreichen.“, Status bleibt „In Abrechnung“ | | |
| AB3 | der Letzte wird bestätigt | „Zur Prüfung“, alle Felder nur lesend | | |
| AB4 | als `pruefer`: „Zurückgeben“ ohne, dann mit Kommentar | ohne Kommentar Meldung; mit Kommentar steht „Zurückgegeben: …“ oben, alle Bestätigungen sind aufgehoben | | |
| AB5 | als `pruefer`: „Als geprüft markieren“, danach „Wieder öffnen“ mit Kommentar | „Geprüft durch … am …“; danach „Wieder geöffnet: …“ und „In Abrechnung“ | | |
| AB6 | als `trainer` | keine Schaltflächen zum Prüfen und Exportieren | | |
| AB7 | als `pruefer`: „Liste für netXP“, danach als `admin` einen Betrag ändern | CSV-Datei ohne Gastspieler; danach „Nach dem netXP-Export geändert: Name 60,00 € → 30,00 €“; erneuter Export fragt nach | | |
| AB7 | Turnier mit Gastspieler | zusätzlich „Gastspieler (von Hand abrechnen)“ mit eigener Datei | | |
| AB8 | Doppelklick auf jede Schaltfläche; Fenster 375 und 768 px breit | jede Aktion wirkt einmal; nichts läuft über den Rand | | |

## Druckansicht (Turnierabrechnung 2b)

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| P1 | Turnier Friedrichsdorf (Abnahmefall): „Druckansicht“ | Ausgaben 1.458,61 €, Einnahmen 843,50 €, Zuschuss 615,11 € (Berlin 538,22 €, Brandenburg 76,89 €); „Erstattungsbetrag an Glimmer, Jost: 5,20 €“; dieselben Werte wie in der Turnieransicht | | |
| P2 | Kopf und Teilnehmer | „Abrechnung“, Verband, Logo rechts; Konto; Absage mit Vermerk „abgesagt“; Legende der Kaderstatus | | |
| P3 | als `admin` | keine E-Mail-Adresse, Telefonnummer, kein Geburtsdatum, kein SpoMed- oder Anti-Doping-Text | | |
| P4 | „Drucken / Als PDF speichern“ | vorgeschlagener Dateiname `2026-02-27_Friedrichsdorf_A-RLT-U11-U13`; Leiste und Schaltflächen nicht im PDF | | |
| P5 | PDF über zwei Seiten (Firefox am PC, Safari auf dem iPad) | „Entwurf, nicht geprüft“ oben auf jeder Seite; keine Tabellenzeile über zwei Seiten getrennt; Tabellenkopf wiederholt | | |
| P6 | Turnier nur mit einer Absage: Druckansicht | Spalten „Gesamt“ und „BVBB“, kein Berlin und Brandenburg | | |
| P7 | als `trainer-kaderpflege` ohne Zuordnung: `#/turniere/{id}/druck` | „Turnier nicht gefunden.“ | | |

## Ausdruck nach der Prüfung (Turnierabrechnung 2c: AD)

Die Übersicht zeigt nur das laufende Jahr. Den Jahresfilter vorher auf „alle“ stellen, die Beispiele liegen in 2026 und 2035.

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| AD1 | „Beispiel: Zur Prüfung“ und „Beispiel: Geprüft“: Druckansicht | zur Prüfung „Entwurf, nicht geprüft“ auf jeder Seite; geprüft ohne Vermerk, Name und Datum des Prüfers im Feld „sachlich und rechnerisch richtig“ | | |
| AD2 | „Beispiel: Korrigierte Fassung“: Druckansicht und PDF | „Korrigierte Fassung 2, ersetzt die Fassung vom 28.05.2026“ auf jeder Seite, Dateiname endet auf `_Fassung-2`; nach „Wieder öffnen“ nur der Entwurfsvermerk | | |
| AD3 | „Beispiel: Ausgefallen“: Turnier und Druckansicht | Spalten „Gesamt“ und „BVBB“, kein Berlin und Brandenburg | | |
| AD4 | Friedrichsdorf: Übersicht, Turnier, Ausdruck, Liste für netXP | überall dieselben Beträge (Zuschuss 615,11 €, Eigenanteile zusammen 843,50 €). In der Vorschau fehlt zwei Vereinen die Nummer: vorher eintragen | | |

## Turnierplanung (Teil A ab 1.6.0: TP; Teil B ab 1.7.0: TL, TU, TA, TE)

Als `trainer-leitung` („Lena Leitung“), soweit nichts anderes dasteht.

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| TP1 | Kachel „Turnierplanung“ öffnen | Unterpunkte „Turniere importieren“ und „Turnierplan“; mit Turnieren im Kalender öffnet sich der Turnierplan (bei leerem Kalender der Import, das prüft der Rauchtest); „Zurück“ im Browser führt zur Startseite | | |
| TP2 | „Turniere importieren“ | Anleitung für den DBV (mit Hinweis zu den Turnieren des BVBB) und für die BVBB-Turnierliste, je mit letztem Import (Datum, Person, Zahl der Turniere) | | |
| TP3 | falsche Datei hochladen (Kaderliste als CSV, leere Datei, Excel-Datei; lässt sie sich nicht auswählen, vorher in `.csv` umbenennen) | verständliche Meldung, keine Vorschau, nichts gespeichert | | |
| TP4 | DBV-Export hochladen | „Erkannt: DBV-Export“, Zahlen, Filter; erst „Übernehmen“ speichert | | |
| TP5 | „Turnierplan“ | Termin, Name, Ort, AK, Meldeschluss; Auswahl des Jahres; Turniere mit Priorität 5 sind anfangs ausgeblendet | | |
| TP6 | BVBB-Turnierliste hochladen | „Erkannt: BVBB-Turnierliste-1, Quelle …, Stand …“; mögliche Dubletten mit beiden Turnieren nebeneinander; „Übernehmen“ gesperrt und nennt die Zahl der offenen Entscheidungen; nach der Entscheidung frei | | |
| TP7 | „Altersklasse fehlt“: Bearbeiten, AK ankreuzen, speichern | das Turnier verschwindet aus dieser Liste und steht mit AK im Turnierplan | | |
| TP8 | „Turnier von Hand anlegen“, danach im Turnierplan bearbeiten und löschen | Pflichtfelder werden markiert; Löschen nur bei von Hand angelegten Turnieren, mit Rückfrage | | |
| TP9 | dieselbe Datei noch einmal hochladen | alles „unverändert“ | | |
| TP10 | schmales Fenster, iPad hochkant | nichts läuft über den Rand, Tabellen scrollen für sich | | |
| TP11 | `trainer`, `pruefer`, `kaderpflege` | nur „Turnierplan“, kein Bearbeiten | | |
| TP12 | `basis`, `nada` | Kachel gesperrt | | |
| TP13 | Vorschau öffnen, in einem zweiten Fenster ein Turnier mit gleichem Termin und gleicher AK anlegen, dann „Übernehmen“ | nichts gespeichert, neue Vorschau mit Hinweis und Rückfrage | | |
| TP14 | Turnier bearbeiten: Meldeschluss nur halb ausfüllen; Jahr zweistellig eingeben | Meldung am Feld, nichts gespeichert | | |
| TL1 | „Turnierplan“: Altersklasse U13 wählen | nur Turniere mit U13, die Zahl der Athleten („8 +5“) gilt nur für U13 | | |
| TL2 | Häkchen bei DBV und Gruppe Nord, Seite neu laden, dann „Alle“ | Turniere beider zusammen; die Auswahl bleibt nach dem Neuladen; „Alle“ entfernt die Häkchen | | |
| TL3 | Priorität 5 vergeben, „Rückgängig“; Filter „5 ausgeblendet“; zweiter Klick auf dieselbe Zahl; Klick in die Jahresleiste | Turnier verschwindet aus Liste und Leiste und kommt zurück; zweiter Klick setzt auf offen; die Leiste springt zum Turnier | | |
| TL4 | Turnier aufklappen, Athlet vormerken, Seite neu laden | „1 vorgemerkt“, Häkchen noch da | | |
| TL5 | denselben Athleten beim zeitgleichen Turnier ansehen | „Zeitgleich vorgemerkt: …“ am Namen | | |
| TL6 | „Ausnahme hinzufügen“, Namen suchen und anklicken | steht unter „Ausnahmen“, die Zahl der passenden Athleten bleibt gleich | | |
| TL7 | zwei zeitgleiche Turniere mit gemeinsamer AK auf 1 oder 2 setzen, dann bei einem die Priorität nur für diese AK auf 4 | „Überschneidung mit: …“ erscheint bei beiden und verschwindet wieder | | |
| TL8 | Suche und Sortierung | Suche in Name und Ort; ohne Meldeschluss stehen Turniere bei „Meldeschluss“ zuletzt | | |
| TL9 | Meldeschluss in den nächsten 21 Tagen | hervorgehoben mit „noch n Tage“, danach „(vorbei)“ | | |
| TL10 | WLAN kurz ausschalten und eine Priorität setzen, danach wieder einschalten | Meldung unten „Nicht gespeichert“, die Liste bleibt stehen, „Erneut laden“ funktioniert | | |
| TL11 | schmales Fenster, iPad hochkant, mit aufgeklapptem Turnier | nichts läuft über den Rand | | |
| TL12 | `trainer`, `pruefer`, `kaderpflege` | Trainer merkt vor, bewertet nicht; Prüfer bewertet, merkt nicht vor; Kaderpflege sieht nur Zahlen | | |
| TU1 | Turnier aufklappen, „Einladungstext für Spond“ | Termin mit Wochentagen, Ort, AK, Links; Frist sieben Tage vor Meldeschluss, sonst „so schnell wie möglich“ | | |
| TU2 | „Text kopieren“ und „Namen kopieren“, auch auf dem iPad | getrennt in der Zwischenablage; im Text steht kein Name | | |
| TU3 | „In Turnierabrechnung übernehmen“ | Dialog mit Name, Ort und Termin gefüllt, fragt Eigenanteil und Konto ab | | |
| TU4 | übernehmen, „Turnier öffnen“ | Turnier in Planung mit den vorgemerkten Athleten; nicht übernommene werden genannt; Vormerkungen im Plan gesperrt | | |
| TU5 | das Turnier in der Abrechnung löschen | der Plan ist wieder frei, die Vormerkungen sind noch da | | |
| TA1 | „Turnierplan“, Ansicht „Athleten“ | wer noch nirgends vorgemerkt ist, steht oben; darüber die Zahl | | |
| TA2 | einen Athleten ansehen | ein Farbfeld je passendem Turnier mit Priorität 1 oder 2, darunter die Vormerkungen als Text | | |
| TA3 | Filter Altersklasse, Suche nach dem Namen | nur passende Athleten | | |
| TA5 | als `kaderpflege` | keine Ansichten „Athleten“ und „Plan für Eltern“, auch nicht über die Adresse | | |
| TE1 | „Plan für Eltern“ eines Athleten | nur sein Name und seine Turniere, Stand und Hinweis auf Spond | | |
| TE2 | als PDF speichern: einmal in Firefox, einmal in Safari auf dem iPad | Dateiname `Turnierplan_JJJJ_Nachname_Vorname`; Stand und Hinweis auf jedem Blatt; keine Knöpfe | | |
| TE3 | allgemeiner Plan, mit und ohne Altersklasse | keine Namen, keine Prioritäten, keine abgesagten Turniere | | |
| TE7 | Jahr wechseln, während die Verbindung unterbrochen ist | Meldung, die bisherige Anzeige bleibt stehen | | |
| TE6 | Plan eines Athleten ohne Vormerkung | „Noch für kein Turnier vorgemerkt.“ | | |

## Schulbefreiungen (ab 1.8.0: TS)

Als `admin` („Ada Verwaltung“), soweit nichts anderes dasteht. TS1 (Berechnung der Schultage) prüft nur der Rauchtest.

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| TS2 | Turnier mit Vorgemerkten aufklappen, „Schulbefreiungen“ | alle Vorgemerkten angekreuzt; vorgeschlagen sind die Turniertage von Montag bis Freitag; am reinen Wochenende leere Felder und der Hinweis auf die Anreise | | |
| TS3 | Tag eintragen, „Schreiben erstellen“ | je Athlet ein Blatt mit Schule, Turnier, Ort, Termin und Zeitraum; ohne Schule eine leere Linie und ein Hinweis über den Blättern; keine Kontaktdaten | | |
| TS4 | danach einen Athleten abwählen oder einen Tag ändern | Blätter und Druckknopf verschwinden, bis neu erstellt wird | | |
| TS5 | als PDF speichern: einmal in Firefox, einmal in Safari auf dem iPad | Dateiname `Schulbefreiung_JJJJ-MM-TT_Turnier` ohne Namen von Athleten | | |
| TS6 | das PDF ansehen | jedes Schreiben auf einer eigenen Seite, keine Knöpfe und Hinweise | | |
| TS7 | als `trainer-leitung`, `trainer`, `pruefer`, `kaderpflege` | keine Schaltfläche, die Adresse führt zu „Turniere“ | | |
| TS8 | ohne Auswahl oder ohne Tag erstellen; abgesagtes Turnier und Turnier ohne Vormerkung aufklappen | Meldung statt Blättern; dort keine Schaltfläche | | |

## Allgemein

| # | Schritt | Erwartet | Firefox | Safari |
|---|---|---|---|---|
| G1 | Konsole der Entwicklerwerkzeuge | keine Fehler, keine Verstöße gegen die Content-Security-Policy | | |
| G2 | Netzwerk | keine Anfrage an fremde Server | | |
| G3 | dunkles Farbschema des Systems | lesbar | | |
| G4 | schmales Fenster (Telefon) | Tabelle scrollt waagerecht, Bedienelemente erreichbar | | |
