# SEU EnPI Übersicht – Symcon-Modul (Version 1.2)

Energieleistungskennzahlen (EnPI) der wesentlichen Energieeinsätze (SEU) nach ISO 50001,
automatisch und fortlaufend, im Format des Energieberichts: Jahre × Monate in kWh, Anteil am
Gesamtstrom mit Farbskala, kWh je t Rohstoffeinsatz und je t Produktion, optional kWh/m³.
Neu in 1.1: **energetische Ausgangsbasis (EnB) mit frei wählbaren Einflussgrößen** nach ISO 50006 –
Erwartungswert, Ist ÷ Erwartet, CUSUM – sowie **nicht zugeordneter Rest** und **SEU-Prüfung**.
Optik wie die Seite „EnPI Kühlung (SEU)“. **Eigenständig** – keine Abhängigkeit zu anderen Modulen.
Keine Ziele, keine Kosten in Euro.
Neu in 1.2: **Schalter „Rohstoffeinsatz und Produktionsvolumen (t) verwenden“** – Standard **aus**,
d. h. das Modul arbeitet zunächst **nur mit Energiewerten**. Die Tonnen kommen später über eine eigene Schnittstelle.

```
SEU_EnPI_Modul.zip
├─ SEUEnPI/                     ← NUR diesen Ordner nach Symcon/modules/ kopieren (Bibliothek)
│  ├─ library.json
│  ├─ README.md
│  └─ SEUEnPI/                  ← Modul (module.json, form.json, module.php)
├─ Vorlage/                     ← NICHT ins Modulverzeichnis
│  ├─ Altdaten_Druckluft_2020-2025.csv      ← Tabelle 12 aus dem Energiebericht
│  ├─ SEU_Monatswerte_Vorlage.csv           ← Importformat Monat;Schluessel;Wert
│  ├─ SEU_Monatswerte_breit_proALPHA.csv    ← Importformat Monat;Rohstoff;Produktion
│  ├─ Einflussgroessen_Monatswerte.csv      ← Monatswerte von Einflussgrößen (z. B. Betriebsstunden)
│  └─ Einflussgroessen_Tageswerte_DWD.csv   ← Tagesmittel der Außentemperatur (z. B. DWD)
├─ Test/                        ← Offline-Simulation ohne Symcon (php Test/sim.php → Test/demo.html)
├─ Vorschau/                    ← Screenshots Monitor und iPhone
└─ UEBERGABE.md                 ← Stand, Aufbau und Konventionen für die Weiterentwicklung
```

## 1. Installation / Update

> **Import über die Symcon-Oberfläche (Modulverwaltung / Modul hinzufügen):** dafür
> `SEUEnPI_Symcon_Installation.zip` verwenden – dort liegt `library.json` direkt in der obersten Ebene.
> Die Projekt-ZIP `SEU_EnPI_Modul.zip` (mit Vorlagen, Test, Vorschau) ist nicht zum Import gedacht.


