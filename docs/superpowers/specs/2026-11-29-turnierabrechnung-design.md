# Turnierabrechnung (Etappe 2) – Design

Stand: 29.11.2026, Brainstorming mit Torsten, **von Torsten freigegeben am 29.11.2026** (mit dem netXP-Format aus Torstens Beispieldatei; Task 9b ist seit 29.11.2026 erledigt)

Kennzeichnung: **[Du]** = so von Torsten gesagt oder bestätigt. **[meine Festlegung]** = von Claude entschieden, damit die Umsetzung planbar ist. Bitte beim Lesen prüfen, die Liste steht am Ende noch einmal.

Grundlage: Prototyp „Wettkampf-Tools“ v1.5.1 (Artefakt), `entwurf.md` Abschnitte 7.3 und 11, `claude/ideenliste.md`, `STATUS.md` (Stand Etappe 1), Beispieldatei für den netXP-Import (nur der Aufbau übernommen, die Datei enthält echte Namen und liegt nicht im Projekt).

Umsetzungspläne: Stufe 2a in `claude/umsetzungsplan-turnierabrechnung-2a.md`. 2b und 2c folgen.

## 1. Worum es geht und warum

Turniere werden heute in Excel abgerechnet. Das Blatt zeigt nur den Endstand. Tatsächlich beginnt die Arbeit schon vor dem Turnier: Wer fährt mit, wer betreut, Hotel und Fahrten werden gebucht. **[Du]** Etappe 2 macht daraus einen Ablauf in der App, vom Anlegen bis zum geprüften Ausdruck. Er nutzt die zentrale Kaderliste aus Etappe 1 und eine neue Betreuerliste. Mehrere Betreuer tragen ihre eigenen Auslagen ein, die App zeigt, wer wie viel zurückbekommt, und einer der beiden Vizepräsidenten prüft.

Erfolg heißt: Ein Turnier lässt sich ohne Excel von der Planung bis zum geprüften PDF abwickeln. Die Liste für netXP und das PDF für DiGS fallen dabei ab, und das Beispiel Friedrichsdorf ergibt die Abnahmewerte aus Abschnitt 9.

## 2. Ziele

1. Turnierübersicht mit Filter (Variante A, Liste). **[Du]**
2. Turnier anlegen und planen: Stammdaten mit Datum, Athleten, Betreuer, Grundbetrag, erste Ausgaben. **[Du]**
3. Eigenanteil je Athlet aus dem Grundbetrag und zentralen Sätzen, je Athlet überschreibbar. **[Du]**
4. Abrechnung: Ausgaben mit Zahler, Einnahmen, Aufteilung Berlin/Brandenburg, Erstattung je Betreuer. **[Du]**
5. Ablauf Planung → In Abrechnung → Zur Prüfung → Geprüft, mit Bestätigung je Betreuer und Zurückgeben. **[Du]**
6. Export der Eigenanteile für netXP ab „In Abrechnung“. **[Du]**
7. Druckansicht im bisherigen Layout, als PDF für DiGS nach „Geprüft“. **[Du]**
8. Betreuerliste als eigene Tabelle, verknüpfbar mit Benutzerkonto und Kaderspieler. **[Du]**

## 3. Nicht-Ziele (kommen später oder gar nicht)

- Jahresübersicht, Einreichen bei den Behörden, Statistik männlich/weiblich: kommt „viel, viel später“, die Daten liegen dann in der Datenbank. **[Du]**
- E-Mail-Benachrichtigung und Erinnerung an Betreuer (Idee in `claude/ideenliste.md`). **[Du]**
- Vier-Augen-Prinzip bei der Prüfung (Idee in `claude/ideenliste.md`). **[Du]**
- ZUGFeRD: macht DiGS aus dem PDF. **[Du]**
- Auszahlung der Erstattung und Vermerk „ausgezahlt am“: läuft außerhalb, über DiGS.
- Der Einzug der Eigenanteile selbst: läuft über netXP. **[Du]**
- Abrechnung der Spieler aus einem anderen Landesverband: macht Torsten von Hand. Die App liefert nur eine eigene Liste. **[Du]**
- Umrechnung von Fremdwährungen.
- Lehrgänge und Sichtungen: Das Feld Veranstaltungsart ist da, genutzt wird nur „Turnier“.
- IBAN, Postanschrift oder andere Kontodaten der Betreuer in der App: Sie liegen in DiGS.

## 4. Was nicht passieren darf

- Bildschirm, Ausdruck und Export zeigen unterschiedliche Beträge.
- Ein Betreuer ändert die Auslagen eines anderen Betreuers.
- Ein Trainer sieht Turniere, bei denen er nicht Betreuer ist, oder Kontaktdaten, SpoMed- oder Anti-Doping-Text von Athleten.
- Eine Änderung in der Kaderliste verändert ein Turnier, das zur Prüfung liegt oder geprüft ist.
- Ein ungeprüfter Stand landet ohne Kennzeichnung als PDF in DiGS.
- Eine Änderung der Sätze in der Verwaltung rechnet alte Turniere um.
- Ein Betrag ändert sich nach dem netXP-Export, ohne dass es jemand merkt.
- Ein Spieler aus einem anderen Landesverband landet in der netXP-Datei.

