# Übergabe: Symcon-Modul „SEU EnPI Übersicht“ (Stand 14.12.2026, Version 1.1)

Diese Datei beschreibt Stand, Aufbau und Konventionen, damit die Arbeit in einem neuen Chat ohne
Vorwissen weitergehen kann. Zum Fortsetzen: ZIP hochladen und z. B. schreiben
„Lies UEBERGABE.md und README.md, dann …“.

## Zweck

IP-Symcon-Modul (PHP, Typ 3 Logik, Präfix `SEU`), das die Energieleistungskennzahlen der wesentlichen
Energieeinsätze (SEU) nach ISO 50001 automatisch und fortlaufend als HTML-Seite (~HTMLBox) erzeugt –
im Format des bisherigen Energieberichts (Tabelle „Entwicklung Stromanteil Druckluft gesamt pro Monat
in kWh und %“, Jahre 2020–2025) und in der Optik der bestehenden Seite „EnPI Kühlung (SEU)“.
Seit 1.1 zusätzlich energetische Ausgangsbasis (EnB) mit Einflussgrößen nach ISO 50006.

## Anforderungen des Anwenders (bisher)

- SEUs: Druckluft (bis 11/2026 eine SEU, ab 12/2026 getrennt in **Druckluft HD** und **Druckluft ND**,
  Gruppe „Druckluft“ führt die Reihe fort), **Maschinen**, **Prozesskälte**.
- Gesamtstrom = **Summe mehrerer Zähler**.
- Rohstoffeinsatz und Produktionsvolumen in **t**, monatliche **Handeingabe**, später **automatische
  Schnittstelle aus ERP proALPHA**.
- Altdaten 2020–2025 aus dem Screenshot übernommen (Druckluft kWh exakt, Gesamtstrom zurückgerechnet).
- Farbskala **relativ** wie im Bericht (niedrig grün, Median gelb, hoch rot). **Kein Ziel** anzeigen –
  stattdessen **Erwartungswert aus der Ausgangsbasis** (Entscheidung 14.12.2026).
