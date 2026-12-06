# PV-Optimierung für IP-Symcon

Die Instanz berechnet aus dem Day-Ahead-Preis eine Einspeisevergütung und kann über eine Symcon-Aktion die Einspeisung freigeben oder sperren. Die HTML-SDK-Kachel zeigt PV-Messleistung, Solarprognose und Vergütungsverlauf.

## Einrichtung

1. In IP-Symcon ab Version 8.0 unter **Kern-Instanzen → Module Control** das Repository `https://github.com/mb-stern/PV-Optimierung.git` hinzufügen und eine Instanz **PV-Optimierung** anlegen.
2. Als Preisquelle **EPEX Spot über ENTSO-E** auswählen und den ENTSO-E Security Token, die EIC-Gebotszone und die IANA-Zeitzone eintragen. Die Vorgaben sind Schweiz und `Europe/Zurich`. Beispiele für andere Gebotszonen sind DE-LU (`10Y1001A1001A82H`), AT (`10YAT-APG------L`) und FR (`10YFR-RTE------C`).
3. Die Vergütungswährung, bei Bedarf den Wechselkurs in Zielwährung je 1 EUR, den prozentualen Anteil und den Abzug des Vergütungsvertrags eintragen. Der Fremdwährungswechselkurs wird manuell gepflegt.
4. Unter **PV-Anlagen** je eine Zeile für die GoodWe- und Hoymiles-OpenDTU-Instanz anlegen. Die zugehörige Leistung wird automatisch gefunden. Eine manuell gewählte numerische Leistungsvariable mit Einheit **W** oder **kW** hat Vorrang. Die Kachel zeigt die Leistung je Anlage im Sechs-Stunden-Verlauf und die Summe im separaten Diagramm. Beide verwenden Messwerte im Fünf-Minuten-Raster. Fehlt ein Messwert, bleibt die betreffende Anlage mit einem Strich sichtbar. Für diesen Zeitraum wird keine Gesamtleistung eingetragen.
5. Optional die Solarprognose auswählen. Für **Meteoblue PV Pro Day** API-Key und Anlagenparameter, für **Solcast Rooftop** API-Key und Rooftop Resource ID eintragen. Beide Quellen haben je Instanz ein separates tägliches Abruflimit in UTC. Auch manuelle und fehlgeschlagene Abrufe zählen. Bei mehreren Instanzen mit demselben API-Konto die Kontolimite aufteilen.
6. Die Instanz in der **Kachel-Visualisierung** hinzufügen. **Daten jetzt aktualisieren** verkürzt bei Bedarf die Wartezeit zum nächsten regulären Abruf und respektiert die Abruflimits sowie eine Mindestpause von einer Minute.

**Unterstützte Wechselrichter finden** listet die vorhandenen GoodWe- und Hoymiles-OpenDTU-Instanzen mit Pfad und Objekt-ID auf. Weitere Wechselrichter- oder Energiemanager-Module lassen sich ebenfalls als Symcon-Instanz auswählen. Deren Leistungs- und Aktionsvariablen werden in der jeweiligen Anlagenzeile manuell zugeordnet. Nur die integrierten Module haben eine automatische Zuordnung.

### Preise und Solarprognose

`Vergütung [Zielwährung/kWh] = Spot [EUR/MWh] ÷ 1000 × Wechselkurs × Anteil [%] ÷ 100 − Abzug [Zielwährung/kWh]`

Beispiel: 80 EUR/MWh, 0,95 CHF/EUR, ein Anteil von 90 % und 0,01 CHF/kWh Abzug ergeben 0,0584 CHF/kWh. Negative Spotpreise und negative Vergütungen bleiben erhalten.

Solcast liefert zeitaufgelöste Leistung in kW. Die Kachel stellt sie zusammen mit den Messwerten dar. Für den morgigen Ertrag integriert das Modul die Prognose über den vollständigen lokalen Kalendertag. Meteoblue `pvpro-day` liefert Tageswerte. Die Kachel zeigt sie in kWh in einem separaten Diagramm. Falls Meteoblue mehrere Energiefelder oder keine Einheiten liefert, den Feldnamen unter `data_day` und die Einheit im Formular angeben. Die eingestellte Zeitzone sollte dem Anlagenstandort entsprechen. Prognosen älter als 36 Stunden gelten als fehlend.

### Regelung