## 5. Rahmen

- Technik wie Etappe 1: PHP 8.4, MariaDB, Oberfläche ohne Framework (`public/js/…`, Aufbau nur über Textknoten), Schnittstelle unter `/api/`, Rechte über `Permissions` und `role_permissions`, Protokoll über `AuditRepo`. Kein Zeitplan (cron) auf dem Webspace vorausgesetzt.
- Alles rechnet in Kalenderjahren. Beträge werden gespeichert, Summen, Aufteilung und Erstattung immer berechnet (Projektregel).
- Die echte Anmeldung ist bisher vertagt (`STATUS.md`). Entwickelt und getestet wird mit der Testanmeldung auf `staging`. **Vor dem Echtbetrieb von Etappe 2 muss die echte Anmeldung (vermutlich über DiGS) stehen**, weil Betreuer selbst eintragen.
- Die netXP-Datei braucht die Vereinsnummer (`clubs.member_no`). Sie kommt aus Task 9b (Vereinsimport), der laut Torsten seit 29.11.2026 erledigt ist. Beim Plan für 2c prüfen, wie `member_no` für neu angelegte Vereine gepflegt wird (heute setzt sie nur der Import).
- Testdaten sind erfunden. Das Beispiel Friedrichsdorf aus dem Prototyp dient als Abnahmefall.

## 6. Wege (Approaches)

1. **Alles in einem Plan:** ein Datenmodell aus einem Guss, aber erst nach Wochen etwas zum Ausprobieren, Denkfehler fallen spät auf.
2. **Drei Stufen, jede auf dem Test-Webspace nutzbar (gewählt):** 2a Planung, 2b Abrechnung, 2c Ablauf. Nach jeder Stufe testen und umsteuern, passt zum Ablauf mit Pull-Requests. Etwas mehr Abstimmung zwischen den Stufen.
3. **Erst der Rechenkern, dann die Oberfläche:** Beträge früh abgesichert, aber lange nichts zu sehen. Der Kern steckt in Weg 2 ohnehin als erster Task von 2b.

Gewählt hat Torsten am 29.11.2026 Weg 2.

Dazu **[meine Festlegung]**: Gerechnet wird nur auf dem Server. Die Oberfläche zeigt nach jedem Speichern die Summen aus der Antwort. Es gibt keine zweite Rechenlogik im Browser.

## 7. Stufen

### 2a Planung
Betreuerliste, Sätze und Listen in der Verwaltung, Feld nuLiga-ID in der Kaderliste, Turnier anlegen und bearbeiten, Athleten und Betreuer zuordnen, Grundbetrag und Fall je Athlet, erste Ausgaben, Turnierübersicht mit Filter.

### 2b Abrechnung
Erster Task: der Rechenkern (reine PHP-Klasse mit Tests, Abschnitt 9). Danach Ausgaben mit Zahler, Vorschuss, Einnahmen aus Eigenanteilen und sonstige Einnahmen, Aufteilung, Erstattung, Druckansicht.

### 2c Ablauf
**Zurückgestellt am 27.12.2026 [Du], fachlich geklärt am 28.12.2026 [Du].** Die Ergänzungen stehen in 8.15 und gehen den älteren Festlegungen in 8.7, 8.8 und 8.10 vor. Plan: `docs/superpowers/plans/2026-12-28-turnierabrechnung-2c.md`.

Automatischer Wechsel auf „In Abrechnung“, Bestätigen je Betreuer, automatischer Wechsel „Zur Prüfung“, Prüfen und Zurückgeben, Einfrieren, Export für netXP mit Änderungshinweis und Liste der Gastspieler, PDF ohne Entwurfsvermerk erst nach „Geprüft“.

## 8. Festlegungen

### 8.1 Betreuerliste
- Eigene Tabelle, gepflegt wie die Kaderliste: Name, Vorname, aktiv/passiv. **[Du]**
- Zwei Verknüpfungen, beide dürfen leer sein:
  - **Benutzerkonto:** Wer verknüpft ist, sieht seine Turniere und trägt eigene Auslagen ein. Ein Konto gehört höchstens zu einem Betreuer.
  - **Kaderspieler:** Ein Betreuer kann zugleich Kaderathlet sein, zum Beispiel ein älterer SK-Spieler. **[Du]** Ein Spieler gehört höchstens zu einem Betreuer.