1. Ordner `SEUEnPI` ins Modulverzeichnis kopieren (Windows `C:\ProgramData\Symcon\modules\`,
   Linux `/var/lib/symcon/modules/`) und Symcon neu starten – oder über die Modulverwaltung
   aus einem eigenen Git-Repository laden. Beim Update von 1.0 bleiben Instanz, Daten und GUIDs erhalten.
2. Instanz hinzufügen → **SEU EnPI** (Suche findet auch „SEU EnPI Übersicht“; beim Update: Instanz öffnen, „Änderungen übernehmen“).
3. Schrift Poppins wie bei den anderen Seiten unter `webfront/user/fonts/` (sonst „Google Fonts“ oder
   „Systemschrift“ wählen).
4. Variable **„SEU – EnPI-Übersicht“** (~HTMLBox) in die Kachel-Visu legen.

## 2. Einrichtung

| Bereich | Eintrag |
|---|---|
| SEUs | vorbelegt: Druckluft HD, Druckluft ND (Gruppe „Druckluft“), Maschinen, Prozesskälte. Spalte „Bewertungstext“ = eigener Text aus dem Energiebericht, erscheint vor der automatischen Bewertung |
| Zähler | nach „Änderungen übernehmen“ und erneutem Öffnen: Zuordnung, Art, Variable, Faktor |
| | Art **Energie (kWh)**: alle Hauptzähler → „Gesamtstrom“ (werden addiert); Unterverteilungen → SEU |
| | Art **Liefermenge (m³)**: Volumenzähler, z. B. SAM-Gesamtliefervolumen HD/ND → kWh/m³ |
| | Faktor 0,001 für Wh, 1000 für MWh, −1 zum Abziehen (Unterzähler, der schon in einem anderen steckt) |
| Bezugsgrößen (Rohstoff/Produktion) | **Schalter Tonnen verwenden (Standard aus = nur Energie)**, Bezeichnungen, Einheit (t), Import-Ordner (gilt auch für Energie und Einflussgrößen) |
| **Einflussgrößen** | beliebige Symcon-Variablen, siehe Abschnitt 4 |
| **Ausgangsbasis (EnB)** | je SEU, Gruppe oder Gesamtstrom: Basiszeitraum, Einflussgrößen, Modell, siehe Abschnitt 5 |
| Einstellungen | Titel, Anzeige ab Jahr (2020), Leseintervall, Seitenaktualisierung, Plausibilität, Schrift; **Modell gültig ab R² (0,75), signifikant bis p (0,10), Mindestanzahl Monate (12), SEU-Kriterium (5 %), Abdeckung aller SEU (80 %), „nicht zugeordnet“ ab (leer = automatisch)** |

Für Druckluft HD/ND je einen fortlaufenden Energiezähler wählen – z. B. die Variable
„Gesamtarbeit“ des jeweiligen SAM-ModBus-Geräts oder einen eigenen Stromzähler der Station.

### Altdaten und 2026

1. `Vorlage/Altdaten_Druckluft_2020-2025.csv` auf den Symcon-Server kopieren → Formular „CSV importieren“.
   Enthält „Druckluft“ (kWh laut Bericht) und „Gesamtstrom“ (aus den Anteilen zurückgerechnet und so
   abgestimmt, dass alle Monats- und Jahresanteile des Berichts exakt wieder entstehen).
2. Zähler und Einflussgrößen mit Archiv: „Zähler und Einflussgrößen aus Archiv nachladen“, z. B. 2025-01 bis 2026-12.
3. Fehlende Monate 2026 (z. B. Druckluft Jan–Nov aus der KAESER-Auswertung) per CSV
   (`2026-01;Druckluft;405112`) oder Formular. Diese Werte werden als **≈ ergänzt** markiert.

## 3. Die Seite

| Reiter | Inhalt |
|---|---|
| Übersicht | Kacheln (Gesamtstrom, Anteil aller SEU, Anteil je SEU, Klick öffnet die SEU), Monatsbalken je SEU (24 Monate), **EnB-Stand aller Bereiche** (Modell, R², Ist ÷ Erwartet, CUSUM, Status), **SEU-Prüfung** (letzte 12 Monate), Anteilstabellen laufendes Jahr und Vorjahr |
| je SEU / Gruppe | Kopf mit Status, 4 Kacheln, Stromverbrauch (kWh), Anteil am Gesamtstrom, **Ausgangsbasis und normalisierte EnPI** (Modell, Kacheln Ist ÷ Erwartet / Abweichung Vormonat / CUSUM, Diagramme Ist + Erwartungswert und Monatsabweichung + CUSUM, Modelldetails, Tabelle Ist ÷ Erwartet), kWh/t, kWh/m³, Aufteilung HD/ND, Jahresentwicklung, Bewertung |
| Bezugsgrößen | Gesamtstrom (mit EnB, falls festgelegt), Rohstoff, Produktion, Werk-kWh/t, **alle Einflussgrößen je Monat**, fehlende Eingaben, Eingabewege, Änderungsprotokoll |

- *kursiv blau* = laufender Monat · `*` = unvollständig · ≈ gepunktet = ergänzt (Eingabe/Import)
- Jahr in einer Tabelle antippen oder Verlaufssymbol in einer Kachel → **Monatsverlauf**.
- Vergleiche mit dem Vorjahr nur über abgeschlossene Monate, die in beiden Jahren vorliegen.
- **Nicht zugeordnet** (Gesamtstrom − SEU) erscheint erst ab dem Monat, in dem alle SEU erfasst sind
  (davor z. B. nur Druckluft in den Altdaten); vorher heißt der graue Balkenteil „übrige (SEU nicht erfasst)“.
- iPhone: Kacheln zweispaltig, Tabellen und Diagramme seitlich wischbar, Popup bildschirmfüllend.

## 4. Einflussgrößen (relevante Variablen nach ISO 50006)

Frei konfigurierbar im Bereich **Einflussgrößen** – beliebig viele, jede Symcon-Variable möglich.
**Rohstoffeinsatz, Produktionsvolumen und Kalendertage** stehen immer zur Verfügung.

| Art | Monatswert | Beispiel |
|---|---|---|
| Temperatur → Kühlgradtage | Σ (Tagesmittel − Basistemperatur) über alle wärmeren Tage, Einheit Kd | Außentemperatur für Prozesskälte (Basis z. B. 12 °C) |
| Temperatur → Heizgradtage | Σ (Basistemperatur − Tagesmittel) über alle kälteren Tage | Hallenheizung |
| Zähler fortlaufend | Differenz im Monat × Faktor | Betriebsstundenzähler Kompressoren (h), Stückzähler |
| Status Ein/Aus → Betriebsstunden | Stunden mit Status „ein“ (Wert > 0) | Betrieb Kältemaschine |
| Mittelwert je Monat | zeitgewichtetes Mittel | Außentemperatur Mittel, Netzdruck |
| nur Eingabe/Import | Monatswert aus CSV/Formular/Schnittstelle | Schichttage, Produktmix aus proALPHA |

- Tagesmittel werden aus den Live-Werten zeitgewichtet gebildet (ein Tag zählt ab 12 h Erfassung);
  Lücken über 6 h werden nicht überbrückt. Unvollständige Monate (*) gehen nicht in die Basis ein.
- Altdaten: Variable archivieren und „aus Archiv nachladen“ (Temperatur über Tagesaggregate, Status über die
  Schaltzeitpunkte) oder per CSV mit dem Namen der Einflussgröße als Schlüssel:
  Monatswert `2025-03;Laufzeit Kompressoren;612` · Tageswert (nur Temperatur/Mittelwert)
  `2025-03-01;Außentemperatur;4,2` oder `01.03.2025;Außentemperatur;4,2`. Eine Temperatur-Einflussgröße
  kann auch ganz **ohne Variable** nur aus importierten Tageswerten (z. B. DWD) gerechnet werden.
- Gespeicherter Monatswert hat Vorrang vor der Messung („Eingabe löschen“ hebt ihn auf).
- Einflussgrößen dürfen nicht aus der Energie der SEU selbst abgeleitet sein (z. B. Status „Leistung > x“).

## 5. Energetische Ausgangsbasis (EnB)

Im Bereich **Ausgangsbasis (EnB)** je SEU, Gruppe oder Gesamtstrom eine Zeile:

| Spalte | Inhalt |
|---|---|
| SEU / Bereich | Gesamtstrom, Gruppe (z. B. Druckluft) oder SEU |
| Basis von / bis | Basiszeitraum JJJJ-MM, üblich 12 Monate (z. B. 2025-01 bis 2025-12) |
| Einflussgröße 1–3 | feste Auswahl und/oder **„automatisch“**: alle Einflussgrößen werden geprüft, nur signifikante übernommen (vorwärts nach korrigiertem R², höchstens 3, bei 12 Monaten höchstens 2) |
| Modell | **Regression** (kWh = a + b₁·x₁ + …) · **Verhältnis** (kWh je Einflussgröße 1) · **Mittelwert je Tag** |
| gültig ab | Beginn des Berichtszeitraums (leer = Monat nach dem Basiszeitraum) |
| Begründung | z. B. „neue Kälteanlage“ – erscheint auf der Seite und im Änderungsprotokoll |

**Prüfung des Modells:** mindestens „Mindestanzahl Monate“ vollständige Monate, jede Einflussgröße
signifikant (p ≤ Grenze, t-Test), R² ≥ Mindestwert. Nicht signifikante Einflussgrößen werden mit Hinweis
entfernt; bleibt keine übrig, gilt „Mittelwert je Tag“ (**Ersatzmodell**). Ein negativer Koeffizient wird
als „fachlich prüfen“ gemeldet. Status: **Modell gültig** · **eingeschränkt** · **Ersatzmodell** · **keine Basis**.
Das Ergebnis steht im Formular unter „Ergebnis Ausgangsbasis“ (Formel, R², p-Werte, n, Status) und auf der Seite.

**Kennzahlen:** Erwartungswert = Modell mit den Einflussgrößen des Monats · **Ist ÷ Erwartet** (unter 100 % =
Verbesserung) · Abweichung kWh/% · **CUSUM** = Summe (Ist − Erwartet) seit „gültig ab“ (negativ = Einsparung).
Kennzahlen nur aus abgeschlossenen, vollständigen Monaten; fehlt eine Einflussgröße (z. B. Produktion des
Vormonats noch nicht eingegeben), bleibt der Erwartungswert leer.

**Anpassung der Ausgangsbasis (ISO 50001, 6.5):** neue Zeile für dieselbe SEU mit neuem Basiszeitraum,
„gültig ab“ und Begründung. Die alte Zeile bleibt stehen (Nachweis, „Frühere Ausgangsbasis“ auf der Seite);
die CUSUM beginnt ab „gültig ab“ neu. Jede neue, geänderte oder entfernte Zeile wird protokolliert.

Variablen je Bereich mit EnB (archiviert): Erwartungswert Vormonat, Ist ÷ Erwartet Vormonat, CUSUM.

## 6. Nicht zugeordnet und SEU-Prüfung

- **Rest** = Gesamtstrom − Summe aller SEU (Gruppen einmal gezählt), ab „nicht zugeordnet zeigen ab“
  bzw. automatisch ab dem ersten Monat mit allen SEU.
- **SEU-Prüfung** (Übersicht, letzte 12 abgeschlossene Monate): Anteil je SEU gegen das SEU-Kriterium,
  Abdeckung aller SEU gegen den Mindestwert, Rest in % und MWh – Grundlage für die energetische Bewertung (6.3).

## 7. Rohstoffeinsatz und Produktionsvolumen (t)

**Standard: ausgeschaltet (nur Energiewerte).** Dann gibt es keine kWh/t-Tabellen, keine Eingabevariablen,
keine Eingabefelder im Formular und keinen Hinweis „fehlt“; Rohstoff und Produktion stehen nicht als Einflussgröße
zur Auswahl (eine Ausgangsbasis, die sie nutzt, meldet „nicht verfügbar (Tonnen ausgeschaltet)“ und rechnet ohne sie).
Sobald die Schnittstelle steht: im Formular unter „Bezugsgrößen (Rohstoff/Produktion)“ einschalten, „Änderungen
übernehmen“, Formular neu öffnen. Schon importierte Tonnen bleiben gespeichert und erscheinen dann sofort.
Die Schnittstelle selbst ist noch nicht festgelegt; vorbereitet sind Import-Ordner (CSV) und `SEU_SetMonthValue`.

Mit eingeschaltetem Schalter:

| Weg | So geht's |
|---|---|
| WebFront / App | Variablen „Rohstoffeinsatz MM/JJJJ (t)“ und „Produktionsvolumen MM/JJJJ (t)“ – immer Vormonat |
| Formular | „Monatswerte eingeben“: Monat (JJJJ-MM), Werte, Speichern |
| Datei | CSV im Formular importieren oder in den Import-Ordner legen (alle 10 min, danach „erledigt“) |
| Schnittstelle proALPHA | ERP-Export `Monat;Rohstoff;Produktion` in den Import-Ordner oder `SEU_SetMonthValue($id, "2026-11", "Rohstoff", 1234.5);` per Skript/JSON-RPC |

Schlüssel: `Rohstoff`, `Produktion`, `Gesamtstrom`, jeder SEU- oder Gruppenname, `<SEU> m³` (Liefermenge),
jede Einflussgröße. Monat: `2026-11`, `11/2026`, `11.2026`, `202611` · Zahlen: `1.234,5` oder `1234.5`.
Jede Eingabe wird mit altem und neuem Wert protokolliert (ISO 50001, 7.5).

## 8. Datenhaltung und Prüfung

- Kalendermonate ab 00:00 Uhr. Zähler alle 60 s; Differenzen über Monatswechsel werden zeitanteilig verteilt.
- Zählerrücksprung und unplausible Sprünge (> „max. Leistung je Zähler“) werden verworfen und gemeldet.
- Gespeicherter Monatswert (Import/Eingabe) hat Vorrang vor dem Zählerwert – „Eingabe löschen“ hebt ihn auf.
- Variablen je SEU: Energie Monat, Anteil Monat, Anteil Vormonat (archiviert); je EnB siehe Abschnitt 5.
- Export aller Monatswerte (inkl. Einflussgrößen, Erwartungswert, CUSUM) als CSV nach `<Symcon>/enpi/`.

Funktionen: `SEU_Update`, `SEU_Render`, `SEU_SetMonthValue`, `SEU_SaveEntry`, `SEU_DeleteMonthValue`,
`SEU_ImportCSV`, `SEU_LoadArchive`, `SEU_Export`, `SEU_ResetData`.

## 9. Druckluft HD / ND

Bis 11/2026 eine SEU „Druckluft“, ab 12/2026 getrennt in **Druckluft HD** und **Druckluft ND**. Die Gruppe
**Druckluft** (= HD + ND) setzt die Reihe seit 2020 lückenlos fort. Für ISO 50001: Aufteilung mit Datum in
der energetischen Bewertung dokumentieren. Ausgangsbasis zunächst für die **Gruppe Druckluft**; HD und ND
bekommen eigene Zeilen, sobald 12 Monate getrennter Daten vorliegen (ab 12/2027).