- Eine Einspeisung wird empfohlen, wenn die aktuelle Vergütung den konfigurierten Grenzwert erreicht. Wer die Prognoseprüfung aktiviert, legt zusätzlich einen Mindestwert für den prognostizierten Ertrag morgen fest.
- Im Modus **Bei vollem Speicher und negativer Vergütung** eine vorhandene Ladezustandsvariable in Prozent und die Vollgrenze auswählen. Die Regelung fordert das reduzierte Anlagenlimit nur an, wenn die Vergütung unter null liegt und der Speicher mindestens die Vollgrenze erreicht hat. Bei Vergütung ab null oder einem Ladezustand unter der Vollgrenze fordert sie das normale Limit an. Kann sie den Zustand aufgrund fehlender Daten nicht bestimmen, hält sie das letzte Limit. Die Kachel zeigt Ladezustand und Vollgrenze.
- Der Ausgabewert **Einspeiseempfehlung** ist zusammen mit **Einspeiseempfehlung verfügbar** auszuwerten. **Aktuelle Vergütung verfügbar** und **Solarprognose für morgen verfügbar** kennzeichnen gültige Werte. Preise und Prognosen ohne gültige Daten werden in der Kachel als Strich angezeigt.
- **Nur anzeigen** liest die Anlagenleistung. Für **Automatik (GoodWe / Hoymiles OpenDTU)** pro Wechselrichter ein normales und ein niedrigeres Limit setzen. GoodWe verwendet die Einspeisegrenze in ganzen Watt und setzt eine bereits aktive GoodWe-Einspeisebegrenzung voraus. Hoymiles verwendet die relative Wechselrichterleistung in ganzen Prozent. Die tatsächlich wirksame Untergrenze hängt vom Wechselrichter ab.
- Für andere Anlagen stehen benutzerdefinierte Aktionen zur Wahl. Die Boolean-Aktion setzt `true` als Freigabe und `false` als Sperre um. Bei einer numerischen Grenzwert-Aktion gelten die Einheit und der Wertebereich der gewählten Zielvariable.
- **Automatische Regelung für alle Anlagen** lässt sich im Instanzformular und in der Kachel ein- und ausschalten. Beide verwenden denselben gespeicherten Zustand. Die Regelung ist standardmässig aus und übernimmt beim Einschalten die nächste reguläre Auswertung. Beim Ausschalten bleiben die zuletzt gesetzten Limits bestehen. Die Messung und Einspeiseempfehlung laufen weiter.
- Bei fehlenden Regeldaten bleiben die Einstellungen standardmässig bestehen. Alternativ sendet die Regelung das reduzierte Limit bzw. fordert die Sperre an. Die Kachel zeigt pro Anlage, welches Limit in Symcon steht oder welche Aktion angefordert wurde. Die Symcon-Variable kann bereits aktualisiert sein, während der Wechselrichter den Befehl noch verarbeitet.
- Die drei Testschaltflächen im Instanzformular simulieren die Entscheidung bei ausreichender Vergütung, tiefer Vergütung und fehlenden Regeldaten. Sie zeigen mit den gespeicherten Einstellungen pro Anlage das vorgesehene Limit oder den Grund, weshalb kein Befehl möglich ist. Die Tests funktionieren auch bei ausgeschalteter Automatik und senden keine Schaltbefehle.
- Im Modus mit Speicherbedingung simuliert **Test: reduziertes Limit** den vollen Speicher mit negativer Vergütung. **Test: negative Vergütung bei teilvollem Speicher** zeigt die Freigabe desselben Preisszenarios bei geringerem Ladezustand.
- Bestehende Instanzen verwenden ihre bisherige Mess- und Schaltvariable, solange die Liste **PV-Anlagen** leer ist.

### Optional: Günstiges Laden über den Energie Manager

Unter **Netzladung und Energie Manager** lässt sich aus dem Day-Ahead-Preis ein Bezugspreis für einen dynamischen Tarif berechnen. Das Modul rechnet den Börsenpreis in die konfigurierte Währung pro kWh um und addiert den eingegebenen Bezugskostenaufschlag. Zum Aufschlag gehören die laut Vertrag zusätzlich anfallenden Kosten und Abgaben pro kWh. Die Einspeisevergütung verwendet weiterhin ihre eigenen Konditionen.

Im Energie Manager **Bezugspreise für Energie Manager** als **Energiepreise** auswählen. Für **Günstiges Laden** muss der Speicher ab Symcon 8.1 als direkt schaltbarer Energiespeicher eingerichtet sein. Danach lassen sich im PV-Modul optional die Energie-Manager-Variablen **Günstiges Laden (Aktiv)** und **Günstiges Laden (Maximalpreis)** des Speichers auswählen. Der Schalter in der PV-Kachel bedient dann denselben Schalter im Energie Manager. Die Simulation vergleicht einen Beispielpreis mit dessen Maximalpreis und führt keine Aktion aus. Die Strategie und die Ladebefehle bleiben beim Energie Manager.

## Schnittstellen