- Steht dieselbe Person in einem Turnier als Athlet und als Betreuer, zeigt die App eine Warnung, verhindert es aber nicht. **[meine Festlegung]**
- Pflegen dürfen Administrator und Kaderpflege. **[meine Festlegung]**
- Betreuer werden nie gelöscht, nur auf passiv gesetzt, damit alte Turniere vollständig bleiben. **[meine Festlegung, wie bei Spielern]**
- Keine IBAN und keine Anschrift in der App. **[Du: liegt in DiGS]**

### 8.2 Verwaltung: Sätze und Listen
- Zentrale Sätze, vom Administrator änderbar **[Du]**:
  - Geschwisterkind: 75 % des Grundbetrags (25 % weniger)
  - Absage: 50 %
  - Anderer Landesverband: Satz trägt Torsten ein. Solange er leer ist, muss der Betrag je Athlet von Hand eingetragen werden. **[meine Festlegung]**
- Beim Anlegen eines Turniers werden die Sätze ins Turnier übernommen. Spätere Änderungen in der Verwaltung gelten nur für neue Turniere. **Geändert am 02.12.2026 [Du]:** Die Sätze erscheinen in den Stammdaten des Turniers nicht mehr und lassen sich in der Oberfläche nicht mehr je Turnier ändern. Einzelfälle löst das Überschreiben des Betrags je Athlet.
- Kostenpunkte und Buchungskonten sind Listen in der Verwaltung, vorbefüllt mit den Werten aus dem Prototyp. Ausgaben und Turniere speichern den gewählten Text, damit eine spätere Umbenennung alte Turniere nicht verändert. **[meine Festlegung]**
- Der Kostenpunkt „Vorschuss“ aus dem Prototyp entfällt, ein Vorschuss ist keine Ausgabe (siehe 8.6). **[meine Festlegung]**

### 8.3 Turnier: Stammdaten
- Veranstaltungsart (vorerst nur Turnier), Maßnahme, Ort, Termin von und bis (echte Daten), Grundbetrag, die übernommenen Sätze, Buchungskonto, Informationen (Freitext).
- Anordnung in der Oberfläche **[Du, 02.12.2026]**: Maßnahme allein über die volle Breite (kann sehr lang sein), darunter Ort, darunter von, bis und Eigenanteil je Athlet nebeneinander, dann Hinweise. Ohne Prozentfelder und ohne Konto. Das Konto wird beim Anlegen gewählt und steht im Ausdruck.
- Das AK-Jahr ist das Jahr des Anfangsdatums. Ein Feld zum Überschreiben wie im Prototyp gibt es nicht mehr. **[meine Festlegung]**
- Anlegen dürfen Trainer und Administrator. Wer ein Turnier anlegt und in der Betreuerliste verknüpft ist, wird automatisch als Betreuer eingetragen. **[meine Festlegung]**
- Ein Turnier in Planung kann vom Anlegenden oder vom Administrator gelöscht werden (zum Beispiel bei Absage des Turniers). Ab „In Abrechnung“ nicht mehr. **[meine Festlegung]**

### 8.4 Athleten und Eigenanteil
- Athleten werden aus der Kaderliste gewählt, jeder höchstens einmal je Turnier.
- Je Athlet: Teilnahme (teilgenommen oder abgesagt), Fall, Betrag, Grund. **[Du, Vorschlag angenommen]**
- Fälle: Normal (Grundbetrag), Geschwisterkind (Satz), Absage (Satz), anderer Landesverband (Satz), Sonderregelung (nur Betrag von Hand). **[Du]**
- Steht „Absage“ als Fall, gilt die Teilnahme als abgesagt und umgekehrt. **[meine Festlegung, damit beides nicht auseinanderläuft]**
- Hat der Verein des Athleten kein Bundesland, schlägt die App den Fall „anderer Landesverband“ vor. **[Du]**
- Der Betrag wird gespeichert, in Cent, kaufmännisch auf den Cent gerundet. Ändert sich der Grundbetrag oder ein Satz am Turnier, werden alle nicht überschriebenen Beträge neu berechnet. Ein von Hand geänderter Betrag ist als überschrieben markiert und bleibt stehen. Ein überschriebener Betrag braucht einen Grund. **[meine Festlegung]**
- Die Summe der Eigenanteile sind die Einnahmen aus Athleten, auch die der Gastspieler, die Torsten von Hand abrechnet. Weitere Einnahmen ohne Bezug zu einem Athleten sind als eigene Zeilen mit Beschreibung und Betrag möglich. **[Du, Vorschlag angenommen]**
- Bis zum Einfrieren kommen Verein, Kürzel, Bundesland, m/w, Jahrgang, AK und Kaderstatus live aus der Kaderliste.

