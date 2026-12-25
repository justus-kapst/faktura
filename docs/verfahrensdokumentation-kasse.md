# Verfahrensdokumentation Kasse (Vorlage)

Vorlage zum Ausfüllen. Die GoBD verlangen eine Beschreibung, wie Bargeld im
Betrieb erfasst, geprüft und aufbewahrt wird. Stellen in [Klammern] ergänzen,
nicht Zutreffendes streichen. Der Text ersetzt keine steuerliche Beratung.

## 1. Betrieb und Kasse

- Betrieb: [Name, Anschrift, Steuernummer]
- Tätigkeit und Art der Bargeschäfte: [z. B. Barzahlung von Rechnungen, Verkauf im Laden]
- Ort der Kasse: [Raum, Kassette]
- Kassenbuch geführt seit: [Datum], Anfangsbestand: [Betrag]
- Elektronisches Kassensystem mit TSE: [nein / ja, Bezeichnung]
- Zuständig: [Person], Vertretung: [Person]

## 2. Eingesetzte Programme

- Nextcloud [Version] mit der App Faktura [Version], betrieben von [Firma / Person] auf [Server, Standort]
- Zugriff haben: [Personen und Rollen in Faktura: Inhaber, Bearbeiter, Leser]
- Zugang zu Server und Datenbank haben: [Personen]
- Automatische Zugriffe (MCP, n8n): [keine / welche, wofür, wer prüft die Buchungen]

## 3. Ablauf

1. **Rechnung wird bar bezahlt:** Zahlung am selben Tag bei der Rechnung mit der Zahlungsart „Bar“ erfassen. Die Kassenbuchung entsteht von selbst.
2. **Verkauf ohne Rechnung:** am selben Tag im Kassenbuch über „Geld rein“ erfassen, jeder Verkauf einzeln mit Leistung, Betrag und Steuersatz.
   [Nur bei Verkauf von Waren an viele unbekannte Personen gegen Barzahlung: Tageseinnahme durch Zählen ermitteln, siehe Nr. 5.]
3. **Einkauf:** am selben Tag über „Geld raus“ erfassen, Quittung fotografieren oder scannen und anhängen.
4. **Privatentnahme, Privateinlage, Bank:** am selben Tag erfassen. Als Beleg dient der Bankbeleg oder der Eigenbeleg aus Faktura, unterschrieben von [Person].
5. **Kassensturz:** [täglich / wöchentlich] nach Geschäftsschluss durch [Person], mit Scheinen und Münzen. Abweichungen werden geklärt; nur ungeklärte werden als Kassendifferenz gebucht. [Offene Ladenkasse: täglich Kassenbericht als PDF erzeugen und unterschreiben.] Geld, das nach dem Zählen bewegt wird (z. B. Einzahlung auf die Bank), wird danach erfasst; der Kassenbericht weist es getrennt aus.
6. **Fehler:** nichts wird gelöscht. Falsche Buchungen werden mit Grund storniert oder über „Korrigieren“ ersetzt. Original und Storno bleiben sichtbar.
7. **Monatsabschluss:** bis zum [Tag] des Folgemonats durch [Person], nach einem Kassensturz.

## 4. Schutz vor Änderungen

- Buchungen haben eine lückenlose Nummer (KB-Jahr-Nummer), Zeitpunkt und Person der Erfassung.
- Faktura bietet keine Funktion zum Ändern oder Löschen von Kassenbuchungen. Ein negativer Bestand wird abgelehnt.
- Jede Buchung trägt eine Prüfsumme, Monatsabschlüsse sind miteinander verkettet, alle Vorgänge stehen im Prüfprotokoll. Spätere Eingriffe in die Datenbank fallen dadurch auf; verhindern lassen sie sich technisch nur über die Zugriffsrechte aus Nr. 2.

## 5. Belege und Aufbewahrung

- Papierbelege: [werden nach dem Scannen aufbewahrt in … / werden vernichtet, siehe Regelung zum ersetzenden Scannen]
- Digitale Belege und Monats-PDFs liegen in Nextcloud im Ordner [Pfad].
- Aufbewahrung: Kassenbuch, Kassenberichte und diese Beschreibung 10 Jahre, Belege 8 Jahre. Fristen beginnen mit dem Ende des Kalenderjahres. [Mit der Steuerberatung abstimmen.]

## 6. Datensicherung

- Sicherung: [Verfahren, z. B. Nextcloud AIO Backup], [täglich] um [Uhrzeit], Ziel: [Ort]
- Zweite Kopie außer Haus: [Ort]
- Wiederherstellung zuletzt geprüft am: [Datum], durch: [Person]

## 7. Prüfung durch das Finanzamt

- Ansprechperson bei einer Kassen-Nachschau: [Person], Vertretung: [Person]
- Daten: Kassenbuch → Export, Monat oder Jahr als CSV und PDF. Übergabe auf [USB-Stick / anderer Weg].
- Der gezählte Bestand muss jederzeit zum Kassenbuch passen (Kassensturzfähigkeit).

## 8. Änderungen an dieser Beschreibung

| Datum | Änderung | Person |
|---|---|---|
| [Datum] | Erste Fassung | [Person] |