- [IP-Symcon Entwicklerdokumentation (llms.txt)](https://www.symcon.de/de/llms.txt)
- [Symcon HTML-SDK](https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/html-sdk/)
- [Symcon Energie Manager](https://www.symcon.de/de/service/dokumentation/modulreferenz/energie/energie-manager/)
- [Offizielles IP-Symcon-Strompreis-Modul](https://github.com/symcon/Strompreis)
- [ENTSO-E Transparency Platform API](https://transparencyplatform.zendesk.com/hc/en-us/articles/12786431986964-API-Guide)
- [Meteoblue Weather API](https://docs.meteoblue.com/en/weather-apis)
- [Solcast API](https://docs.solcast.com.au/)

## Betrieb mit dem Energie Manager

1. Im PV-Modul unter **Energie Manager und Netzanschluss** die Energie-Manager-Instanz auswählen. Das Modul verwendet deren Bezug und Überschuss im relativen Modus und liest die zugeordneten Marktdaten, PV-Messwerte, Verbraucher und den GoodWe-Speicher. Die Schweizer Marktpreise stammen aus den vorhandenen Zeitintervallen. Bei Symcons Strompreis-Modul werden dessen Basispreis, Zuschlag und Steuer für die Rückrechnung auf den Börsenpreis herausgerechnet.
2. **PV-Anlagen aus dem Energie Manager übernehmen** fügt die Messwerte zur Anlagenliste hinzu. Die Anlageneinträge starten im Modus **Nur anzeigen**. Für die Regelung die gewünschte Betriebsart und passende normale und reduzierte Grenzen speichern. Mit dem Modus **Bei vollem Speicher und negativer Vergütung** kann der Ladezustand aus dem Energie Manager kommen. Wo Netzeinspeisung gemessen wird, erhält GoodWe den ersten Stellbefehl, sofern sein Einspeiselimit aktiv ist. Bei anhaltender Einspeisung werden danach auch die weiteren regelbaren Anlagen begrenzt.
3. Unter **Bezugstarif** den Gesamtpreis pro kWh oder die getrennten Energie- und variablen Netzkosten eingeben. Für Hoch-/Niedertarif zusätzlich das lokale Niedertariffenster und gegebenenfalls ganze Wochenenden auswählen. Eingaben verwenden dieselbe Währung wie die Vergütung. Für EUR-Spotpreise und CHF-Abrechnung den Wechselkurs hinterlegen. Festpreise pro Monat bleiben separat.
4. **Vorladen aus dem Netz und spätere Rückspeisung freigeben** ist eine eigenständige Option. Sie setzt voraus, dass der GoodWe-Speicher im Energie Manager indirekt eingebunden ist und dessen Ladezustand, Kapazität und Leistungswerte verfügbar sind. Die Preisregel vergleicht den erwarteten Erlös mit dem Bezugspreis, den Speicherverlusten und dem eingegebenen Mindestüberschuss. Ladeziel, Reserve und beide Leistungsgrenzen bleiben konfigurierbar. Konditionen für die Rückspeisung von Netzstrom werden beim jeweiligen Stromanbieter vereinbart. Das Modul rechnet keine Netzkostenrückerstattung oder Herkunftsnachweise automatisch ein.
5. **Netzbezug begrenzen** deckelt die vom Modul angeforderte Batterieladeleistung mit dem gemessenen Bezug am Netzanschluss. Eine aktive Wallbox und Heizstäbe sind im Zählerwert bereits enthalten. Ausgewählte Verbraucher können zusätzlich über ihre Modusvariable im Energie Manager vorübergehend gesperrt werden. Bei negativer Vergütung kann das Modul ausgewählte Verbraucher für Überschuss freigeben, indem es sie in den Modus **Automatisch** versetzt. Die Gerätevoraussetzungen des Energie Managers gelten weiterhin. Die Automatik reagiert auf gemessene Werte und Schaltintervalle.
6. **Regelung simulieren** gibt die geplanten Aktionen für Vorladen, hohe Vergütung, negative Vergütung bei vollem Speicher, hohen Netzbezug und fehlende Daten aus. Optional erinnert ein Push-Hinweis über eine ausgewählte Symcon-Kachel-Visualisierung an das nächste Hochpreisfenster. Die Simulation zeigt den Hinweis als Text.

Bei **Gewichtete Tagesprognose** bestimmen die aktiven Anbieter und ihre Gewichte die Tagesprognose. Solcast liefert den untertägigen Leistungsverlauf, sofern dessen Daten vorliegen. **Prognose mit Messung vergleichen** wertet gespeicherte Vorhersagen für die letzten 14 Tage anhand der PV-Leistungsarchive aus. Tage mit angeforderter Abregelung werden ausgelassen. Ab drei vergleichbaren Tagen kann der vorgeschlagene Korrekturfaktor übernommen oder später zurückgesetzt werden.