### 8.5 Ausgaben
- Je Ausgabe: Datum, Kostenpunkt, Beschreibung, Betrag in Euro, Zahler, optional Notiz zur Fremdwährung (Originalbetrag und Währung, nur Text). **[Du, Vorschlag angenommen]**
- Zahler ist „Kreditkarte“ (gilt als bezahlt) oder ein Betreuer des Turniers. Freitext gibt es nicht mehr. **[Du, Vorschlag angenommen]** In der Oberfläche und im Ausdruck heißt der Zahler „Kreditkarte (BVBB)“, weil es immer die Kreditkarte des Verbands ist. **[Du, 02.12.2026]**
- Ausgaben lassen sich schon in der Planung eintragen. **[Du]**
- Wer was darf **[meine Festlegung]**:
  - Jeder Betreuer des Turniers sieht alle Ausgaben.
  - Er legt eigene Ausgaben (Zahler er selbst) und Kreditkartenausgaben an und ändert nur Ausgaben, die er angelegt hat.
  - Der Administrator darf alles.

### 8.6 Vorschuss und Erstattung
- Je Betreuer und Turnier gibt es ein Feld „Vorschuss erhalten“ (Betrag). **[Du, Vorschlag angenommen; Form meine Festlegung]**
- Erstattung je Betreuer = Summe seiner Ausgaben minus Vorschuss. Ein negativer Wert erscheint im Ausdruck als „Rückzahlung an den Verband“.
- Kreditkartenausgaben ergeben keine Erstattung.

### 8.7 Aufteilung Berlin/Brandenburg
- Gezählt werden nur Athleten, die teilgenommen haben und deren Verein das Bundesland BER oder BRA hat. Abgesagte und Spieler aus einem anderen Landesverband zählen nicht mit. Ihre Eigenanteile bleiben in den Einnahmen. **[Du]**
- Je Zeile (Ausgaben, Einnahmen) gilt: Berlin = Betrag × Köpfe Berlin / Köpfe gesamt, auf den Cent gerundet. Brandenburg bekommt den Rest. Zuschuss = Ausgaben − Einnahmen, je Spalte. **[wie Prototyp und Entwurf]**
- Hat ein Teilnehmer aus einem BVBB-Verein kein Bundesland, zeigt das Turnier eine Warnung, und es kann nicht auf „Zur Prüfung“ wechseln. Die Bestätigungen werden trotzdem gesammelt, der Wechsel folgt, sobald der Fehler behoben ist. Ein Verein gilt als BVBB-Verein, wenn er in der Vereinsliste der App steht. **[meine Festlegung]**
- Zählt kein einziger Kopf, gibt es keine Aufteilung. Seit 28.12.2026 gilt dafür 8.15.

### 8.8 Ablauf und Status
1. **Planung:** Nach dem Anlegen. Alles ist bearbeitbar.
2. **In Abrechnung:** Ab dem Tag nach dem Enddatum (Zeitzone Europe/Berlin). Den Wechsel stellt der Server beim nächsten Zugriff auf das Turnier oder die Übersicht fest, ohne cron, und speichert ihn mit einem Protokolleintrag ohne handelnde Person. **[Du, Umsetzung meine Festlegung]**
3. **Bestätigen:** Jeder Betreuer setzt „Meine Eingaben sind vollständig“. Er kann das zurücknehmen, solange das Turnier in Abrechnung ist. Ein bestätigter Betreuer kann seine Ausgaben erst nach dem Zurücknehmen ändern. **[meine Festlegung]**
4. **Zur Prüfung:** Automatisch, sobald alle Betreuer des Turniers bestätigt haben, mindestens einer eingetragen ist und keine Sperre aus 8.7 greift. Dann wird eingefroren, und das Turnier ist gesperrt. **[Du]**
5. **Geprüft:** Ein Prüfer (Rolle `reviewer`, Vizepräsident Finanzen oder Leistungssport) setzt „Geprüft“. Gespeichert werden Name und Zeitpunkt. **[Du]**
6. **Zurückgeben:** Ein Prüfer gibt mit Pflichtkommentar zurück. Das Turnier ist wieder in Abrechnung, alle Bestätigungen und das Einfrieren werden aufgehoben, der Kommentar steht oben im Turnier. **[Entwurf, Details meine Festlegung]**
- Jeder Wechsel steht im Protokoll.
- Wieder öffnen nach „Geprüft“: siehe 8.15.

### 8.9 Einfrieren
- Beim Wechsel auf „Zur Prüfung“ werden je Athlet Name, Vorname, Verein, Kürzel, Bundesland, Vereinsnummer, nuLiga-ID, m/w, Jahrgang, AK (für das AK-Jahr) und Kaderstatus ins Turnier kopiert. Die Betreuernamen werden ebenfalls kopiert. **[Du, Liste meine Festlegung]**
- Danach ändern Kaderliste und Betreuerliste das Turnier nicht mehr. Kontaktdaten und Gesundheitstexte werden nie kopiert.