- **Keine Kosten in Euro.**
- Optik wie „EnPI Kühlung (SEU)“: weißer Hintergrund, hellblau-graue Kacheln (#eef3f9) mit farbigem
  Großwert, Pastell-Badges, kursiv blau = laufender Monat, ≈ = ergänzt, Jahresentwicklung als Balken,
  Bewertung als Fließtext, „Jahr antippen für Monatsverlauf“.
- Muss auf **iPhone** funktionieren. Schrift **Poppins**, Textfarbe Grau.
- **Unabhängig** vom Modul KompressorMonitor (Druckluft-Dashboard, separates Paket).
- 1.1 (14.12.2026): EnB **Regressionsmodell** (empfohlen, gewählt); Einflussgrößen beim Anwender verfügbar:
  **Außentemperatur** und **Betriebsstunden Anlagen**; Wunsch: **alle Variablen als Auswahl offen halten**
  (keine fest verdrahteten Einflussgrößen, Schwellwerte als Einstellung); zusätzlich **Rest + SEU-Prüfung**.

## Dateien

| Datei | Inhalt |
|---|---|
| `SEUEnPI/library.json` | Bibliothek `{A3F1C8D2-5B7E-4E19-9C64-0D2E8B5A7F31}`, Version 1.1, Build 2 |
| `SEUEnPI/SEUEnPI/module.json` | Modul `{6C2E9A41-7D3B-4F58-9E0A-2B8C4D1F7A63}`, Präfix SEU |
| `SEUEnPI/SEUEnPI/form.json` | Formular; Platzhalter `%ASSIGN%`, `%TARGETS%`, `%DRIVERS%` werden in `GetConfigurationForm()` ersetzt, Listen `MonthList` und `ModelList` befüllt |
| `SEUEnPI/SEUEnPI/module.php` | gesamte Logik, Statistik und HTML/CSS (ohne externe Bibliotheken, ohne JS-Pflicht) |
| `Vorlage/*.csv` | Altdaten und Importvorlagen (Monatswerte, proALPHA breit, Einflussgrößen monatlich, DWD-Tageswerte) |
| `Test/stubs.php`, `Test/sim.php` | Symcon-Stubs (inkl. `AC_GetAggregatedValues`) und Simulation → `Test/demo.html` |

Wichtig: Nur `SEUEnPI/` gehört ins Symcon-Modulverzeichnis. Jeder Unterordner einer Bibliothek wird als
Modul gelesen (sonst Fehler „module.json fehlt“).

## Aufbau `module.php` (Abschnitte)

1. **Lebenszyklus**: `Create` (Properties inkl. `Drivers`, `Baselines`, `R2Min`, `PMax`, `MinMonths`,
   `SeuShareMin`, `CoverMin`, `RestFrom`; Attribute inkl. `BaseCfg`), `ApplyChanges` (Profile, Variablen je SEU
   und je EnB `_Exp/_EnPI/_Cusum`, Aufräumen alter `S_*`-Idents, Archiv), `LogBaselineChanges` (Vergleich mit
   `BaseCfg` → ChangeLog), `RequestAction`, `GetConfigurationForm` (Auswahllisten, Monats- und Modellliste).
2. **Öffentliche Funktionen**: Update, Render, SetMonthValue, SaveEntry, DeleteMonthValue, ImportCSV,
   LoadArchive (Zähler **und Einflussgrößen**), Export (inkl. Einflussgrößen, Erwartet, CUSUM), ResetData.
3. **Ablauf**: `Run` (Semaphore) → `DoUpdate`: `ReadMeters`, `ReadDrivers`, Import-Ordner (10 min), Modell,
   Variablen, HTML (bei Bedarf, `HtmlRefresh`, Monatswechsel).
4. **Zähler/Einflussgrößen lesen**: `ReadMeters`, `ReadDrivers` (T: `IntegrateDays` zeitgewichtet je Tag,
   C: Differenz via `Distribute(…, 'x')`, S: Stunden „ein“; Lücken > 6 h nicht überbrückt), `Distribute`,
   `ArchiveValueAt`, `Aggregated` (Tagesaggregate), `StatusHours` (Schaltzeitpunkte aus dem Archiv).
5. **Import/Eingabe**: `Store`, `DoImport` (lang/breit, Kopfzeilen, Zahlenformate, Windows-1252; Datum mit Tag +
   Temperatur-Einflussgröße → Tageswert `xd`), `ScanImportDir`, `Log` (ChangeLog, 300), `SyncInputs`.
6. **Datenmodell** `Model()` → `['months' => [YYYY-MM => r], 'now', 'nowKey', 'enb']` mit
   `r = mk, cur, tot, totP, e[name], p[name], m3[name], est[name], auto[name], raw, prod, src, flags, x[drv], xp[drv], xe[drv]`.
   Vorrang: Import/Eingabe (`imp`) vor Zählersumme. Gruppe = Import oder Summe der Mitglieder.
   `DriverMonth()`: Monatswerte der Einflussgrößen (Import vor Messung; Tagesmittel ab 12 h, sonst importierter
   Tageswert). `Entities()`, `Groups()`, `SEUs()`, `Meters()`, **`Drivers()`**, **`BaseRows()`**.
   6b. **Ausgangsbasis**: `EnB()` (je Ziel: Revisionen mit `fit`, `m[mk] = a, x, p, est, rev, rep, cur`, `cus[mk]`),
   `FitRev()` (Basis-Monate, Mittelwert/Verhältnis/Regression, automatische Vorwärtsauswahl nach korr. R²,
   max. 3 bzw. ⌊(n−1)/5⌋, Entfernen nicht signifikanter Größen, Ersatzmodell, Status ok/warn/fb/err,
   Hinweis bei negativem Koeffizienten), `Expected()`, `Series()`, `Ols()` (Normalgleichungen, `Invert` Gauß-Jordan),
   `R2`, `Cv` (CV(RMSE)), `PTwo`/`BetaI`/`BetaCf`/`GammaLn` (p-Wert t-Verteilung), `Formula`, `PList`, `Coef`.
7. **Variablen**: TotalMonth, je Entität `_Month`, `_Share`, `_SharePrev`, je EnB `_Exp`, `_EnPI`, `_Cusum`, Status.
8. **Hilfen**: ParseMonth, **ParseDay**, ParseKey (Aliase, `<SEU> m³`, Einflussgrößen), ParseNumber, Ident, N, Mix.
9. **Seite**: `RenderPage` (setzt `$enb`, `$drv`, `$restFrom`), `RestFrom`/`RestOk`, `PaneHead`, `Tile`, `Cmp`,
   `PaneOverview` (+ `EnBOverview`, `SeuCheck`), `ShareTable`, `PaneEntity` (+ `EnBCard`), `FullYears`,
   `Matrix` (Parameter `scaleMode` 'rel' | 'div' = um 100 %), `DivScale`, `StatusPill`, `ModelShort`, `EnbYtd`,
   `ActExpChart`, `CusumChart`, `SplitTable`, `YearBars`, `MonthPopup`, `PaneRef` (+ EnB Gesamtstrom,
   Einflussgrößen-Tabellen), `Assessment` (+ Satz zur normalisierten EnPI), `Ytd`.
10. **Diagramme**: `StackChart` (24 Monate, grau „nicht zugeordnet“ erst ab `restFrom`), `NiceTicks`, `Kilo`, `KiloS`.
11. **Farben**: `HeatScale`, `Heat3`, `Badge`, `Css()` mit Smartphone-Block `@media (max-width: 640px)`.

## Gespeicherte Daten (Attribute)

- `Months`: `{ "YYYY-MM": { v:{varId:Δroh}, p:{varId:true}, f:{varId:Text}, imp:{Schlüssel:Wert}, src:{Schlüssel:Quelle},
  x:{C|S+varId: Δ bzw. h}, xp:{key:true}, t:{T+varId: {Tag:[∫Wert·s, s]}}, xd:{dkey: {Tag: Wert}} } }`
  – Rohdaten, Faktor/Basistemperatur werden erst im Modell angewandt (später änderbar). `dkey` = `T<varId>`
  oder `N<Name>` bei Einflussgrößen ohne Variable.
- `Last`: `{varId: [Wert, Zeit], "x<key>": [Wert, Zeit]}` · `ChangeLog`: Liste `{t,m,k,o,n,s}` ·
  `State`: lastHtml, htmlMonth, lastScan · `BaseCfg`: letzter Stand der Ausgangsbasis (für das Protokoll).

## Design-Konstanten

Hintergrund #fff · Kacheln #eef3f9, Radius 10 · Karten weiß, Rand #e5e9f0 · Tabellenkopf #f3f5f8 ·
Zeile laufendes Jahr #f5f8fc · Titel #1f2937, Text #374151, grau #6b7280 · besser #16a34a, schlechter
#f97316/#ea580c · Badges: grün 221/243/227 Text 46/125/67, gelb 253/243/200 Text 161/110/0, rot 252/222/222
Text 200/50/50 (Gesamt kräftiger) · Balken 34/160/80 → 245/190/60 → 230/72/77 · Pills gelb #fdf3c8,
grün #dcf3e3, neutral #e9edf3, rot #fde2e2 · Modellbox #f6f8fb · CUSUM-Linie #1d4ed8, Abweichung
#86d6a0/#f9b98a · Erwartungswert gestrichelt #1f2937 · Schrift Poppins, Basisgröße `clamp(11px, 7.5px + .32vw, 14px)`.

## Testen

`php Test/sim.php` erzeugt `Test/demo.html` (Altdaten + simulierte Zähler ab 01/2025, Außentemperatur archiviert
ab 07/2025 + DWD-Tageswerte 01–06/2025 per CSV, Betriebsstunden, Kältemaschinen-Status, Maschinen 2026 +3 %,
Prozesskälte ab 04/2026 −10 %, HD/ND ab 01.12.2026, Stichtag 14.12.2026). `php Test/sim.php "2026-12-14 10:40" rev`
legt zusätzlich eine Basisanpassung Prozesskälte an (Protokoll, „Frühere Ausgangsbasis“).
Screenshots mit Playwright (Desktop 1680×1000, iPhone 390×844, mobile). Statistik gegen scipy geprüft.
Nur mit Stubs getestet, nicht in einem echten Symcon.

## Offene Punkte / mögliche Erweiterungen

- Zählerzuordnung Maschinen/Prozesskälte und Gesamtstrom-Hauptzähler beim Anwender noch eintragen.
- Einflussgrößen beim Anwender anlegen (Außentemperatur, Betriebsstunden) und archivieren; Basiszeitraum je SEU
  festlegen (z. B. 2025), Altdaten Temperatur ggf. als DWD-Tageswerte importieren.
- Druckluft-Monatswerte Jan–Nov 2026 aus der KAESER-Auswertung nachtragen.
- proALPHA-Schnittstelle: Exportformat mit der IT abstimmen (Import-Ordner oder JSON-RPC).
- SEU-Kriterium und Mindestabdeckung (Standard 5 % / 80 %) aus der energetischen Bewertung übernehmen.
- Ab 12/2027: eigene Ausgangsbasis für Druckluft HD und ND.
- Mögliche Erweiterungen: Abweichungsmeldung (Benachrichtigung bei Ist ÷ Erwartet über Schwelle), Grundlast/
  Nicht-Produktionszeiten, weitere Energieträger (Gas, Wärme), PDF-/Word-Export der Tabellen, Ereignisse/statische
  Faktoren als Markierung in den Diagrammen.
