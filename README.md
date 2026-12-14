# SymconMyNissan – Nissan (Leaf ab ~2019 / Ariya) für IP-Symcon

Anbindung von Nissan-Fahrzeugen mit **neuer NissanConnect-Plattform** (EU, App
„NissanConnect Services") an IP-Symcon über die My-Nissan-Cloud. Technische
Vorlage: [dartnissanconnect](https://github.com/Tobiaswk/dartnissanconnect)
(Dart) – Auth-Flow (PKCE) und Endpunkte 1:1 nachgebaut.

## Funktionen

| Bereich | Lesen | Schreiben |
|---|---|---|
| Laden | Akkustand (%), Reichweite (km, mit/ohne Klima), Stecker, Ladestatus, Restladezeit, Kilometerstand | Laden starten/stoppen |
| Klima | – | Vorklimatisierung starten/stoppen mit Zieltemperatur |
| Fahrzeug | Fahrzeugliste suchen (Fahrzeuge suchen), Cloud-Refresh des Batteriestatus | – |

**Wichtig:** Inoffizielle API. Nissan kann Endpunkte, Client-IDs und Keys
jederzeit ändern. Bei Login-Fehlern die Konstanten am Anfang der `module.php`
mit der aktuellen Version von dartnissanconnect (`my_nissan_settings.dart`)
abgleichen. Rate-Limit beachten: Abfrageintervall mindestens 10–15 Minuten.

## Installation

1. Ordner `SymconMyNissan` nach `<Symcon>/modules/SymconMyNissan` kopieren
   und den IP-Symcon-Dienst neu starten (alternativ per Module Control als
   lokales Git-Repository einbinden, Branch `main`/`master` je nach Setup).
2. Instanz **MyNissan** anlegen (Kategorie „Nissan", Suchbegriff „Nissan Leaf"
   oder „NissanConnect").
3. E-Mail und Passwort des MyNissan-Kontos eintragen → **Fahrzeuge suchen**
   drücken, Formular neu öffnen, Fahrzeug (VIN) auswählen → Übernehmen.
4. Fertig. Der Timer ruft die Daten im eingestellten Intervall ab.

## Variablen

`Akkustand`, `Reichweite (konditioniert)`, `Reichweite (ohne Klima)`,
`Stecker`, `Lädt`, `Restladezeit (Minuten)`, `Kilometerstand`,
`Letzte Aktualisierung`. Schaltbar: `Laden`, `Klimatisierung`,
`Zieltemperatur` (mit Aktion, nutzbar in WebFront, Ablaufplänen, Skripten).

## PHP-Befehle (modulautomatisch über Prefix NSC)

```php
NSC_Update(int $InstanzID): void                 // Daten abrufen
NSC_DiscoverVehicles(int $InstanzID): string     // Fahrzeugliste (JSON)
NSC_TestConnection(int $InstanzID): bool
NSC_RefreshBatteryStatus(int $InstanzID): bool   // Cloud-Daten aktualisieren (weckt das Fahrzeug!)
NSC_StartCharging(int $InstanzID): bool
NSC_StopCharging(int $InstanzID): bool
NSC_StartClimate(int $InstanzID, int $Temperatur): bool
NSC_StopClimate(int $InstanzID): bool
```

## Hinweise / bekannte Einschränkungen

- Erste Version, noch nicht an einem echten Fahrzeug verifiziert – Debug-Ausgabe
  der Instanz prüfen, wenn etwas leer bleibt.
- Ariya-Modelle nutzen einen anderen Batterie-Endpunkt (v3 am bff-web); dieses
  Modul nutzt den Leaf-Pfad (v1 car-adapter) und liest bei Ariya ggf. keine
  Batteriewerte.
- `RefreshBatteryStatus` weckt das Fahrzeug über die Mobilfunkverbindung –
  sparsam einsetzen, sonst drohen Sperren durch Nissan.
- Zugangsdaten werden nur als Instanz-Properties gespeichert und nicht in die
  Debug-Ausgabe geschrieben.