### 8.10 Export für netXP
- Ab „In Abrechnung“ gibt es den Knopf „Liste für netXP“. **[Du]**
- **Format** (nach Torstens Beispieldatei): CSV, UTF-8 mit BOM, Trennzeichen `;`, Zeilenende CRLF, Beträge mit Dezimalkomma und zwei Stellen (`12,00`), ohne Tausenderpunkt. Spalten in dieser Reihenfolge, Kopfzeile genau so:

  | Spalte | Inhalt |
  |---|---|
  | `Name` | „Nachname, Vorname“ |
  | `SpielerID` | nuLiga-ID des Spielers (Format `08-000000`), leer, wenn nicht gepflegt **[Du: nuLiga-ID]** |
  | `Verein` | Vereinsname in der App |
  | `Konkurrenzen` | das abgerechnete Turnier **[Du]**: „Maßnahme Ort Termin“, zum Beispiel `A-RLT U11/U13 Friedrichsdorf 27.02.–01.03.2026`. Ist der Fall nicht „Normal“, folgt der Fall in Klammern, zum Beispiel `(Absage)`. **[meine Festlegung]** |
  | `Total` | Eigenanteil des Athleten **[Du]** |
  | `Vereinsmatching.Verein` | Vereinsname in der App |
  | `Vereinsmatching.Vereins ID` | Vereinsnummer `clubs.member_no` (Format `08-0000`) |

- In die Datei kommen alle Athleten des Turniers mit einem Betrag über 0 €, auch Absagen mit Stornobetrag. Zeilen mit 0 € fehlen, wie im netXP-Werkzeug ab Version 1.7. **[meine Festlegung]**
- **Spieler aus einem anderen Landesverband stehen nie in der netXP-Datei.** Torsten rechnet sie von Hand ab. **[Du]** Dafür gibt es einen zweiten Knopf „Gastspieler (von Hand abrechnen)“, sobald das Turnier welche hat. Er liefert eine CSV mit denselben Spalten, die Vereins-ID ist dort leer. **[meine Festlegung]** Als Gastspieler gilt, wer den Fall „anderer Landesverband“ hat. **[meine Festlegung]**
- Fehlt einem BVBB-Verein die Vereinsnummer (zum Beispiel bei einem neu angelegten Verein), wird nicht exportiert. Die App nennt die betroffenen Vereine. **[meine Festlegung]** Ergänzt am 29.12.2026: Das gilt auch für Athleten ohne Verein der Vereinsliste, die App nennt sie mit Namen. Wer 0 € zahlt, steht nicht in der Datei und hält sie nicht auf. Eine nach dem Einfrieren eingetragene oder berichtigte Nummer gilt, auch wenn der Verein inzwischen umbenannt wurde. Beim Einfrieren wird dafür der Verein selbst gemerkt, nicht nur sein Name. **[meine Festlegung]**
- Jeder Export wird mit Zeitpunkt, Person und den exportierten Zeilen gespeichert. Ändert sich danach ein Betrag, ein Athlet oder eine Teilnahme, zeigt das Turnier den Hinweis „Nach dem netXP-Export geändert: …“ mit alt → neu. Den Hinweis sehen auch die Prüfer. Korrigiert wird in netXP von Hand. **[Du, Vorschlag angenommen]** Der Hinweis meldet auch einen anderen Verein oder eine andere Vereinsnummer. **[Du, 29.12.2026]** Eine bloße Umbenennung des Vereins bei gleicher Nummer meldet er nicht. Gastspieler haben keine Vereinsnummer, bei ihnen zählt der Name. **[meine Festlegung]**
- Ein exportiertes Turnier lässt sich nicht mehr löschen, auch nicht nach einem späteren Enddatum. **[meine Festlegung, 29.12.2026]**
- Ein erneuter Export ist möglich. Vor dem Download erscheint der Hinweis auf den letzten Export mit Datum. **[Du, Vorschlag angenommen]**
- Exportieren dürfen Administrator und Prüfer. **[meine Festlegung, weil der Einzug beim Verband liegt]**
- Die Datei wird aus den Daten erzeugt, die im Turnier stehen. Vor dem Einfrieren sind das die aktuellen Werte aus der Kaderliste.
- Testdaten für den Export sind erfunden. Torstens Beispieldatei dient nur als Vorlage für den Aufbau und wird nicht ins Repository übernommen.

### 8.11 Druckansicht und PDF
- Layout wie im Prototyp: Kopf mit Logo, Stammdaten, Teilnehmer, Betreuer, Ausgaben, Einnahmen, Aufteilung, Erstattungen, Konto, Informationen, Unterschriftsfelder. **[Du]**
- Neu in der Teilnehmerliste: Teilnahme (abgesagt erkennbar) und der Vermerk „anderer LV“. Bei den Einnahmen stehen die Eigenanteile je Athlet mit Fall und Grund, darunter die sonstigen Einnahmen.
- Erstattung je Betreuer mit Vorschuss und gegebenenfalls Rückzahlung.
- Im Feld „sachlich und rechnerisch richtig“ stehen Name und Datum des Prüfers. **[Du, Vorschlag angenommen]**
- Bis „Geprüft“ trägt jede Seite den Vermerk „Entwurf, nicht geprüft“. **[Du, Vorschlag angenommen]**
- Das PDF entsteht über „Drucken / Als PDF speichern“ im Browser, ohne PDF-Bibliothek auf dem Server. Der vorgeschlagene Dateiname folgt dem Muster Datum_Ort_Maßnahme. **[meine Festlegung]**
- Den Ausdruck sehen nur die Betreuer des Turniers, die Prüfer und der Administrator.

