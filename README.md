# PV-Optimierung für IP-Symcon

**Ziel des PV-Optimierers ist es, Kosten durch negative Einspeisevergütungen möglichst zu vermeiden.** Wenn die Einspeisung ins Netz Geld kostet, soll der Solarstrom zuerst im eigenen Haus oder zum Laden des Autos genutzt werden. Erst wenn danach noch Überschuss ins Netz fliesst, begrenzt der PV-Optimierer die Wechselrichter.

Damit ergänzt der PV-Optimierer den Symcon Energie Manager um die Planung und Regelung nach der Einspeisevergütung. Der Energie Manager entscheidet weiterhin, welche Verbraucher wann und mit welcher Leistung laufen.

## Was fügt der PV-Optimierer hinzu?

| Funktion | Aufgabe des PV-Optimierers | Aufgabe des Energie Managers |
| --- | --- | --- |
| PV-Abregelung | Bei negativer Vergütung den verbleibenden Überschuss durch Eingriffe an den Wechselrichtern begrenzen. | Den Überschuss zuerst nach den eingestellten Verbraucherprioritäten verteilen. |
| Verdeckter Überschuss | Vor dem nächsten negativen Preisintervall eine aktive Begrenzung kurz aufheben, damit zusätzlich verfügbare Solarleistung sichtbar wird. | Erneut prüfen, ob z. B. Heizstäbe oder die Wallbox Leistung aufnehmen können. |
| Wallbox-Ladepause | Eine laufende Ladung in Automatik pausieren, wenn der erwartete PV-Überschuss im kommenden Minuspreisfenster für die Restladung bis 100 % reicht. | Beim Ende der Pause über Ladestart, Ladeleistung und Phasenumschaltung entscheiden. |

**Während ein Auto lädt**, greift die PV-Abregelung bei negativer Vergütung erst ein, wenn die Netzeinspeisung fünf Minuten lang durchgehend über 1 kW liegt. Ohne laufende Ladung gilt die normale Abregelungsgrenze. Die Ladeleistung bestimmt immer der Energie Manager.

## In fünf Schritten einrichten

1. **Modul installieren.** Im IP-Symcon Modul-Store nach dem vollständigen Namen **PV-Optimierung** suchen, das Modul von **mb-stern** installieren und eine Instanz **PV-Optimierung** anlegen.
2. **Energie Manager verbinden.** Dort unter **Energiepreise** die Variable **Marktdaten** des Symcon-Moduls **Strompreis** auswählen. Im PV-Optimierer auf **Energie Manager finden** klicken und die Auswahl übernehmen.
3. **Einspeisevergütung eintragen.** Währung, Anteil, Zuschläge und Abzüge gemäss Vertrag einstellen. Entscheidend ist die Vergütung nach allen Zu- und Abschlägen.
4. **Gewünschte Funktionen einrichten.**
   - **PV-Abregelung** – Anlagen übernehmen, Grenzwerte festlegen und die Zeilen in die gewünschte Reihenfolge ziehen. Die oberste steuerbare Anlage wird zuerst begrenzt. GoodWe und Hoymiles/OpenDTU werden automatisch erkannt.
   - **Wallbox-Ladepause** – Wallbox im Energie Manager auf **Automatisch** stellen, eine stündliche Solarprognose einrichten und bei Bedarf **Ladepause im Energie Manager einrichten** anklicken.
5. **Prüfen und einschalten.** Mit **Übernehmen** speichern, **Konfiguration prüfen** ausführen und die gewünschten Automatiken in der Kachel einschalten. Das **Protokoll** zeigt die Eingriffe und Rückgaben.

Die Wallbox-Kachel lernt auch aus Teil- und Überschussladungen. Ab fünf Prozentpunkten gibt es eine erste Schätzung, ab zehn zählt die Ladung für das [Ladeprofil](ANLEITUNG.md#wie-die-wallbox-ladeprofile-lernt).

[Ausführliche Anleitung zu Einstellungen, Regelung und Fehlersuche](ANLEITUNG.md)