### 8.12 Turnierübersicht (Variante A)
- Filter: Status, Jahr (des Anfangsdatums), „nur meine“, Suche in Maßnahme und Ort. Für Trainer ist „nur meine“ fest, für Prüfer und Administrator sind alle Turniere voreingestellt. **[Du: Variante A; Details angenommen]**
- Spalten: Termin, Maßnahme und Ort, Status (In Abrechnung mit „x von y bestätigt“), Zahl der Athleten (teilgenommen), Zuschuss. Sortiert nach Termin, das neueste zuerst.
- Schaltfläche „Neues Turnier“ für Trainer und Administrator.
- Die Kachel „Turniere“ auf der Startseite (heute gesperrt) wird aktiv.

### 8.13 Rechte
Neue Rechte in `role_permissions` **[meine Festlegung]**:
- Turniere (im Plan 2a umgesetzt als zwei Bereiche: `tournaments` für eigene Turniere, `tournaments.all` für alle):
  - Trainer: lesen und schreiben, nur eigene Turniere
  - Prüfer: alle lesen
  - Administrator: alles
- `tournaments.review`: Prüfen und Zurückgeben, nur Prüfer und Administrator (2c).
- `tournaments.export`: netXP-Export und Gastspielerliste, nur Prüfer und Administrator (2c).
- `coaches`: Betreuerliste lesen alle angemeldeten Rollen, schreiben Administrator und Kaderpflege.
- `settings.fees`: Sätze, Kostenpunkte und Konten, schreiben nur der Administrator.

Für Trainer gelten im Turnier nur die Spielerfelder der Druckansicht, nie `player.private`. Die Feldgruppen bleiben, wie sie sind, bis auf die nuLiga-ID (8.14).

### 8.14 nuLiga-ID in der Kaderliste
- Neues freiwilliges Spielerfeld `nuliga_id`, Format `08-` und sechs Ziffern (wie in der Beispieldatei), eindeutig, wenn gesetzt. **[Du: SpielerID ist die nuLiga-ID; Feld meine Festlegung]**
- Gehört zur Feldgruppe `player.roster`, schreiben dürfen Kaderpflege und Administrator. **[meine Festlegung]**
- Spalte in Kaderliste, Bearbeiten und Export. Der Excel-Import bleibt unverändert (Spalten A bis V). Gepflegt wird von Hand, bis der Abgleich mit nuLiga kommt (Ideenliste). **[meine Festlegung]**

### 8.15 Ergänzungen für Stufe 2c (28.12.2026)

**Bestätigen**
- Je Betreuer gibt es zwei Formen: „Eingaben vollständig“ (eingereicht) und „reicht nichts ein“. Jeder Betreuer des Turniers, ein Prüfer oder der Administrator kann festhalten, dass jemand nichts einreicht. Im Protokoll steht, wer das war. **[Du]**
- Mindestens ein Betreuer muss einreichen, sonst geht das Turnier nicht zur Prüfung. **[Du]**
- Hat ein Betreuer schon Auslagen eingetragen und bestätigt nicht, bestätigen Prüfer oder Administrator „Eingaben vollständig“ für ihn. Seine Auslagen bleiben drin. „Reicht nichts ein“ geht dann nicht mehr. **[Du, Vorschlag angenommen]** Ein eingetragener Vorschuss zählt dabei wie Auslagen, denn er muss abgerechnet werden. **[meine Festlegung]**
- Ändert der Administrator Auslagen oder Vorschuss eines Betreuers, der schon bestätigt hat, wird dessen Bestätigung aufgehoben. So steht niemand für Beträge ein, die er nicht kennt. **[meine Festlegung]**
- Einen Betreuer, der selbst „Eingaben vollständig“ bestätigt hat, können andere Betreuer nicht aus dem Turnier entfernen, der Administrator schon. Sonst ließe sich seine Bestätigung über die Betreuerliste aufheben. **[meine Festlegung, 29.12.2026]**

**Wieder öffnen nach „Geprüft“**
- Prüfer und Administrator können ein geprüftes Turnier mit Pflichtkommentar wieder öffnen. Danach wird neu bestätigt und geprüft, bis dahin trägt der Ausdruck wieder „Entwurf, nicht geprüft“. **[Du]** Damit ist „Geprüft“ nicht mehr endgültig.
- Nach der erneuten Prüfung trägt der Ausdruck „Korrigierte Fassung 2, ersetzt die Fassung vom TT.MM.JJJJ“. **[Du, Vorschlag angenommen]** Der Dateiname endet dann auf `_Fassung-2`. **[meine Festlegung]**
- Beim Wiederöffnen bleiben die eingefrorenen Daten der Athleten und Betreuer erhalten. Sonst würde ein Vereinswechsel nach dem Turnier die Aufteilung verändern. Ist gerade der eingefrorene Verein falsch, wird der Athlet entfernt und neu hinzugefügt. Beim Zurückgeben vor „Geprüft“ wird wie in 8.8 alles aufgehoben. **[meine Festlegung]** Ergänzt am 29.12.2026: War das Turnier schon einmal geprüft, bleibt das Einfrieren auch beim Zurückgeben bestehen, und es lässt sich nicht mehr löschen, auch nicht nach einem späteren Enddatum. **[meine Festlegung]**

**Niemand zählt für die Aufteilung**
- Fällt ein Turnier ganz aus, zahlen die abgesagten Athleten ihren Eigenanteil, den Rest trägt der BVBB. Es gibt keine Aufteilung auf Berlin und Brandenburg, im Ausdruck steht statt der beiden Spalten nur „BVBB“, und das Turnier wird normal geprüft. **[Du]**
- Dasselbe gilt, wenn außer Abgesagten nur Gastspieler eingetragen sind. **[meine Festlegung]**
- Gesperrt bleibt „Zur Prüfung“, wenn einem zählenden Athleten das Bundesland fehlt oder gar kein Athlet eingetragen ist. **[meine Festlegung]**

**Vereinsnummer**
- Sie ist in der Vereinspflege Pflichtfeld. **[Du]** Format `08-0000`. Verlangt wird sie beim Anlegen und beim Ändern eines aktiven Vereins, der noch keine hat. **Geändert am 29.12.2026 [Du]:** Eine von Hand eingetragene Nummer bleibt änderbar, bis der nuLiga-Import den Verein unter dieser Nummer findet und sie damit bestätigt. Danach ist sie fest. Vorher galt jede vorhandene Nummer als fest, ein Tippfehler hätte sich dann nicht berichtigen lassen, weil der Import vorhandene Nummern nicht ändert.
- Wird sie erst nach dem Einfrieren eingetragen, gilt sie trotzdem für den netXP-Export. **[meine Festlegung]**

**Rechte und Status**
- Der verantwortliche Trainer sieht wie jeder Trainer nur Turniere, bei denen er Betreuer ist. **[Du, Vorschlag angenommen]**
- Wird das Enddatum eines Turniers „In Abrechnung“ auf heute oder später gesetzt, geht es zurück auf „Planung“, vorhandene Bestätigungen entfallen. Sonst ließe sich ein vertipptes Datum nie berichtigen. **[meine Festlegung]**

## 9. Abnahme: Friedrichsdorf (Rechenkern, erster Task in 2b)

Aufbau des Testfalls (erfundene Namen wie im Prototyp, Grundbetrag 150,00 €):

| Athlet (Verein, Bundesland) | Teilnahme | Fall | Betrag |
|---|---|---|---|
| 4 Athleten (SVBB BER ×3, BC Potsdam BRA ×1) | teilgenommen | Normal | je 150,00 € |
| 2 Geschwister (SVBB, BER) | teilgenommen | Sonderregelung („Coaching und Bälle“) | 30,00 € und 22,50 € |
| 2 Nachrücker (SVBB BER, SG EBT BER) | teilgenommen | Sonderregelung („nachgerückt, nur ein Tag Hotel“) | je 75,00 € |
| 1 Athlet (SC Siemensstadt, BER) | abgesagt | Absage, überschrieben („Stornokosten“) | 41,00 € |

Ausgaben wie im Prototyp, Zahler Kreditkarte, bis auf 5,20 € (Handyticket) vom Betreuer J. Glimmer.

Erwartet:

| | Gesamt | Berlin (7/8) | Brandenburg (1/8) |
|---|---|---|---|
| Ausgaben | 1.458,61 € | 1.276,28 € | 182,33 € |
| Einnahmen | 843,50 € | 738,06 € | 105,44 € |
| Zuschuss | 615,11 € | 538,22 € | 76,89 € |

Erstattung: J. Glimmer 5,20 €, sonst niemand.

netXP-Datei: 9 Zeilen, Summe der Spalte `Total` 843,50 €. Die Absage erscheint mit `41,00` und „(Absage)“ in `Konkurrenzen`.

Die alten Werte (Berlin 546,76 €, Brandenburg 68,35 €) gelten nicht mehr, weil Absagen nicht mehr mitzählen. **[Du, 29.11.2026]** Die Referenzwerte in `CLAUDE.md` im Repository sind entsprechend nachzuziehen.

Weitere Testfälle für den Rechenkern und den Export:
- Gastspieler aus einem anderen Landesverband: zählt nicht, sein Betrag aber in den Einnahmen. Er steht in der Gastspielerliste und nicht in der netXP-Datei.
- Vorschuss größer als Auslagen: Rückzahlung
- kein zählender Kopf
- BVBB-Verein ohne Bundesland: Sperre
- BVBB-Verein ohne Vereinsnummer: kein Export, die Vereine werden genannt
- Rundung bei 75 % und 50 % von krummen Grundbeträgen
- Neuberechnung nicht überschriebener Beträge nach Änderung des Grundbetrags
- Export: BOM, `;`, CRLF, Dezimalkomma, Kopfzeile exakt, Zeilen mit 0 € fehlen, Namen mit Komma oder Anführungszeichen korrekt in Anführungszeichen

## 10. Datenmodell (Skizze, Einzelheiten im Plan)

- `players`: neues Feld `nuliga_id` (eindeutig, leer erlaubt)
- `coaches`: Name, Vorname, aktiv, `user_id` (eindeutig, leer erlaubt), `player_id` (eindeutig, leer erlaubt)
- `fee_settings`: Sätze für Geschwisterkind, Absage und anderen Landesverband; Listen für Kostenpunkte und Konten (im Plan 2a: Tabelle `setting_lists`)
- `tournaments`:
  - Art, Maßnahme, Ort, `start_date`, `end_date`, Status, Grundbetrag und Sätze (in Cent bzw. Prozent), Konto, Informationen
  - angelegt von, geprüft von und am, Rückgabekommentar, Zeitstempel
- `tournament_coaches`: Turnier, Betreuer, Vorschuss (Cent), bestätigt am, eingefrorener Name
- `tournament_participants`: Turnier, Spieler, Fall (daraus die Teilnahme), Betrag (Cent), überschrieben ja/nein, Grund, eingefrorene Spielerfelder (leer bis zum Einfrieren)
- `tournament_expenses`: Datum, Kostenpunkt (Text), Beschreibung, Betrag (Cent), Zahler (Kreditkarte oder Betreuer), Fremdwährungsnotiz, angelegt von
- `tournament_incomes`: Beschreibung, Betrag (Cent) (2b)
- `tournament_exports`: Turnier, Art (netXP oder Gastspieler), Zeitpunkt, Person, exportierte Zeilen (JSON) (2c)

Alle Beträge sind ganze Cent. **[meine Festlegung]** Spieler und Betreuer, die in Turnieren vorkommen, werden nie gelöscht.

## 11. Für die Umsetzung offen (nicht blockierend)

- Satz für „anderer Landesverband“ (trägt Torsten in der Verwaltung ein).
- Pflege der Vereinsnummer bei neu angelegten Vereinen nach Task 9b (beim Plan für 2c klären).
- Echte Anmeldung vor dem Echtbetrieb (eigenes Thema, siehe `STATUS.md`).
- Testpersonen für die Betreuerliste: Die vorhandenen Personen `trainer` und `trainer-kaderpflege` werden im Vorschau-Seed als Betreuer verknüpft, dazu ein zweiter erfundener Trainer, damit Bestätigen mit zwei Betreuern testbar ist.
- Gestaltung im Stil von Etappe 1. Die Druckansicht übernimmt das CSS aus dem Prototyp.

## 12. Meine Festlegungen zum Prüfen

1. Gerechnet wird nur auf dem Server (6).
2. Betreuerliste: Warnung bei Athlet und Betreuer zugleich, Pflege durch Administrator und Kaderpflege, kein Löschen (8.1).
3. Satz „anderer Landesverband“ leer heißt: Betrag von Hand (8.2).
4. Kostenpunkt „Vorschuss“ entfällt, stattdessen ein Feld je Betreuer (8.2, 8.6).
5. AK-Jahr = Jahr des Anfangsdatums, ohne Feld zum Überschreiben (8.3).
6. Anlegen durch Trainer und Administrator. Wer anlegt, ist automatisch Betreuer. Löschen nur in Planung (8.3).
7. Fall „Absage“ und Teilnahme „abgesagt“ hängen zusammen. Ein überschriebener Betrag braucht einen Grund (8.4).
8. Betreuer ändern nur selbst angelegte Ausgaben (8.5).
9. Fehlendes Bundesland bei einem BVBB-Verein sperrt „Zur Prüfung“ (8.7).
10. Nach dem Bestätigen sind die eigenen Ausgaben gesperrt, bis die Bestätigung zurückgenommen wird. Zurückgeben hebt alle Bestätigungen und das Einfrieren auf (8.8). „Geprüft“ lässt sich wieder öffnen (8.15).
11. netXP-Export nur durch Prüfer und Administrator (8.10).
12. netXP: Text in „Konkurrenzen“, keine Zeilen mit 0 €, eigene CSV für Gastspieler, kein Export bei fehlender Vereinsnummer (8.10).
13. Neues Feld nuLiga-ID in der Kaderliste, Gruppe `player.roster`, von Hand gepflegt (8.14).
14. PDF über den Browser, ohne Bibliothek auf dem Server (8.11).
