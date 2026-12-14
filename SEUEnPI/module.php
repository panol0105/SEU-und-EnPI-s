<?php

/**
 * SEU EnPI Übersicht
 *
 * Energieleistungskennzahlen der wesentlichen Energieeinsätze (SEU) nach ISO 50001:
 * Monatsenergie je SEU, Anteil am Gesamtstrom, kWh je t Rohstoffeinsatz und je t Produktion,
 * mit Volumenzähler zusätzlich kWh/m³.
 *
 * Eigenständiges Modul (keine Abhängigkeit zu anderen Modulen).
 *
 * Datenquellen:
 *  - Energiezähler (Symcon-Variablen, fortlaufende Zählerstände kWh) je SEU und für den Gesamtstrom
 *  - optional Volumenzähler (m³) je SEU, z. B. Liefermenge Druckluft → kWh/m³
 *  - Monatswerte per Handeingabe, CSV-Import, Import-Ordner oder SEU_SetMonthValue() (Schnittstelle ERP)
 *  - Einflussgrößen (relevante Variablen nach ISO 50006): beliebige Symcon-Variablen, frei wählbar
 *    (Temperatur → Kühl-/Heizgradtage, Zähler, Status → Stunden, Mittelwert, Eingabe/Import)
 *
 * Energetische Ausgangsbasis (EnB) je SEU, Gruppe oder Gesamtstrom: Regressionsmodell, Verhältnis oder
 * Mittelwert je Tag; daraus Erwartungswert, Abweichung, Ist ÷ Erwartet und CUSUM. Keine Ziele, keine Kosten.
 */
class SEUEnPI extends IPSModule
{
    private const ARCHIVE_GUID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const VIEWPORT = '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">';

    private const MON = ['J', 'F', 'M', 'A', 'M', 'J', 'J', 'A', 'S', 'O', 'N', 'D'];
    private const MON_LONG = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August',
        'September', 'Oktober', 'November', 'Dezember'];
    private const MON_SHORT = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];

    private const PALETTE = ['#1d4ed8', '#ea580c', '#0d9488', '#7c3aed', '#ca8a04', '#db2777', '#16a34a', '#0891b2'];

    private const DEFAULT_SEUS = [
        ['Name' => 'Druckluft HD', 'Group' => 'Druckluft', 'Text' => ''],
        ['Name' => 'Druckluft ND', 'Group' => 'Druckluft', 'Text' => ''],
        ['Name' => 'Maschinen', 'Group' => '', 'Text' => ''],
        ['Name' => 'Prozesskälte', 'Group' => '', 'Text' => '']
    ];

    private const GROUP_TEXT = [
        'Druckluft' => 'Druckluft (Hochdruck und Niederdruck) wird monatlich erfasst und ins Verhältnis zum '
            . 'Gesamtverbrauch gesetzt. Seit Dezember 2026 werden Hochdruck und Niederdruck als getrennte SEU geführt; '
            . 'die Gesamtbetrachtung läuft lückenlos weiter.'
    ];

    /** Arten der Einflussgrößen: [Bezeichnung, Speicherklasse] – T = Tagesmittel, C = Zählerdifferenz, S = Stunden */
    private const DRIVER_KINDS = [
        0 => ['Temperatur → Kühlgradtage', 'T'],
        1 => ['Temperatur → Heizgradtage', 'T'],
        2 => ['Zähler fortlaufend (Differenz je Monat)', 'C'],
        3 => ['Status Ein/Aus → Betriebsstunden', 'S'],
        4 => ['Mittelwert je Monat', 'T'],
        5 => ['nur Eingabe/Import', '']
    ];

    /** fest eingebaute Einflussgrößen (immer verfügbar) */
    private const BUILTIN = ['Rohstoff', 'Produktion', 'Kalendertage'];

    private const MODEL_NAMES = [0 => 'Regression', 1 => 'Verhältnis', 2 => 'Mittelwert je Tag'];

    /** Hinweise während eines Laufs */
    private $issues = [];
    private $warns = [];

    // ============================================
    // 1. LEBENSZYKLUS
    // ============================================

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('SEUs', json_encode(self::DEFAULT_SEUS, JSON_UNESCAPED_UNICODE));
        $this->RegisterPropertyString('Meters', '[]');

        $this->RegisterPropertyString('Title', 'Energieleistungskennzahlen (EnPI) · SEU');
        $this->RegisterPropertyBoolean('UseMass', false);
        $this->RegisterPropertyString('RawLabel', 'Rohstoffeinsatz');
        $this->RegisterPropertyString('ProdLabel', 'Produktionsvolumen');
        $this->RegisterPropertyString('MassUnit', 't');
        $this->RegisterPropertyInteger('StartYear', 2020);
        $this->RegisterPropertyInteger('Interval', 60);
        $this->RegisterPropertyInteger('HtmlRefresh', 900);
        $this->RegisterPropertyFloat('MaxPowerKW', 20000);
        $this->RegisterPropertyString('ImportDir', '');
        $this->RegisterPropertyBoolean('Logging', true);
        $this->RegisterPropertyString('Font', 'lokal');

        // Einflussgrößen und energetische Ausgangsbasis (ISO 50006)
        $this->RegisterPropertyString('Drivers', '[]');
        $this->RegisterPropertyString('Baselines', '[]');
        $this->RegisterPropertyFloat('R2Min', 0.75);
        $this->RegisterPropertyFloat('PMax', 0.10);
        $this->RegisterPropertyInteger('MinMonths', 12);
        $this->RegisterPropertyFloat('SeuShareMin', 5.0);
        $this->RegisterPropertyFloat('CoverMin', 80.0);
        $this->RegisterPropertyString('RestFrom', '');

        $this->RegisterAttributeString('Months', '{}');
        $this->RegisterAttributeString('Last', '{}');
        $this->RegisterAttributeString('ChangeLog', '[]');
        $this->RegisterAttributeString('State', '{}');
        $this->RegisterAttributeString('BaseCfg', '');

        $this->RegisterTimer('Update', 0, 'SEU_Update($_IPS[\'TARGET\']);');
    }


    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->Profiles();

        $this->RegisterVariableString('Report', 'SEU – EnPI-Übersicht', '~HTMLBox', 1);
        $this->RegisterVariableString('Status', 'Status', '', 2);
        $this->RegisterVariableFloat('TotalMonth', 'Gesamtstrom: Energie Monat', 'SEU.kWh', 3);
        $keep = ['Report', 'Status', 'TotalMonth'];

        // Eingabe Rohstoff/Produktion nur, wenn Tonnen verwendet werden
        if ($this->Mass()) {
            $this->RegisterVariableFloat('InRaw', 'Rohstoffeinsatz Vormonat', 'SEU.t', 4);
            $this->RegisterVariableFloat('InProd', 'Produktionsvolumen Vormonat', 'SEU.t', 5);
            $this->EnableAction('InRaw');
            $this->EnableAction('InProd');
            array_push($keep, 'InRaw', 'InProd');
        } else {
            foreach (['InRaw', 'InProd'] as $ident) {
                if (@$this->GetIDForIdent($ident)) {
                    $this->UnregisterVariable($ident);
                }
            }
        }
        $log = ['TotalMonth'];
        $pos = 10;

        foreach ($this->Entities() as $e) {
            $id = $e['ident'];
            $this->RegisterVariableFloat($id . '_Month', $e['name'] . ': Energie Monat', 'SEU.kWh', $pos++);
            $this->RegisterVariableFloat($id . '_Share', $e['name'] . ': Anteil Monat', 'SEU.Pct', $pos++);
            $this->RegisterVariableFloat($id . '_SharePrev', $e['name'] . ': Anteil Vormonat', 'SEU.Pct', $pos++);
            array_push($keep, $id . '_Month', $id . '_Share', $id . '_SharePrev');
            array_push($log, $id . '_Month', $id . '_SharePrev');
        }

        // Ausgangsbasis: Erwartungswert, Ist ÷ Erwartet und CUSUM je SEU/Gruppe/Gesamtstrom mit EnB
        $pos = 200;
        foreach (array_keys($this->BaseRows()) as $t) {
            $id = self::Ident($t);
            $this->RegisterVariableFloat($id . '_Exp', $t . ': Erwartungswert Vormonat', 'SEU.kWh', $pos++);
            $this->RegisterVariableFloat($id . '_EnPI', $t . ': Ist ÷ Erwartet Vormonat', 'SEU.Pct', $pos++);
            $this->RegisterVariableFloat($id . '_Cusum', $t . ': CUSUM (Ist − Erwartet)', 'SEU.kWh', $pos++);
            array_push($keep, $id . '_Exp', $id . '_EnPI', $id . '_Cusum');
            array_push($log, $id . '_Exp', $id . '_EnPI', $id . '_Cusum');
        }

        $this->LogBaselineChanges();

        // Variablen gelöschter oder umbenannter SEUs entfernen
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            $obj = IPS_GetObject($child);
            $ident = (string)($obj['ObjectIdent'] ?? '');
            if ($ident !== '' && strpos($ident, 'S_') === 0 && !in_array($ident, $keep, true)) {
                $this->UnregisterVariable($ident);
            }
        }

        $this->SetupArchive($log);
        $this->SetTimerInterval('Update', max(15, $this->ReadPropertyInteger('Interval')) * 1000);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->Render();
        }
    }


    /** Änderungen an der Ausgangsbasis mit Begründung ins Änderungsprotokoll (ISO 50001, 6.5 und 7.5) */
    private function LogBaselineChanges(): void
    {
        $new = $this->BaseRows();
        $flat = [];
        foreach ($new as $t => $revs) {
            foreach ($revs as $r) {
                $flat[$t . '|' . $r['validFrom']] = $r;
            }
        }
        $cfg = json_encode($flat, JSON_UNESCAPED_UNICODE);
        $oldCfg = $this->ReadAttributeString('BaseCfg');

        if ($oldCfg === $cfg) {
            return;
        }

        $old = $oldCfg === '' ? null : json_decode($oldCfg, true);

        if (is_array($old)) {
            foreach ($flat as $k => $r) {
                $desc = 'Basis ' . self::MonthLabel($r['from']) . '–' . self::MonthLabel($r['to']) . ', '
                    . self::MODEL_NAMES[$r['model']] . ($r['drivers'] ? ' (' . implode(', ', $r['drivers']) . ')' : '');
                if (!isset($old[$k])) {
                    $this->Log($r['validFrom'], 'EnB ' . $r['target'], null, null, 'neu: ' . $desc . ($r['note'] !== '' ? ' – ' . $r['note'] : ''));
                } elseif (json_encode($old[$k], JSON_UNESCAPED_UNICODE) !== json_encode($r, JSON_UNESCAPED_UNICODE)) {
                    $this->Log($r['validFrom'], 'EnB ' . $r['target'], null, null, 'geändert: ' . $desc . ($r['note'] !== '' ? ' – ' . $r['note'] : ''));
                }
            }
            foreach ($old as $k => $r) {
                if (!isset($flat[$k])) {
                    $this->Log((string)($r['validFrom'] ?? ''), 'EnB ' . ($r['target'] ?? ''), null, null, 'entfernt');
                }
            }
        }

        $this->WriteAttributeString('BaseCfg', $cfg);
    }


    public function RequestAction($Ident, $Value)
    {
        $prev = date('Y-m', strtotime('first day of last month', $this->Now()));

        switch ($Ident) {
            case 'InRaw':
                $this->Store($prev, 'Rohstoff', (float)$Value, 'Eingabe WebFront');
                break;
            case 'InProd':
                $this->Store($prev, 'Produktion', (float)$Value, 'Eingabe WebFront');
                break;
            default:
                throw new Exception('Unbekannte Variable ' . $Ident);
        }

        $this->SetValue($Ident, (float)$Value);
        $this->Render();
    }


    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);

        // Auswahl der Zähler-Zuordnung aus der SEU-Liste
        $opts = [['caption' => 'Gesamtstrom (Summe Hauptzähler)', 'value' => 'Gesamtstrom']];
        foreach ($this->SEUs() as $s) {
            $opts[] = ['caption' => $s['Name'], 'value' => $s['Name']];
        }

        // Monatswerte der letzten 24 Monate
        $model = $this->Model();
        $rows = [];
        $from = date('Y-m', strtotime('-23 months', strtotime(date('Y-m-01', $this->Now()))));

        foreach (array_reverse($model['months'], true) as $mk => $r) {
            if ($mk < $from) {
                break;
            }
            $rows[] = [
                'Month' => self::MonthLabel($mk),
                'Total' => $r['tot'] === null ? '–' : self::N($r['tot']) . ' kWh',
                'Raw' => $r['raw'] === null ? '–' : self::N($r['raw'], 1),
                'Prod' => $r['prod'] === null ? '–' : self::N($r['prod'], 1),
                'Src' => implode(', ', array_unique(array_values($r['src'])))
            ];
        }

        // Auswahl für die Ausgangsbasis: Gesamtstrom, Gruppen und SEUs
        $targets = [['caption' => 'Gesamtstrom', 'value' => 'Gesamtstrom']];
        foreach ($this->Entities() as $e) {
            $targets[] = ['caption' => ($e['kind'] === 'group' ? 'Gruppe ' : '') . $e['name'], 'value' => $e['name']];
        }

        // Auswahl der Einflussgrößen
        $drv = [['caption' => '–', 'value' => ''], ['caption' => 'automatisch (alle prüfen)', 'value' => 'auto']];
        foreach ($this->Drivers() as $d) {
            $drv[] = ['caption' => $d['label'] . ($d['unit'] !== '' ? ' (' . $d['unit'] . ')' : ''), 'value' => $d['name']];
        }

        array_walk_recursive($form, static function (&$v, $k) use ($opts, $targets, $drv) {
            if ($v === '%ASSIGN%') {
                $v = $opts;
            } elseif ($v === '%TARGETS%') {
                $v = $targets;
            } elseif ($v === '%DRIVERS%') {
                $v = $drv;
            }
        });

        // Ergebnis der Modelle
        $mrows = [];
        foreach ($model['enb'] as $t => $b) {
            foreach ($b['revs'] as $rev) {
                $f = $rev['fit'];
                $mrows[] = [
                    'Target' => $t,
                    'Base' => self::MonthLabel($rev['from']) . '–' . self::MonthLabel($rev['to']) . ' · ab ' . self::MonthLabel($rev['validFrom']),
                    'Formula' => $this->Formula($f),
                    'R2' => $f['r2'] !== null ? self::N($f['r2'], 2) : '–',
                    'P' => $this->PList($f),
                    'N' => (string)$f['n'],
                    'Status' => self::STATUS_TEXT[$f['status']] . ($f['msgs'] ? ': ' . implode('; ', $f['msgs']) : ''),
                    'rowColor' => ['ok' => '#dcf3e3', 'warn' => '#fdf3c8', 'fb' => '#e9edf3', 'err' => '#fde2e2'][$f['status']]
                ];
            }
        }
        if (!$mrows) {
            $mrows[] = ['Target' => '–', 'Base' => '', 'Formula' => 'Noch keine Ausgangsbasis festgelegt (Bereich „Ausgangsbasis (EnB)“).',
                'R2' => '', 'P' => '', 'N' => '', 'Status' => ''];
        }

        self::InjectValues($form, 'MonthList', $rows);
        self::InjectValues($form, 'ModelList', $mrows);

        if (!$this->Mass()) {
            self::HideMassElements($form);
        }

        $now = $this->Now();
        self::SetElement($form, 'EntryMonth', date('Y-m', strtotime('first day of last month', $now)));
        self::SetElement($form, 'ArchFrom', date('Y', $now) . '-01');
        self::SetElement($form, 'ArchTo', date('Y-m', $now));

        return json_encode($form);
    }


    private static function SetElement(array &$node, string $name, $value): void
    {
        foreach ($node as $k => &$v) {
            if (is_array($v)) {
                if (($v['name'] ?? null) === $name && isset($v['type']) && $v['type'] !== 'List') {
                    $v['value'] = $value;
                }
                self::SetElement($v, $name, $value);
            }
        }
        unset($v);
    }


    /** Nur Energiewerte: Eingabe Rohstoff/Produktion und ihre Spalten im Formular ausblenden */
    private static function HideMassElements(array &$form): void
    {
        foreach ($form['actions'] as &$a) {
            $names = array_column($a['items'] ?? [], 'name');
            if (($a['type'] ?? '') === 'Label' && strpos((string)($a['caption'] ?? ''), 'Monatswerte eingeben') === 0) {
                $a['visible'] = false;
            } elseif (in_array('EntryMonth', $names, true)) {
                $a['visible'] = false;
            } elseif (($a['name'] ?? '') === 'MonthList') {
                foreach ($a['columns'] as &$c) {
                    if (in_array($c['name'], ['Raw', 'Prod'], true)) {
                        $c['visible'] = false;
                    }
                }
                unset($c);
            }
        }
        unset($a);

        foreach ($form['elements'] as &$e) {
            if (($e['caption'] ?? '') !== 'Bezugsgrößen (Rohstoff/Produktion)') {
                continue;
            }
            foreach ($e['items'] as &$it) {
                if (in_array($it['name'] ?? '', ['RawLabel', 'ProdLabel', 'MassUnit'], true)) {
                    $it['visible'] = false;
                }
            }
            unset($it);
        }
        unset($e);
    }


    private static function InjectValues(array &$node, string $name, array $values): void
    {
        foreach ($node as $k => &$v) {
            if (is_array($v)) {
                if (($v['name'] ?? null) === $name && ($v['type'] ?? '') === 'List') {
                    $v['values'] = $values;
                }
                self::InjectValues($v, $name, $values);
            }
        }
        unset($v);
    }


    // ============================================
    // 2. ÖFFENTLICHE FUNKTIONEN
    // ============================================

    public function Update(): void
    {
        $this->Run(false);
    }


    public function Render(): void
    {
        $this->Run(true);
    }


    /**
     * Monatswert setzen (Schnittstelle, z. B. ERP proALPHA über JSON-RPC oder Skript).
     * Month: 2026-11, 11/2026, 11.2026 oder 202611 · Key: Rohstoff, Produktion, Gesamtstrom oder SEU-/Gruppenname
     */
    public function SetMonthValue(string $Month, string $Key, float $Value): string
    {
        $m = self::ParseMonth($Month);
        $k = $this->ParseKey($Key);

        if ($m === null) {
            return 'Monat nicht erkannt: ' . $Month;
        }
        if ($k === null) {
            return 'Schlüssel nicht erkannt: ' . $Key . ' (Rohstoff, Produktion, Gesamtstrom, SEU-Name oder Einflussgröße)';
        }

        $this->Store($m, $k, $Value, 'Schnittstelle');
        $this->SyncInputs();

        return 'gespeichert: ' . self::MonthLabel($m) . ' · ' . $k . ' = ' . self::N($Value, 3);
    }


    /** Eingabe aus dem Instanzformular */
    public function SaveEntry(string $Month, float $Raw, float $Prod): string
    {
        $m = self::ParseMonth($Month);

        if ($m === null) {
            return 'Monat bitte als JJJJ-MM eingeben, z. B. ' . date('Y-m', strtotime('first day of last month', $this->Now()));
        }

        $msg = [];

        if ($Raw > 0) {
            $this->Store($m, 'Rohstoff', $Raw, 'Eingabe Formular');
            $msg[] = $this->ReadPropertyString('RawLabel') . ' ' . self::N($Raw, 1);
        }
        if ($Prod > 0) {
            $this->Store($m, 'Produktion', $Prod, 'Eingabe Formular');
            $msg[] = $this->ReadPropertyString('ProdLabel') . ' ' . self::N($Prod, 1);
        }

        if (!$msg) {
            return 'Keine Werte > 0 eingegeben.';
        }

        $this->SyncInputs();
        $this->Render();

        return self::MonthLabel($m) . ' gespeichert: ' . implode(' · ', $msg) . ' ' . $this->ReadPropertyString('MassUnit');
    }


    /** Monatswert löschen (Import oder Eingabe), danach gilt wieder der Zählerwert */
    public function DeleteMonthValue(string $Month, string $Key): string
    {
        $m = self::ParseMonth($Month);
        $k = $this->ParseKey($Key);

        if ($m === null || $k === null) {
            return 'Monat oder Schlüssel nicht erkannt.';
        }

        $months = $this->Months();

        if (!isset($months[$m]['imp'][$k])) {
            return 'Kein gespeicherter Wert für ' . self::MonthLabel($m) . ' · ' . $k;
        }

        $old = $months[$m]['imp'][$k];
        unset($months[$m]['imp'][$k], $months[$m]['src'][$k]);
        $this->WriteAttributeString('Months', json_encode($months, JSON_UNESCAPED_UNICODE));
        $this->Log($m, $k, $old, null, 'gelöscht');
        $this->Render();

        return 'gelöscht: ' . self::MonthLabel($m) . ' · ' . $k;
    }


    /**
     * CSV importieren. Formate:
     *  lang:  Monat;Schluessel;Wert            (z. B. 2026-11;Rohstoff;1234,5)
     *  breit: Monat;Rohstoff;Produktion;...    (Kopfzeile mit Schlüsseln)
     */
    public function ImportCSV(string $Path): string
    {
        $r = $this->DoImport(trim($Path), 'Import ' . basename(trim($Path)));
        $this->SyncInputs();
        $this->Render();

        return $r;
    }


    /** Zählerwerte vergangener Monate aus dem Symcon-Archiv nachladen (From/To: JJJJ-MM) */
    public function LoadArchive(string $From, string $To): string
    {
        $f = self::ParseMonth($From);
        $t = self::ParseMonth($To);

        if ($f === null || $t === null || $f > $t) {
            return 'Zeitraum bitte als JJJJ-MM bis JJJJ-MM angeben.';
        }

        $list = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);

        if (!$list || !function_exists('AC_GetLoggedValues')) {
            return 'Kein Archiv gefunden.';
        }

        $ac = $list[0];
        $months = $this->Months();
        $last = $this->LastValues();
        $now = $this->Now();
        $nowKey = date('Y-m', $now);
        $out = [];

        foreach ($this->Meters() as $mt) {

            $v = $mt['var'];

            if (!IPS_VariableExists($v) || !AC_GetLoggingStatus($ac, $v)) {
                $out[] = $mt['label'] . ': nicht archiviert';
                continue;
            }

            $n = 0;

            for ($mk = $f; $mk <= $t; $mk = date('Y-m', strtotime($mk . '-01 +1 month'))) {

                $start = strtotime($mk . '-01 00:00:00');
                $end = strtotime('+1 month', $start);

                if ($start >= $now) {
                    break;
                }

                $a = self::ArchiveValueAt($ac, $v, $start);

                if ($a === null) {
                    // erster Wert im Monat, falls die Aufzeichnung später beginnt
                    $first = @AC_GetLoggedValues($ac, $v, $start, $end - 1, 0);
                    if (!is_array($first) || !$first) {
                        continue;
                    }
                    $row = end($first);
                    $a = [(float)$row['Value'], (int)$row['TimeStamp']];
                    $partial = true;
                } else {
                    $partial = false;
                }

                if ($mk === $nowKey) {
                    $b = [(float)GetValue($v), $now];
                } else {
                    $b = self::ArchiveValueAt($ac, $v, $end);
                }

                if ($b === null) {
                    continue;
                }

                $d = $b[0] - $a[0];

                if ($d < 0) {
                    $months[$mk]['f'][(string)$v] = 'Zählerrücksprung';
                    continue;
                }

                $months[$mk]['v'][(string)$v] = round($d, 4);

                if ($partial) {
                    $months[$mk]['p'][(string)$v] = true;
                } else {
                    unset($months[$mk]['p'][(string)$v]);
                }
                unset($months[$mk]['f'][(string)$v]);

                if ($mk === $nowKey) {
                    $last[(string)$v] = [$b[0], $now];
                }

                $n++;
            }

            $out[] = $mt['label'] . ': ' . $n . ' Monate';
        }

        // Einflussgrößen
        foreach ($this->Drivers() as $d) {

            if ($d['cls'] === '' || $d['var'] <= 0) {
                continue;
            }

            $v = $d['var'];
            $key = $d['key'];

            if (!IPS_VariableExists($v) || !AC_GetLoggingStatus($ac, $v)) {
                $out[] = $d['label'] . ': nicht archiviert';
                continue;
            }

            $n = 0;

            for ($mk = $f; $mk <= $t; $mk = date('Y-m', strtotime($mk . '-01 +1 month'))) {

                $start = strtotime($mk . '-01 00:00:00');
                $end = min($now, strtotime('+1 month', $start));

                if ($start >= $now) {
                    break;
                }

                if ($d['cls'] === 'T') {
                    $rows = self::Aggregated($ac, $v, 1, $start, $end - 1);
                    if (!$rows) {
                        continue;
                    }
                    $days = [];
                    foreach ($rows as $row) {
                        $dur = (int)($row['Duration'] ?? 86400);
                        $dur = $dur > 0 ? $dur : 86400;
                        $days[(string)(int)date('j', (int)$row['TimeStamp'])] = [round((float)$row['Avg'] * $dur, 1), $dur];
                    }
                    $months[$mk]['t'][$key] = $days;
                } elseif ($d['cls'] === 'C') {
                    $a = self::ArchiveValueAt($ac, $v, $start);
                    $b = $mk === $nowKey ? [(float)GetValue($v), $now] : self::ArchiveValueAt($ac, $v, $end);
                    if ($a === null || $b === null || $b[0] < $a[0]) {
                        continue;
                    }
                    $months[$mk]['x'][$key] = round($b[0] - $a[0], 4);
                    unset($months[$mk]['xp'][$key]);
                } else {
                    $h = self::StatusHours($ac, $v, $start, $end);
                    if ($h === null) {
                        continue;
                    }
                    $months[$mk]['x'][$key] = round($h[0], 3);
                    if ($h[1]) {
                        $months[$mk]['xp'][$key] = true;
                    } else {
                        unset($months[$mk]['xp'][$key]);
                    }
                }

                if ($mk === $nowKey) {
                    $last['x' . $key] = [(float)GetValue($v), $now];
                }

                $n++;
            }

            $out[] = $d['label'] . ': ' . $n . ' Monate';
        }

        ksort($months);
        $this->WriteAttributeString('Months', json_encode($months, JSON_UNESCAPED_UNICODE));
        $this->WriteAttributeString('Last', json_encode($last));
        $this->Render();

        return "Archiv " . self::MonthLabel($f) . ' – ' . self::MonthLabel($t) . ":\n" . implode("\n", $out);
    }


    /** Monatswerte aller SEUs als CSV in <Kernel>/enpi/ schreiben */
    public function Export(): string
    {
        $model = $this->Model();
        $ents = $this->Entities();
        $mass = $this->Mass();
        $head = ['Monat', 'Gesamtstrom kWh'];
        if ($mass) {
            array_push($head, $this->ReadPropertyString('RawLabel') . ' ' . $this->ReadPropertyString('MassUnit'),
                $this->ReadPropertyString('ProdLabel') . ' ' . $this->ReadPropertyString('MassUnit'));
        }

        foreach ($ents as $e) {
            $head[] = $e['name'] . ' kWh';
            $head[] = $e['name'] . ' Anteil %';
        }

        $drivers = array_filter($this->Drivers(), static function ($d) { return !$d['builtin'] || $d['name'] === 'Kalendertage'; });
        foreach ($drivers as $d) {
            $head[] = $d['label'] . ($d['unit'] !== '' ? ' ' . $d['unit'] : '');
        }
        foreach (array_keys($model['enb']) as $t) {
            $head[] = $t . ' erwartet kWh';
            $head[] = $t . ' CUSUM kWh';
        }

        $lines = [implode(';', $head)];

        foreach ($model['months'] as $mk => $r) {
            $row = [$mk, self::Csv($r['tot'])];
            if ($mass) {
                array_push($row, self::Csv($r['raw']), self::Csv($r['prod']));
            }
            foreach ($ents as $e) {
                $row[] = self::Csv($r['e'][$e['name']] ?? null);
                $row[] = self::Csv(self::Share($r, $e['name']), 2);
            }
            foreach ($drivers as $d) {
                $row[] = self::Csv($r['x'][$d['name']] ?? null);
            }
            foreach ($model['enb'] as $b) {
                $row[] = self::Csv($b['m'][$mk]['x'] ?? null);
                $row[] = self::Csv($b['cus'][$mk] ?? null);
            }
            $lines[] = implode(';', $row);
        }

        $dir = IPS_GetKernelDir() . 'enpi' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        $file = $dir . 'SEU_EnPI_' . $this->InstanceID . '_' . date('Ymd_His', $this->Now()) . '.csv';
        file_put_contents($file, "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n");

        return 'Export: ' . $file;
    }


    /** Gesammelte Zählerdaten löschen (Importe und Eingaben bleiben, wenn KeepImports) */
    public function ResetData(bool $KeepImports): void
    {
        $months = $this->Months();

        foreach ($months as $mk => &$r) {
            if ($KeepImports) {
                unset($r['v'], $r['p'], $r['f'], $r['x'], $r['xp'], $r['t']);
            } else {
                $r = [];
            }
        }
        unset($r);

        $months = array_filter($months);
        $this->WriteAttributeString('Months', json_encode($months, JSON_UNESCAPED_UNICODE));
        $this->WriteAttributeString('Last', '{}');
        $this->WriteAttributeString('State', '{}');
        $this->Log('', 'alle', null, null, $KeepImports ? 'Zählerdaten zurückgesetzt' : 'alle Daten gelöscht');
        $this->Render();
    }


    // ============================================
    // 3. ABLAUF
    // ============================================

    private function Run(bool $force): void
    {
        $lock = 'SEU_' . $this->InstanceID;

        if (!IPS_SemaphoreEnter($lock, 5000)) {
            return;
        }

        try {
            $this->DoUpdate($force);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }


    private function DoUpdate(bool $force): void
    {
        $now = $this->Now();
        $state = json_decode($this->ReadAttributeString('State'), true);
        $state = is_array($state) ? $state : [];

        $this->ReadMeters($now);
        $this->ReadDrivers($now);

        // Import-Ordner (Schnittstelle ERP) alle 10 Minuten
        $dir = trim($this->ReadPropertyString('ImportDir'));

        if ($dir !== '' && ($now - (int)($state['lastScan'] ?? 0)) >= 600) {
            $this->ScanImportDir($dir);
            $state['lastScan'] = $now;
        }

        $model = $this->Model();
        $this->WriteVariables($model);

        $refresh = max(60, $this->ReadPropertyInteger('HtmlRefresh'));

        if ($force || ($now - (int)($state['lastHtml'] ?? 0)) >= $refresh
            || ($state['htmlMonth'] ?? '') !== date('Y-m', $now)) {

            $html = $this->RenderPage($model);

            if (GetValue($this->GetIDForIdent('Report')) !== $html) {
                $this->SetValue('Report', $html);
            }

            $state['lastHtml'] = $now;
            $state['htmlMonth'] = date('Y-m', $now);
        }

        $this->WriteAttributeString('State', json_encode($state));
    }


    // ============================================
    // 4. ZÄHLER LESEN
    // ============================================

    private function ReadMeters(int $now): void
    {
        $months = $this->Months();
        $last = $this->LastValues();
        $maxKW = max(1.0, $this->ReadPropertyFloat('MaxPowerKW'));
        $changed = false;

        foreach ($this->Meters() as $mt) {

            $v = $mt['var'];
            $key = (string)$v;

            if (!IPS_VariableExists($v)) {
                $this->issues[] = 'Zähler fehlt: ' . $mt['label'] . ' (' . $v . ')';
                continue;
            }

            $raw = GetValue($v);

            if (!is_numeric($raw)) {
                $this->issues[] = 'Zähler ist keine Zahl: ' . $mt['label'];
                continue;
            }

            $val = (float)$raw;

            if (!isset($last[$key])) {
                // erste Ablesung: Monat ab jetzt, daher unvollständig
                $months[date('Y-m', $now)]['p'][$key] = true;
                $last[$key] = [$val, $now];
                $changed = true;
                continue;
            }

            [$pv, $pt] = $last[$key];
            $dt = $now - (int)$pt;

            if ($dt <= 0) {
                continue;
            }

            $d = $val - (float)$pv;
            $mk = date('Y-m', $now);

            if ($d < 0) {
                // Zählerrücksprung (Tausch, Überlauf) – Intervall verwerfen, neu aufsetzen
                $months[$mk]['f'][$key] = 'Zählerrücksprung ' . date('d.m. H:i', $now);
                $this->warns[] = 'Zählerrücksprung: ' . $mt['label'];
                $d = 0.0;
            } elseif ($mt['kind'] === 0 && abs($d * $mt['factor']) / ($dt / 3600) > $maxKW) {
                $months[$mk]['f'][$key] = 'unplausibler Sprung ' . date('d.m. H:i', $now);
                $this->warns[] = 'Unplausibler Zählersprung verworfen: ' . $mt['label'];
                $d = 0.0;
            }

            if ($d > 0) {
                self::Distribute($months, $key, (int)$pt, $now, $d);
            }

            $last[$key] = [$val, $now];
            $changed = true;
        }

        if ($changed) {
            ksort($months);
            $this->WriteAttributeString('Months', json_encode($months, JSON_UNESCAPED_UNICODE));
            $this->WriteAttributeString('Last', json_encode($last));
        }
    }


    /**
     * Einflussgrößen laufend erfassen:
     *  T (Temperatur/Mittelwert) → zeitgewichtetes Tagesmittel, C (Zähler) → Differenz, S (Status) → Stunden „ein“.
     * Lücken über 6 Stunden werden bei T und S nicht überbrückt (Tag/Monat dann unvollständig).
     */
    private function ReadDrivers(int $now): void
    {
        $drivers = array_filter($this->Drivers(), static function ($d) { return $d['cls'] !== '' && $d['var'] > 0; });

        if (!$drivers) {
            return;
        }

        $months = $this->Months();
        $last = $this->LastValues();

        foreach ($drivers as $d) {

            $v = $d['var'];
            $key = $d['key'];
            $lk = 'x' . $key;

            if (!IPS_VariableExists($v)) {
                $this->issues[] = 'Einflussgröße fehlt: ' . $d['label'] . ' (' . $v . ')';
                continue;
            }

            $raw = GetValue($v);

            if (!is_numeric($raw) && !is_bool($raw)) {
                $this->issues[] = 'Einflussgröße ist keine Zahl: ' . $d['label'];
                continue;
            }

            $val = (float)$raw;

            if (!isset($last[$lk])) {
                if ($d['cls'] !== 'T') {
                    $months[date('Y-m', $now)]['xp'][$key] = true;
                }
                $last[$lk] = [$val, $now];
                continue;
            }

            [$pv, $pt] = $last[$lk];
            $pt = (int)$pt;
            $dt = $now - $pt;

            if ($dt <= 0) {
                continue;
            }

            if ($d['cls'] === 'C') {
                $diff = $val - (float)$pv;
                if ($diff < 0) {
                    $months[date('Y-m', $now)]['xp'][$key] = true;
                    $this->warns[] = 'Zählerrücksprung: ' . $d['label'];
                } elseif ($diff > 0) {
                    self::Distribute($months, $key, $pt, $now, $diff, 'x');
                }
            } elseif ($dt <= 6 * 3600) {
                if ($d['cls'] === 'S') {
                    if ((float)$pv > 0) {
                        self::Distribute($months, $key, $pt, $now, $dt / 3600, 'x');
                    }
                } else {
                    self::IntegrateDays($months, $key, $pt, $now, (float)$pv);
                }
            } elseif ($d['cls'] === 'S') {
                $months[date('Y-m', $now)]['xp'][$key] = true;
            }

            $last[$lk] = [$val, $now];
        }

        ksort($months);
        $this->WriteAttributeString('Months', json_encode($months, JSON_UNESCAPED_UNICODE));
        $this->WriteAttributeString('Last', json_encode($last));
    }


    /** Wert × Dauer auf Kalendertage verteilen (für Tagesmittel) */
    private static function IntegrateDays(array &$months, string $key, int $from, int $to, float $value): void
    {
        $cursor = $from;
        $guard = 0;

        while ($cursor < $to && $guard++ < 400) {
            $mk = date('Y-m', $cursor);
            $day = (string)(int)date('j', $cursor);
            $end = min($to, strtotime(date('Y-m-d', $cursor) . ' +1 day'));
            $cell = $months[$mk]['t'][$key][$day] ?? [0.0, 0];
            $months[$mk]['t'][$key][$day] = [round($cell[0] + $value * ($end - $cursor), 1), (int)$cell[1] + ($end - $cursor)];
            $cursor = $end;
        }
    }


    /** Zählerdifferenz zeitanteilig auf Kalendermonate verteilen */
    private static function Distribute(array &$months, string $key, int $from, int $to, float $d, string $field = 'v'): void
    {
        $span = $to - $from;
        $cursor = $from;
        $guard = 0;

        while ($cursor < $to && $guard++ < 60) {
            $mk = date('Y-m', $cursor);
            $end = min($to, strtotime(date('Y-m-01', $cursor) . ' +1 month'));
            $part = $d * ($end - $cursor) / $span;
            $months[$mk][$field][$key] = round(($months[$mk][$field][$key] ?? 0.0) + $part, 4);
            $cursor = $end;
        }
    }


    /** Aggregierte Archivwerte (Stufe 1 = Tag), aufsteigend sortiert */
    private static function Aggregated(int $ac, int $var, int $level, int $from, int $to): array
    {
        if (!function_exists('AC_GetAggregatedValues')) {
            return [];
        }
        $r = @AC_GetAggregatedValues($ac, $var, $level, $from, $to, 0);
        if (!is_array($r)) {
            return [];
        }
        usort($r, static function ($a, $b) { return (int)$a['TimeStamp'] <=> (int)$b['TimeStamp']; });
        return $r;
    }


    /** Betriebsstunden eines Ein/Aus-Status aus den Archivwerten → [Stunden, unvollständig] */
    private static function StatusHours(int $ac, int $var, int $from, int $to): ?array
    {
        $start = self::ArchiveValueAt($ac, $var, $from);
        $rows = @AC_GetLoggedValues($ac, $var, $from, $to - 1, 0);
        $rows = is_array($rows) ? $rows : [];
        usort($rows, static function ($a, $b) { return (int)$a['TimeStamp'] <=> (int)$b['TimeStamp']; });

        if ($start === null && !$rows) {
            return null;
        }

        $partial = $start === null;
        $t = $from;
        $cur = $start === null ? null : $start[0];
        $sec = 0;

        foreach ($rows as $row) {
            $ts = (int)$row['TimeStamp'];
            if ($cur !== null && $cur > 0) {
                $sec += $ts - $t;
            }
            $cur = (float)$row['Value'];
            $t = $ts;
        }
        if ($cur !== null && $cur > 0) {
            $sec += $to - $t;
        }

        return [$sec / 3600, $partial];
    }


    private static function ArchiveValueAt(int $ac, int $var, int $ts): ?array
    {
        $r = @AC_GetLoggedValues($ac, $var, 0, $ts, 1);

        if (!is_array($r) || !$r) {
            return null;
        }

        return [(float)$r[0]['Value'], (int)$r[0]['TimeStamp']];
    }


    // ============================================
    // 5. IMPORT / EINGABE
    // ============================================

    private function Store(string $month, string $key, float $value, string $src): void
    {
        $months = $this->Months();
        $old = $months[$month]['imp'][$key] ?? null;

        $months[$month]['imp'][$key] = $value;
        $months[$month]['src'][$key] = $src;
        ksort($months);

        $this->WriteAttributeString('Months', json_encode($months, JSON_UNESCAPED_UNICODE));

        if ($old === null || abs((float)$old - $value) > 1e-9) {
            $this->Log($month, $key, $old, $value, $src);
        }
    }


    private function DoImport(string $path, string $src): string
    {
        if ($path === '' || !is_file($path)) {
            return 'Datei nicht gefunden: ' . $path;
        }

        $text = (string)file_get_contents($path);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);

        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        $lines = preg_split('/\r\n|\r|\n/', $text);
        $sep = null;
        $wide = null;
        $ok = 0;
        $bad = [];
        $months = $this->Months();
        $log = [];
        $drivers = $this->Drivers();
        $daily = [];

        foreach ($lines as $no => $line) {

            $line = trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if ($sep === null) {
                $sep = substr_count($line, ';') ? ';' : (substr_count($line, "\t") ? "\t" : ',');
            }

            $cols = array_map('trim', str_getcsv($line, $sep, '"', '\\'));
            $month = self::ParseMonth($cols[0]);
            $day = self::ParseDay($cols[0]);

            if ($month === null && count(array_filter(array_slice($cols, 1), static function ($c) { return self::ParseNumber($c) !== null; }))) {
                $bad[] = 'Zeile ' . ($no + 1) . ': Monat „' . $cols[0] . '“';
                continue;
            }

            if ($month === null) {
                // Kopfzeile: lang (Monat;Schluessel;Wert) oder breit (Monat;Rohstoff;Produktion …)
                $h = array_map(static function ($c) {
                    return mb_strtolower(trim($c, " \t\"'"));
                }, $cols);

                if (isset($h[1]) && in_array($h[1], ['schluessel', 'schlüssel', 'key', 'kennzahl'], true)) {
                    $wide = null;
                } elseif (count($cols) >= 2) {
                    $wide = [];
                    for ($i = 1; $i < count($cols); $i++) {
                        $wide[$i] = $this->ParseKey($cols[$i]);
                    }
                }
                continue;
            }

            $pairs = [];

            if ($wide !== null) {
                foreach ($wide as $i => $k) {
                    if ($k !== null && isset($cols[$i]) && $cols[$i] !== '') {
                        $pairs[] = [$k, $cols[$i]];
                    }
                }
            } elseif (count($cols) >= 3) {
                $k = $this->ParseKey($cols[1]);
                if ($k === null) {
                    $bad[] = 'Zeile ' . ($no + 1) . ': Schlüssel „' . $cols[1] . '“';
                    continue;
                }
                $pairs[] = [$k, $cols[2]];
            }

            foreach ($pairs as [$k, $raw]) {

                $val = self::ParseNumber($raw);

                if ($val === null) {
                    $bad[] = 'Zeile ' . ($no + 1) . ': Wert „' . $raw . '“';
                    continue;
                }

                // Tageswert einer Temperatur-/Mittelwert-Einflussgröße (z. B. DWD-Tagesmittel)
                if ($day !== null && isset($drivers[$k]) && $drivers[$k]['type'] === 'T') {
                    $months[$month]['xd'][$drivers[$k]['dkey']][(string)$day] = $val;
                    $daily[$month][$k] = ($daily[$month][$k] ?? 0) + 1;
                    $ok++;
                    continue;
                }

                $old = $months[$month]['imp'][$k] ?? null;
                $months[$month]['imp'][$k] = $val;
                $months[$month]['src'][$k] = $src;

                if ($old === null || abs((float)$old - $val) > 1e-9) {
                    $log[] = [$month, $k, $old, $val];
                }
                $ok++;
            }
        }

        ksort($months);
        $this->WriteAttributeString('Months', json_encode($months, JSON_UNESCAPED_UNICODE));

        foreach (array_slice($log, -400) as [$m, $k, $o, $n]) {
            $this->Log($m, $k, $o, $n, $src);
        }
        foreach ($daily as $m => $keys) {
            foreach ($keys as $k => $cnt) {
                $this->Log($m, $k . ' (Tageswerte)', null, (float)$cnt, $src);
            }
        }

        $msg = $ok . ' Werte importiert (' . count($log) . ' Monatswerte neu oder geändert'
            . ($daily ? ', Tageswerte für ' . count($daily) . ' Monate' : '') . ')';

        if ($bad) {
            $msg .= ', ' . count($bad) . ' Zeilen übersprungen: ' . implode('; ', array_slice($bad, 0, 5));
        }

        IPS_LogMessage('SEU EnPI', basename($path) . ': ' . $msg);

        return $msg;
    }


    private function ScanImportDir(string $dir): void
    {
        $dir = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR;

        if (!is_dir($dir)) {
            $this->warns[] = 'Import-Ordner fehlt: ' . $dir;
            return;
        }

        foreach (glob($dir . '*.csv') ?: [] as $file) {
            $this->DoImport($file, 'Schnittstelle ' . basename($file));
            $done = $dir . 'erledigt' . DIRECTORY_SEPARATOR;
            if (!is_dir($done)) {
                @mkdir($done, 0777, true);
            }
            @rename($file, $done . date('Ymd_His', $this->Now()) . '_' . basename($file));
        }

        $this->SyncInputs();
    }


    private function Log(string $month, string $key, $old, $new, string $src): void
    {
        $log = json_decode($this->ReadAttributeString('ChangeLog'), true);
        $log = is_array($log) ? $log : [];
        $log[] = ['t' => $this->Now(), 'm' => $month, 'k' => $key, 'o' => $old, 'n' => $new, 's' => $src];
        $this->WriteAttributeString('ChangeLog', json_encode(array_slice($log, -300), JSON_UNESCAPED_UNICODE));
    }


    /** Rohstoffeinsatz/Produktionsvolumen (t) verwenden? Aus = nur Energiewerte */
    private function Mass(): bool
    {
        return $this->ReadPropertyBoolean('UseMass');
    }


    /** Eingabevariablen auf den Vormonat stellen */
    private function SyncInputs(): void
    {
        if (!$this->Mass()) {
            return;
        }
        $prev = date('Y-m', strtotime('first day of last month', $this->Now()));
        $months = $this->Months();
        $unit = $this->ReadPropertyString('MassUnit');

        foreach (['InRaw' => ['Rohstoff', 'RawLabel'], 'InProd' => ['Produktion', 'ProdLabel']] as $ident => [$key, $prop]) {
            $id = $this->GetIDForIdent($ident);
            $name = $this->ReadPropertyString($prop) . ' ' . self::MonthLabel($prev) . ' (' . $unit . ')';
            if (IPS_GetName($id) !== $name) {
                IPS_SetName($id, $name);
            }
            $val = (float)($months[$prev]['imp'][$key] ?? 0.0);
            if (abs((float)GetValue($id) - $val) > 1e-9) {
                $this->SetValue($ident, $val);
            }
        }
    }


    // ============================================
    // 6. DATENMODELL
    // ============================================

    /** Monatswerte aufbereiten: Energie je SEU/Gruppe, Gesamtstrom, Bezugsgrößen, Kennzeichen */
    private function Model(): array
    {
        $months = $this->Months();
        $seus = $this->SEUs();
        $meters = $this->Meters();
        $now = $this->Now();
        $nowKey = date('Y-m', $now);
        $groups = $this->Groups();
        $drivers = $this->Drivers();

        $keys = array_keys($months);
        $keys[] = $nowKey;
        $keys = array_unique($keys);
        sort($keys);

        $out = [];

        foreach ($keys as $mk) {

            if ($mk > $nowKey) {
                continue;
            }

            $rec = $months[$mk] ?? [];
            $imp = $rec['imp'] ?? [];
            $r = ['cur' => $mk === $nowKey, 'tot' => null, 'totP' => false, 'e' => [], 'p' => [], 'm3' => [],
                'est' => [], 'auto' => [], 'raw' => $imp['Rohstoff'] ?? null, 'prod' => $imp['Produktion'] ?? null,
                'src' => $rec['src'] ?? [], 'flags' => $rec['f'] ?? []];

            // Zähler summieren
            $sum = [];
            $part = [];
            $any = [];

            $vol = [];

            foreach ($meters as $mt) {
                $k = (string)$mt['var'];
                $a = $mt['assign'];
                if ($mt['kind'] === 1) {
                    if (isset($rec['v'][$k])) {
                        $vol[$a] = ($vol[$a] ?? 0.0) + $rec['v'][$k] * $mt['factor'];
                    }
                    continue;
                }
                if (isset($rec['v'][$k])) {
                    $sum[$a] = ($sum[$a] ?? 0.0) + $rec['v'][$k] * $mt['factor'];
                    $any[$a] = true;
                    if (!empty($rec['p'][$k]) || isset($rec['f'][$k])) {
                        $part[$a] = true;
                    }
                } else {
                    $part[$a] = true;
                }
            }

            if (isset($imp['Gesamtstrom'])) {
                $r['tot'] = (float)$imp['Gesamtstrom'];
            } elseif (isset($any['Gesamtstrom'])) {
                $r['tot'] = $sum['Gesamtstrom'];
                $r['totP'] = !empty($part['Gesamtstrom']);
                $r['auto']['Gesamtstrom'] = true;
            }

            foreach ($seus as $s) {
                $n = $s['Name'];
                if (isset($imp[$n])) {
                    $r['e'][$n] = (float)$imp[$n];
                    $r['p'][$n] = false;
                } elseif (isset($any[$n])) {
                    $r['e'][$n] = $sum[$n];
                    $r['p'][$n] = !empty($part[$n]);
                    $r['auto'][$n] = true;
                }
                if (isset($imp[$n . ' m³'])) {
                    $r['m3'][$n] = (float)$imp[$n . ' m³'];
                } elseif (isset($vol[$n])) {
                    $r['m3'][$n] = $vol[$n];
                }
            }

            foreach ($groups as $g => $members) {
                if (isset($imp[$g])) {
                    $r['e'][$g] = (float)$imp[$g];
                    $r['p'][$g] = false;
                    continue;
                }
                $e = 0.0;
                $m3 = 0.0;
                $have = 0;
                $p = false;
                foreach ($members as $n) {
                    if (isset($r['e'][$n])) {
                        $e += $r['e'][$n];
                        $m3 += $r['m3'][$n] ?? 0.0;
                        $have++;
                        $p = $p || $r['p'][$n];
                    }
                }
                if ($have > 0) {
                    $r['e'][$g] = $e;
                    $r['p'][$g] = $p || $have < count($members);
                    $r['auto'][$g] = true;
                    if ($m3 > 0) {
                        $r['m3'][$g] = $m3;
                    }
                }
            }

            $r['mk'] = $mk;
            [$r['x'], $r['xp'], $r['xe']] = self::DriverMonth($rec, $mk, $mk === $nowKey, $drivers, $r);

            $out[$mk] = $r;
        }

        // ≈ ergänzt: eingegebene/importierte Werte ab dem Jahr, in dem die automatische Erfassung beginnt
        $autoYear = [];
        foreach ($out as $mk => $r) {
            foreach (array_keys($r['auto']) as $n) {
                $autoYear[$n] = $autoYear[$n] ?? (int)substr($mk, 0, 4);
            }
        }
        foreach ($out as $mk => &$r) {
            $y = (int)substr($mk, 0, 4);
            foreach ($r['e'] + ['Gesamtstrom' => $r['tot']] as $n => $v) {
                if ($v !== null && empty($r['auto'][$n]) && isset($autoYear[$n]) && $y >= $autoYear[$n]) {
                    $r['est'][$n] = true;
                }
            }
        }
        unset($r);

        // Monate ohne jede Angabe am Anfang entfernen
        foreach ($out as $mk => $r) {
            if ($r['tot'] !== null || $r['e'] || $r['raw'] !== null || $r['prod'] !== null || $r['cur']) {
                break;
            }
            unset($out[$mk]);
        }

        return ['months' => $out, 'now' => $now, 'nowKey' => $nowKey, 'enb' => $this->EnB($out)];
    }


    /**
     * Monatswerte der Einflussgrößen → [Werte, unvollständig, ergänzt] je Name.
     * Vorrang: Monatswert aus Eingabe/Import, sonst Messung (Tagesmittel ggf. ergänzt um importierte Tageswerte).
     */
    private static function DriverMonth(array $rec, string $mk, bool $cur, array $drivers, array $r): array
    {
        $x = [];
        $xp = [];
        $xe = [];
        $imp = $rec['imp'] ?? [];
        $days = (int)date('t', strtotime($mk . '-01'));

        foreach ($drivers as $n => $d) {

            if ($d['builtin']) {
                if ($n === 'Kalendertage') {
                    $x[$n] = (float)$days;
                    $xp[$n] = $cur;
                } elseif ($r[$n === 'Rohstoff' ? 'raw' : 'prod'] !== null) {
                    $x[$n] = (float)$r[$n === 'Rohstoff' ? 'raw' : 'prod'];
                    $xp[$n] = false;
                }
                continue;
            }

            if (isset($imp[$n])) {
                $x[$n] = (float)$imp[$n];
                $xp[$n] = false;
                $xe[$n] = true;
                continue;
            }

            $key = $d['key'];

            if ($d['cls'] === 'C' || $d['cls'] === 'S') {
                if (isset($rec['x'][$key])) {
                    $x[$n] = (float)$rec['x'][$key] * ($d['cls'] === 'C' ? $d['factor'] : 1.0);
                    $xp[$n] = $cur || !empty($rec['xp'][$key]);
                }
                continue;
            }

            if ($d['type'] !== 'T') {
                continue;
            }

            $sum = 0.0;
            $cov = 0;
            $usedImp = false;

            for ($day = 1; $day <= $days; $day++) {
                $cell = $d['var'] > 0 ? ($rec['t'][$key][(string)$day] ?? null) : null;
                $mean = null;
                if ($cell !== null && $cell[1] >= 43200) {
                    $mean = $cell[0] / $cell[1];
                } elseif (isset($rec['xd'][$d['dkey']][(string)$day])) {
                    $mean = (float)$rec['xd'][$d['dkey']][(string)$day];
                    $usedImp = true;
                }
                if ($mean === null) {
                    continue;
                }
                $cov++;
                if ($d['kind'] === 0) {
                    $sum += max(0.0, $mean - $d['base']);
                } elseif ($d['kind'] === 1) {
                    $sum += max(0.0, $d['base'] - $mean);
                } else {
                    $sum += $mean * $d['factor'];
                }
            }

            if ($cov === 0) {
                continue;
            }

            $x[$n] = $d['kind'] === 4 ? $sum / $cov : $sum;
            $xp[$n] = $cur || $cov < $days;
            if ($usedImp) {
                $xe[$n] = true;
            }
        }

        return [$x, $xp, $xe];
    }


    // ============================================
    // 6b. ENERGETISCHE AUSGANGSBASIS (ISO 50006)
    // ============================================

    private const STATUS_TEXT = ['ok' => 'Modell gültig', 'warn' => 'eingeschränkt', 'fb' => 'Ersatzmodell', 'err' => 'keine Basis'];

    /**
     * Ausgangsbasis je Ziel: Modell je Revision, Monatswerte Ist/Erwartet und CUSUM.
     * Ziel => [target, revs[] (+fit), m[mk => a, x, p, est, rev, rep, cur], cus[mk => kWh], start]
     */
    private function EnB(array $months): array
    {
        $out = [];
        $drivers = $this->Drivers();

        foreach ($this->BaseRows() as $t => $revs) {

            foreach ($revs as &$rev) {
                $rev['fit'] = $this->FitRev($rev, $months, $drivers);
            }
            unset($rev);

            $m = [];
            $cus = [];
            $sum = 0.0;
            $curRev = -1;
            $start = $revs[0]['from'];

            foreach ($months as $mk => $r) {
                if ($mk < $start) {
                    continue;
                }
                $idx = 0;
                foreach ($revs as $i => $rv) {
                    if ($rv['validFrom'] <= $mk) {
                        $idx = $i;
                    }
                }
                [$a, $ap] = self::Series($r, $t);
                [$x, $xp, $xe] = self::Expected($revs[$idx]['fit'], $r);
                $rep = $mk >= $revs[0]['validFrom'];
                $p = $ap || $xp || $r['cur'];
                $m[$mk] = ['a' => $a, 'x' => $x, 'p' => $p, 'est' => $xe || !empty($r['est'][$t]), 'rev' => $idx, 'rep' => $rep, 'cur' => $r['cur']];

                if ($rep && !$p && $a !== null && $x !== null) {
                    if ($idx !== $curRev) {
                        $sum = 0.0;
                        $curRev = $idx;
                    }
                    $sum += $a - $x;
                    $cus[$mk] = $sum;
                }
            }

            $out[$t] = ['target' => $t, 'revs' => $revs, 'm' => $m, 'cus' => $cus, 'start' => $start];
        }

        return $out;
    }


    /** Energie eines Ziels im Monat → [kWh, unvollständig] */
    private static function Series(array $r, string $t): array
    {
        if ($t === 'Gesamtstrom') {
            return [$r['tot'], $r['totP']];
        }
        return [$r['e'][$t] ?? null, !empty($r['p'][$t])];
    }


    /** Erwartungswert aus dem Modell → [kWh, unvollständig, ergänzt] */
    private static function Expected(array $fit, array $r): array
    {
        switch ($fit['kind']) {
            case 'reg':
                $v = $fit['coef'][0];
                $p = false;
                $e = false;
                foreach ($fit['vars'] as $i => $n) {
                    if (!isset($r['x'][$n])) {
                        return [null, false, false];
                    }
                    $v += $fit['coef'][$i + 1] * $r['x'][$n];
                    $p = $p || !empty($r['xp'][$n]);
                    $e = $e || !empty($r['xe'][$n]);
                }
                return [$v, $p, $e];
            case 'ratio':
                $n = $fit['vars'][0];
                if (!isset($r['x'][$n])) {
                    return [null, false, false];
                }
                return [$fit['ratio'] * $r['x'][$n], !empty($r['xp'][$n]), !empty($r['xe'][$n])];
            case 'mean':
                return [$fit['eday'] * ($r['x']['Kalendertage'] ?? (int)date('t', strtotime($r['mk'] . '-01'))), !empty($r['xp']['Kalendertage']), false];
        }
        return [null, false, false];
    }


    /** Modell einer Revision bestimmen */
    private function FitRev(array $rev, array $months, array $drivers): array
    {
        $r2min = $this->ReadPropertyFloat('R2Min');
        $pmax = $this->ReadPropertyFloat('PMax');
        $minN = max(3, $this->ReadPropertyInteger('MinMonths'));
        $t = $rev['target'];

        $fit = ['kind' => 'none', 'vars' => [], 'coef' => [], 'se' => [], 'tv' => [], 'p' => [], 'r2' => null, 'r2a' => null,
            'cv' => null, 'n' => 0, 'status' => 'err', 'msgs' => [], 'ratio' => null, 'eday' => null];

        foreach ($rev['missing'] ?? [] as $d) {
            $fit['msgs'][] = in_array($d, ['Rohstoff', 'Produktion'], true)
                ? ($d === 'Rohstoff' ? $this->ReadPropertyString('RawLabel') : $this->ReadPropertyString('ProdLabel')) . ' nicht verfügbar (Tonnen ausgeschaltet)'
                : 'Einflussgröße „' . $d . '“ nicht mehr vorhanden';
        }

        // Monate im Basiszeitraum mit vollständiger Energie
        $base = [];
        foreach ($months as $mk => $r) {
            if ($mk < $rev['from'] || $mk > $rev['to'] || $r['cur']) {
                continue;
            }
            [$y, $p] = self::Series($r, $t);
            if ($y !== null && !$p) {
                $base[$mk] = $r + ['_y' => $y];
            }
        }
        $n0 = count($base);

        if ($n0 < 3) {
            $fit['msgs'][] = 'nur ' . $n0 . ' vollständige Monate im Basiszeitraum';
            $fit['n'] = $n0;
            return $fit;
        }

        // Daten für eine Auswahl von Einflussgrößen: nur Monate, in denen alle vollständig vorliegen
        $data = static function (array $vars) use ($base): array {
            $y = [];
            $cols = array_fill_keys($vars, []);
            foreach ($base as $r) {
                foreach ($vars as $v) {
                    if (!isset($r['x'][$v]) || !empty($r['xp'][$v])) {
                        continue 2;
                    }
                }
                $y[] = $r['_y'];
                foreach ($vars as $v) {
                    $cols[$v][] = $r['x'][$v];
                }
            }
            return [$y, $cols];
        };

        $label = static function (string $n) use ($drivers): string {
            return $drivers[$n]['label'] ?? $n;
        };

        $meanFit = function (string $why) use (&$fit, $base, $minN): array {
            $sy = 0.0;
            $sd = 0.0;
            foreach ($base as $r) {
                $sy += $r['_y'];
                $sd += $r['x']['Kalendertage'];
            }
            $fit['kind'] = 'mean';
            $fit['eday'] = $sd > 0 ? $sy / $sd : 0.0;
            $fit['n'] = count($base);
            $res = [];
            foreach ($base as $r) {
                $res[] = $r['_y'] - $fit['eday'] * $r['x']['Kalendertage'];
            }
            $fit['cv'] = self::Cv($res, $sy / max(1, count($base)), 1);
            if ($why !== '') {
                $fit['msgs'][] = $why;
                $fit['status'] = 'fb';
            } else {
                $fit['status'] = count($base) >= $minN ? 'ok' : 'warn';
            }
            if (count($base) < $minN) {
                $fit['msgs'][] = 'nur ' . count($base) . ' Monate (mindestens ' . $minN . ')';
            }
            return $fit;
        };

        // Mittelwert je Tag
        if ($rev['model'] === 2) {
            return $meanFit('');
        }

        // Verhältnis kWh je Einflussgröße
        if ($rev['model'] === 1) {
            $v = $rev['drivers'][0] ?? null;
            if ($v === null) {
                $fit['msgs'][] = 'Verhältnis braucht eine Einflussgröße (Einflussgröße 1)';
                return $fit;
            }
            [$y, $cols] = $data([$v]);
            $sx = array_sum($cols[$v]);
            if (count($y) < 3 || $sx <= 0) {
                $fit['msgs'][] = 'zu wenig gemeinsame Monate mit ' . $label($v);
                return $fit;
            }
            $fit['kind'] = 'ratio';
            $fit['vars'] = [$v];
            $fit['ratio'] = array_sum($y) / $sx;
            $fit['n'] = count($y);
            $res = [];
            foreach ($y as $i => $yy) {
                $res[] = $yy - $fit['ratio'] * $cols[$v][$i];
            }
            $fit['r2'] = self::R2($y, $res);
            $fit['cv'] = self::Cv($res, array_sum($y) / count($y), 1);
            $fit['status'] = $fit['n'] >= $minN ? 'ok' : 'warn';
            if ($fit['n'] < $minN) {
                $fit['msgs'][] = 'nur ' . $fit['n'] . ' Monate (mindestens ' . $minN . ')';
            }
            return $fit;
        }

        // Regression: feste Einflussgrößen + ggf. automatische Auswahl (vorwärts, nach korrigiertem R²)
        $cur = $rev['drivers'];

        if ($rev['auto']) {
            $cands = [];
            foreach (array_keys($drivers) as $n) {
                if (in_array($n, $cur, true)) {
                    continue;
                }
                $have = 0;
                $vals = [];
                foreach ($base as $r) {
                    if (isset($r['x'][$n]) && empty($r['xp'][$n])) {
                        $have++;
                        $vals[] = $r['x'][$n];
                    }
                }
                if ($have >= max(3, (int)ceil(0.8 * $n0)) && max($vals) - min($vals) > 1e-9) {
                    $cands[] = $n;
                }
            }

            $maxK = max(count($cur), min(3, intdiv($n0 - 1, 5)));
            $bestAdj = 0.0;
            if ($cur) {
                [$y, $cols] = $data($cur);
                $f0 = self::Ols($y, $cols);
                $bestAdj = $f0 ? $f0['r2a'] : 0.0;
            }

            while (count($cur) < $maxK) {
                $pick = null;
                $pickAdj = $bestAdj + 0.01;
                foreach ($cands as $c) {
                    if (in_array($c, $cur, true)) {
                        continue;
                    }
                    $vars = array_merge($cur, [$c]);
                    [$y, $cols] = $data($vars);
                    if (count($y) < count($vars) + 3) {
                        continue;
                    }
                    $f = self::Ols($y, $cols);
                    if ($f === null || $f['p'][count($vars)] > $pmax) {
                        continue;
                    }
                    if ($f['r2a'] > $pickAdj) {
                        $pick = $c;
                        $pickAdj = $f['r2a'];
                    }
                }
                if ($pick === null) {
                    break;
                }
                $cur[] = $pick;
                $bestAdj = $pickAdj;
            }
        }

        $f = null;
        if ($cur) {
            [$y, $cols] = $data($cur);
            $f = count($y) >= count($cur) + 3 ? self::Ols($y, $cols) : null;
        }

        // nicht signifikante Einflussgrößen nacheinander entfernen
        while ($cur && $f !== null) {
            $worst = null;
            foreach ($cur as $i => $n) {
                if ($f['p'][$i + 1] > $pmax && ($worst === null || $f['p'][$i + 1] > $f['p'][$worst + 1])) {
                    $worst = $i;
                }
            }
            if ($worst === null) {
                break;
            }
            $fit['msgs'][] = $label($cur[$worst]) . ' nicht signifikant (p = ' . self::N($f['p'][$worst + 1], 2) . ')';
            array_splice($cur, $worst, 1);
            $f = null;
            if ($cur) {
                [$y, $cols] = $data($cur);
                $f = count($y) >= count($cur) + 3 ? self::Ols($y, $cols) : null;
            }
        }

        if ($cur && $f === null) {
            $fit['msgs'][] = 'Regression nicht berechenbar (zu wenig gemeinsame Monate oder Einflussgrößen voneinander abhängig)';
        }

        if (!$cur || $f === null) {
            return $meanFit(($rev['auto'] || $rev['drivers']) ? 'keine signifikante Einflussgröße – Ersatzmodell Mittelwert je Tag'
                : (!empty($rev['missing']) ? 'Ersatzmodell Mittelwert je Tag' : 'keine Einflussgröße gewählt – Mittelwert je Tag'));
        }

        $fit = array_merge($fit, $f, ['kind' => 'reg', 'vars' => $cur]);
        $fit['status'] = 'ok';

        if ($f['r2'] < $r2min) {
            $fit['status'] = 'warn';
            $fit['msgs'][] = 'R² ' . self::N($f['r2'], 2) . ' unter ' . self::N($r2min, 2);
        }
        if ($f['n'] < $minN) {
            $fit['status'] = 'warn';
            $fit['msgs'][] = 'nur ' . $f['n'] . ' Monate (mindestens ' . $minN . ')';
        }
        foreach ($cur as $i => $n) {
            if ($f['coef'][$i + 1] < 0 && ($drivers[$n]['kind'] ?? 5) !== 4) {
                $fit['status'] = 'warn';
                $fit['msgs'][] = 'negativer Koeffizient bei ' . $label($n) . ' – fachlich prüfen (Einflussgrößen voneinander abhängig?)';
            }
        }

        return $fit;
    }


    /**
     * Lineare Regression (kleinste Quadrate) y = b0 + Σ bi·xi.
     * → coef, se, tv, p (zweiseitig, t-Verteilung), r2, r2a, cv (CV(RMSE) in %), n
     */
    private static function Ols(array $y, array $cols): ?array
    {
        $n = count($y);
        $k = count($cols);

        if ($n < $k + 2) {
            return null;
        }

        $X = [];
        for ($i = 0; $i < $n; $i++) {
            $row = [1.0];
            foreach ($cols as $c) {
                $row[] = (float)$c[$i];
            }
            $X[] = $row;
        }

        $m = $k + 1;
        $xtx = array_fill(0, $m, array_fill(0, $m, 0.0));
        $xty = array_fill(0, $m, 0.0);
        for ($i = 0; $i < $n; $i++) {
            for ($a = 0; $a < $m; $a++) {
                $xty[$a] += $X[$i][$a] * $y[$i];
                for ($b = 0; $b < $m; $b++) {
                    $xtx[$a][$b] += $X[$i][$a] * $X[$i][$b];
                }
            }
        }

        $inv = self::Invert($xtx);
        if ($inv === null) {
            return null;
        }

        $beta = [];
        for ($a = 0; $a < $m; $a++) {
            $s = 0.0;
            for ($b = 0; $b < $m; $b++) {
                $s += $inv[$a][$b] * $xty[$b];
            }
            $beta[] = $s;
        }

        $res = [];
        for ($i = 0; $i < $n; $i++) {
            $yh = 0.0;
            for ($a = 0; $a < $m; $a++) {
                $yh += $beta[$a] * $X[$i][$a];
            }
            $res[] = $y[$i] - $yh;
        }

        $df = $n - $m;
        $sse = array_sum(array_map(static function ($e) { return $e * $e; }, $res));
        $r2 = self::R2($y, $res);
        $s2 = $df > 0 ? $sse / $df : 0.0;
        $se = [];
        $tv = [];
        $p = [];
        for ($a = 0; $a < $m; $a++) {
            $se[$a] = sqrt(max(0.0, $s2 * $inv[$a][$a]));
            $tv[$a] = $se[$a] > 0 ? $beta[$a] / $se[$a] : ($beta[$a] == 0.0 ? 0.0 : INF);
            $p[$a] = $df > 0 ? self::PTwo($tv[$a], $df) : 1.0;
        }

        return [
            'coef' => $beta, 'se' => $se, 'tv' => $tv, 'p' => $p, 'r2' => $r2,
            'r2a' => $df > 0 ? 1 - (1 - $r2) * ($n - 1) / $df : $r2,
            'cv' => self::Cv($res, array_sum($y) / $n, $m), 'n' => $n
        ];
    }


    private static function R2(array $y, array $res): float
    {
        $mean = array_sum($y) / count($y);
        $sst = 0.0;
        foreach ($y as $v) {
            $sst += ($v - $mean) ** 2;
        }
        $sse = array_sum(array_map(static function ($e) { return $e * $e; }, $res));
        return $sst > 0 ? 1 - $sse / $sst : 0.0;
    }


    /** CV(RMSE) in % (ASHRAE Guideline 14), p = Anzahl Parameter */
    private static function Cv(array $res, float $mean, int $p): ?float
    {
        $df = count($res) - $p;
        if ($df <= 0 || $mean == 0.0) {
            return null;
        }
        $sse = array_sum(array_map(static function ($e) { return $e * $e; }, $res));
        return 100 * sqrt($sse / $df) / abs($mean);
    }


    /** Matrix invertieren (Gauß-Jordan mit Pivotsuche), null wenn singulär */
    private static function Invert(array $a): ?array
    {
        $n = count($a);
        $inv = [];
        for ($i = 0; $i < $n; $i++) {
            $inv[$i] = array_fill(0, $n, 0.0);
            $inv[$i][$i] = 1.0;
        }
        $scale = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $scale = max($scale, abs($a[$i][$i]));
        }

        for ($c = 0; $c < $n; $c++) {
            $piv = $c;
            for ($r = $c + 1; $r < $n; $r++) {
                if (abs($a[$r][$c]) > abs($a[$piv][$c])) {
                    $piv = $r;
                }
            }
            if (abs($a[$piv][$c]) < 1e-12 * max(1.0, $scale)) {
                return null;
            }
            [$a[$c], $a[$piv]] = [$a[$piv], $a[$c]];
            [$inv[$c], $inv[$piv]] = [$inv[$piv], $inv[$c]];
            $d = $a[$c][$c];
            for ($j = 0; $j < $n; $j++) {
                $a[$c][$j] /= $d;
                $inv[$c][$j] /= $d;
            }
            for ($r = 0; $r < $n; $r++) {
                if ($r === $c || $a[$r][$c] == 0.0) {
                    continue;
                }
                $f = $a[$r][$c];
                for ($j = 0; $j < $n; $j++) {
                    $a[$r][$j] -= $f * $a[$c][$j];
                    $inv[$r][$j] -= $f * $inv[$c][$j];
                }
            }
        }

        return $inv;
    }


    /** zweiseitiger p-Wert der t-Verteilung */
    private static function PTwo(float $t, int $df): float
    {
        if (!is_finite($t)) {
            return 0.0;
        }
        return max(0.0, min(1.0, self::BetaI($df / 2, 0.5, $df / ($df + $t * $t))));
    }


    /** regularisierte unvollständige Betafunktion I_x(a, b) */
    private static function BetaI(float $a, float $b, float $x): float
    {
        if ($x <= 0.0) {
            return 0.0;
        }
        if ($x >= 1.0) {
            return 1.0;
        }
        $bt = exp(self::GammaLn($a + $b) - self::GammaLn($a) - self::GammaLn($b) + $a * log($x) + $b * log(1 - $x));
        if ($x < ($a + 1) / ($a + $b + 2)) {
            return $bt * self::BetaCf($a, $b, $x) / $a;
        }
        return 1 - $bt * self::BetaCf($b, $a, 1 - $x) / $b;
    }


    private static function BetaCf(float $a, float $b, float $x): float
    {
        $tiny = 1e-300;
        $qab = $a + $b;
        $qap = $a + 1;
        $qam = $a - 1;
        $c = 1.0;
        $d = 1 - $qab * $x / $qap;
        $d = abs($d) < $tiny ? $tiny : $d;
        $d = 1 / $d;
        $h = $d;
        for ($m = 1; $m <= 300; $m++) {
            $m2 = 2 * $m;
            $aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
            $d = 1 + $aa * $d;
            $d = abs($d) < $tiny ? $tiny : $d;
            $c = 1 + $aa / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $d = 1 / $d;
            $h *= $d * $c;
            $aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
            $d = 1 + $aa * $d;
            $d = abs($d) < $tiny ? $tiny : $d;
            $c = 1 + $aa / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $d = 1 / $d;
            $del = $d * $c;
            $h *= $del;
            if (abs($del - 1) < 3e-14) {
                break;
            }
        }
        return $h;
    }


    private static function GammaLn(float $x): float
    {
        $cof = [76.18009172947146, -86.50532032941677, 24.01409824083091, -1.231739572450155, 0.1208650973866179e-2, -0.5395239384953e-5];
        $y = $x;
        $tmp = $x + 5.5;
        $tmp -= ($x + 0.5) * log($tmp);
        $ser = 1.000000000190015;
        foreach ($cof as $c) {
            $ser += $c / ++$y;
        }
        return -$tmp + log(2.5066282746310005 * $ser / $x);
    }


    /** Modellgleichung als Text */
    private function Formula(array $f): string
    {
        $drivers = $this->Drivers();
        $lab = static function ($n) use ($drivers) { return $drivers[$n]['label'] ?? $n; };

        switch ($f['kind']) {
            case 'reg':
                $t = 'kWh = ' . ($f['coef'][0] < 0 ? '−' : '') . self::Coef(abs($f['coef'][0]));
                foreach ($f['vars'] as $i => $n) {
                    $c = $f['coef'][$i + 1];
                    $t .= ($c < 0 ? ' − ' : ' + ') . self::Coef(abs($c)) . ' × ' . $lab($n);
                }
                return $t;
            case 'ratio':
                return 'kWh = ' . self::Coef($f['ratio']) . ' kWh/' . ($drivers[$f['vars'][0]]['unit'] ?? '') . ' × ' . $lab($f['vars'][0]);
            case 'mean':
                return 'kWh = ' . self::Coef($f['eday']) . ' kWh/Tag × Kalendertage';
        }
        return '–';
    }


    /** p-Werte als Text */
    private function PList(array $f): string
    {
        if ($f['kind'] !== 'reg') {
            return '–';
        }
        $drivers = $this->Drivers();
        $o = [];
        foreach ($f['vars'] as $i => $n) {
            $o[] = ($drivers[$n]['label'] ?? $n) . ' ' . self::PText($f['p'][$i + 1]);
        }
        return implode(' · ', $o);
    }


    private static function PText(float $p): string
    {
        return $p < 0.001 ? 'p < 0,001' : 'p = ' . self::N($p, 3);
    }


    private static function Coef(float $v): string
    {
        $a = abs($v);
        return self::N($v, $a >= 100 ? 0 : ($a >= 10 ? 1 : ($a >= 1 ? 2 : 3)));
    }


    /** Anzeigeobjekte: Gruppe (z. B. Druckluft) vor ihren Mitgliedern, dann einzelne SEUs */
    private function Entities(): array
    {
        $ents = [];
        $groups = $this->Groups();
        $done = [];
        $top = 0;

        $volAssign = [];
        foreach ($this->Meters() as $mt) {
            if ($mt['kind'] === 1) {
                $volAssign[] = $mt['assign'];
            }
        }

        foreach ($this->SEUs() as $s) {

            $g = $s['Group'];

            if ($g !== '' && !isset($done[$g])) {
                $done[$g] = true;
                $base = self::PALETTE[$top++ % count(self::PALETTE)];
                $ents[$g] = ['name' => $g, 'kind' => 'group', 'members' => $groups[$g], 'parent' => null,
                    'color' => $base, 'ident' => self::Ident($g), 'vol' => false,
                    'text' => self::GROUP_TEXT[$g] ?? ($g . ' wird monatlich erfasst und ins Verhältnis zum Gesamtverbrauch gesetzt.')];
            }

            if ($g !== '') {
                $i = array_search($s['Name'], $groups[$g], true);
                $color = self::Mix($ents[$g]['color'], '#ffffff', [0.0, 0.45, 0.65, 0.25][$i % 4]);
                if ($i === 0) {
                    $color = self::Mix($ents[$g]['color'], '#000000', 0.25);
                }
            } else {
                $color = self::PALETTE[$top++ % count(self::PALETTE)];
            }

            $ents[$s['Name']] = ['name' => $s['Name'], 'kind' => 'seu', 'members' => [], 'parent' => $g !== '' ? $g : null,
                'color' => $color, 'ident' => self::Ident($s['Name']), 'vol' => in_array($s['Name'], $volAssign, true),
                'text' => $s['Text'] !== '' ? $s['Text'] : ($s['Name'] . ' wird über die zugeordneten Energiezähler erfasst und ins Verhältnis zum Gesamtverbrauch gesetzt.')];
        }

        foreach ($ents as $n => &$e) {
            if ($e['kind'] === 'group' && array_filter($e['members'], function ($m) use ($ents) { return $ents[$m]['vol']; })) {
                $e['vol'] = true;
            }
        }
        unset($e);

        return $ents;
    }


    private function Groups(): array
    {
        $g = [];
        foreach ($this->SEUs() as $s) {
            if ($s['Group'] !== '') {
                $g[$s['Group']][] = $s['Name'];
            }
        }
        return $g;
    }


    private function SEUs(): array
    {
        $list = json_decode($this->ReadPropertyString('SEUs'), true);
        $out = [];
        $seen = [];

        foreach (is_array($list) ? $list : [] as $row) {
            $n = trim((string)($row['Name'] ?? ''));
            if ($n === '' || isset($seen[mb_strtolower($n)]) || in_array(mb_strtolower($n), ['gesamtstrom', 'rohstoff', 'produktion'], true)) {
                continue;
            }
            $seen[mb_strtolower($n)] = true;
            $out[] = [
                'Name' => $n,
                'Group' => trim((string)($row['Group'] ?? '')),
                'Text' => trim((string)($row['Text'] ?? ''))
            ];
        }

        // Gruppenname darf nicht zugleich SEU-Name sein
        foreach ($out as &$s) {
            if ($s['Group'] !== '' && isset($seen[mb_strtolower($s['Group'])])) {
                $s['Group'] = '';
            }
        }
        unset($s);

        return $out;
    }


    private function Meters(): array
    {
        $list = json_decode($this->ReadPropertyString('Meters'), true);
        $out = [];

        foreach (is_array($list) ? $list : [] as $row) {
            $v = (int)($row['Variable'] ?? 0);
            $a = trim((string)($row['Assign'] ?? ''));
            if ($v <= 0 || $a === '') {
                continue;
            }
            $f = (float)($row['Factor'] ?? 1);
            $out[] = [
                'var' => $v,
                'kind' => (int)($row['Kind'] ?? 0),
                'assign' => $a,
                'factor' => $f == 0.0 ? 1.0 : $f,
                'label' => trim((string)($row['Label'] ?? '')) ?: ($a . ((int)($row['Kind'] ?? 0) === 1 ? ' m³' : '') . ' #' . $v)
            ];
        }

        return $out;
    }


    /**
     * Einflussgrößen: eingebaute (Rohstoff, Produktion, Kalendertage) und frei konfigurierte.
     * Name => [name, label, kind, cls, var, factor, base, unit, key, builtin]
     */
    private function Drivers(): array
    {
        $mass = $this->ReadPropertyString('MassUnit');
        $out = [
            'Rohstoff' => ['name' => 'Rohstoff', 'label' => $this->ReadPropertyString('RawLabel'), 'kind' => 5, 'type' => '', 'cls' => '',
                'var' => 0, 'factor' => 1.0, 'base' => 0.0, 'unit' => $mass, 'key' => '', 'dkey' => '', 'builtin' => true],
            'Produktion' => ['name' => 'Produktion', 'label' => $this->ReadPropertyString('ProdLabel'), 'kind' => 5, 'type' => '', 'cls' => '',
                'var' => 0, 'factor' => 1.0, 'base' => 0.0, 'unit' => $mass, 'key' => '', 'dkey' => '', 'builtin' => true],
            'Kalendertage' => ['name' => 'Kalendertage', 'label' => 'Kalendertage', 'kind' => 5, 'type' => '', 'cls' => '',
                'var' => 0, 'factor' => 1.0, 'base' => 0.0, 'unit' => 'd', 'key' => '', 'dkey' => '', 'builtin' => true]
        ];

        if (!$this->Mass()) {
            unset($out['Rohstoff'], $out['Produktion']);
        }

        $reserved = ['gesamtstrom', 'auto', 'rohstoff', 'produktion', 'kalendertage',
            mb_strtolower($this->ReadPropertyString('RawLabel')), mb_strtolower($this->ReadPropertyString('ProdLabel'))];
        foreach ($this->SEUs() as $s) {
            $reserved[] = mb_strtolower($s['Name']);
            if ($s['Group'] !== '') {
                $reserved[] = mb_strtolower($s['Group']);
            }
        }

        $list = json_decode($this->ReadPropertyString('Drivers'), true);

        foreach (is_array($list) ? $list : [] as $row) {
            $n = trim((string)($row['Name'] ?? ''));
            $kind = (int)($row['Kind'] ?? 0);
            if ($n === '' || in_array(mb_strtolower($n), $reserved, true) || !isset(self::DRIVER_KINDS[$kind])) {
                continue;
            }
            $reserved[] = mb_strtolower($n);
            $cls = self::DRIVER_KINDS[$kind][1];
            $var = (int)($row['Variable'] ?? 0);
            $f = (float)($row['Factor'] ?? 1);
            $unit = trim((string)($row['Unit'] ?? ''));
            if ($unit === '') {
                $unit = [0 => 'Kd', 1 => 'Kd', 2 => '', 3 => 'h', 4 => '', 5 => ''][$kind];
            }
            $label = $n;
            if ($kind <= 1 && mb_stripos($n, 'gradtag') === false) {
                $label .= $kind === 0 ? ' · Kühlgradtage' : ' · Heizgradtage';
            }
            // type = Rechenart, cls = laufende Erfassung (nur mit Variable), dkey = Schlüssel importierter Tageswerte
            $out[$n] = ['name' => $n, 'label' => $label, 'kind' => $kind, 'type' => $cls, 'cls' => $var > 0 ? $cls : '', 'var' => $var,
                'factor' => $f == 0.0 ? 1.0 : $f, 'base' => (float)($row['Base'] ?? ($kind === 1 ? 15 : 18)),
                'unit' => $unit, 'key' => $cls . $var, 'dkey' => $var > 0 ? $cls . $var : 'N' . $n, 'builtin' => false];
        }

        return $out;
    }


    /**
     * Ausgangsbasis je Ziel (Gesamtstrom, Gruppe oder SEU), Revisionen nach „gültig ab“ sortiert.
     * Ziel => [[target, from, to, drivers[], auto, model, validFrom, note], …]
     */
    private function BaseRows(): array
    {
        $list = json_decode($this->ReadPropertyString('Baselines'), true);
        $valid = array_merge(['Gesamtstrom'], array_keys($this->Entities()));
        $drivers = $this->Drivers();
        $out = [];

        foreach (is_array($list) ? $list : [] as $row) {
            $t = trim((string)($row['Target'] ?? ''));
            $from = self::ParseMonth((string)($row['From'] ?? ''));
            $to = self::ParseMonth((string)($row['To'] ?? ''));
            if (!in_array($t, $valid, true) || $from === null || $to === null || $from > $to) {
                continue;
            }
            $ds = [];
            $miss = [];
            $auto = false;
            foreach (['D1', 'D2', 'D3'] as $c) {
                $d = trim((string)($row[$c] ?? ''));
                if ($d === 'auto') {
                    $auto = true;
                } elseif ($d !== '' && isset($drivers[$d]) && !in_array($d, $ds, true)) {
                    $ds[] = $d;
                } elseif ($d !== '' && !isset($drivers[$d])) {
                    $miss[] = $d;
                }
            }
            $vf = self::ParseMonth((string)($row['ValidFrom'] ?? '')) ?? date('Y-m', strtotime($to . '-01 +1 month'));
            $out[$t][] = ['target' => $t, 'from' => $from, 'to' => $to, 'drivers' => $ds, 'missing' => $miss, 'auto' => $auto,
                'model' => max(0, min(2, (int)($row['Model'] ?? 0))), 'validFrom' => $vf, 'note' => trim((string)($row['Note'] ?? ''))];
        }

        foreach ($out as &$revs) {
            usort($revs, static function ($a, $b) { return strcmp($a['validFrom'], $b['validFrom']); });
        }
        unset($revs);

        return $out;
    }


    private function Months(): array
    {
        $m = json_decode($this->ReadAttributeString('Months'), true);
        return is_array($m) ? $m : [];
    }


    private function LastValues(): array
    {
        $m = json_decode($this->ReadAttributeString('Last'), true);
        return is_array($m) ? $m : [];
    }


    protected function Now(): int
    {
        return time();
    }


    private static function Share(array $r, string $name): ?float
    {
        $e = $r['e'][$name] ?? null;
        return ($e !== null && $r['tot'] !== null && $r['tot'] > 0) ? 100 * $e / $r['tot'] : null;
    }


    private static function PerT(array $r, string $name, string $base): ?float
    {
        $e = $name === '' ? $r['tot'] : ($r['e'][$name] ?? null);
        $t = $r[$base];
        return ($e !== null && $t !== null && $t > 0) ? $e / $t : null;
    }


    // ============================================
    // 7. VARIABLEN
    // ============================================

    private function WriteVariables(array $model): void
    {
        $months = $model['months'];
        $cur = $months[$model['nowKey']] ?? null;
        $prevKey = date('Y-m', strtotime('first day of last month', $model['now']));
        $prev = $months[$prevKey] ?? null;

        $this->SetIf('TotalMonth', (float)($cur['tot'] ?? 0));

        $status = [];

        foreach ($this->Entities() as $e) {
            $n = $e['name'];
            $this->SetIf($e['ident'] . '_Month', (float)($cur['e'][$n] ?? 0));
            $this->SetIf($e['ident'] . '_Share', (float)($cur ? (self::Share($cur, $n) ?? 0) : 0));
            $sp = $prev ? self::Share($prev, $n) : null;
            $this->SetIf($e['ident'] . '_SharePrev', (float)($sp ?? 0));
            if ($sp !== null && $e['parent'] === null) {
                $status[] = $n . ' ' . self::N($sp, 1) . ' %';
            }
        }

        foreach ($model['enb'] as $t => $b) {
            $id = self::Ident($t);
            if (!@IPS_GetObjectIDByIdent($id . '_Exp', $this->InstanceID)) {
                continue;
            }
            $pm = $b['m'][$prevKey] ?? null;
            $this->SetIf($id . '_Exp', (float)($pm['x'] ?? 0));
            $this->SetIf($id . '_EnPI', (float)($pm && $pm['a'] !== null && $pm['x'] > 0 ? 100 * $pm['a'] / $pm['x'] : 0));
            $this->SetIf($id . '_Cusum', (float)($b['cus'] ? end($b['cus']) : 0));
        }

        $this->SyncInputs();

        $text = $status ? 'Anteil ' . self::MonthLabel($prevKey) . ': ' . implode(' · ', $status) : 'noch keine Monatswerte';

        foreach ($this->Flags($model) as [$cls, $t]) {
            if ($cls !== 'good') {
                $text .= ' · ' . $t;
            }
        }

        $this->SetIf('Status', $text);
    }


    private function SetIf(string $ident, $value): void
    {
        $id = $this->GetIDForIdent($ident);
        if (GetValue($id) !== $value) {
            $this->SetValue($ident, $value);
        }
    }


    private function Profiles(): void
    {
        $defs = [
            'SEU.kWh' => [0, ' kWh'],
            'SEU.Pct' => [1, ' %'],
            'SEU.t' => [1, ' ' . $this->ReadPropertyString('MassUnit')],
            'SEU.kWht' => [1, ' kWh/' . $this->ReadPropertyString('MassUnit')]
        ];

        foreach ($defs as $name => [$digits, $suffix]) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, 2);
            }
            IPS_SetVariableProfileDigits($name, $digits);
            IPS_SetVariableProfileText($name, '', $suffix);
        }
    }


    private function SetupArchive(array $idents): void
    {
        if (!$this->ReadPropertyBoolean('Logging') || !function_exists('AC_SetLoggingStatus')) {
            return;
        }

        $list = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);

        if (!$list) {
            return;
        }

        $ac = $list[0];
        $changed = false;

        foreach ($idents as $ident) {
            $vid = $this->GetIDForIdent($ident);
            if (!AC_GetLoggingStatus($ac, $vid)) {
                AC_SetLoggingStatus($ac, $vid, true);
                AC_SetAggregationType($ac, $vid, 0);
                $changed = true;
            }
        }

        if ($changed) {
            IPS_ApplyChanges($ac);
        }
    }


    // ============================================
    // 8. HILFSFUNKTIONEN
    // ============================================

    private static function ParseMonth(string $s): ?string
    {
        $s = trim($s, " \t\"'");

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})(?:[-\/.]\d{1,2})?(?:[ T].*)?$/', $s, $m)) {
            [$y, $mo] = [(int)$m[1], (int)$m[2]];
        } elseif (preg_match('/^(?:\d{1,2}\.)?(\d{1,2})[\/.](\d{4})$/', $s, $m)) {
            [$y, $mo] = [(int)$m[2], (int)$m[1]];
        } elseif (preg_match('/^(\d{4})(\d{2})$/', $s, $m)) {
            [$y, $mo] = [(int)$m[1], (int)$m[2]];
        } else {
            return null;
        }

        if ($y < 1990 || $y > 2100 || $mo < 1 || $mo > 12) {
            return null;
        }

        return sprintf('%04d-%02d', $y, $mo);
    }


    private function ParseKey(string $k): ?string
    {
        $l = mb_strtolower(trim($k, " \t\"'"));
        $l = preg_replace('/\s*\(.*\)$/', '', $l);

        $alias = [
            'rohstoff' => 'Rohstoff', 'rohstoffeinsatz' => 'Rohstoff', 'rohstoffe' => 'Rohstoff',
            mb_strtolower($this->ReadPropertyString('RawLabel')) => 'Rohstoff',
            'produktion' => 'Produktion', 'produktionsvolumen' => 'Produktion', 'produktionsmenge' => 'Produktion',
            mb_strtolower($this->ReadPropertyString('ProdLabel')) => 'Produktion',
            'gesamtstrom' => 'Gesamtstrom', 'gesamt' => 'Gesamtstrom', 'strom gesamt' => 'Gesamtstrom',
            'gesamtverbrauch' => 'Gesamtstrom'
        ];

        if (isset($alias[$l])) {
            return $alias[$l];
        }

        foreach (array_keys($this->Entities()) as $name) {
            if (mb_strtolower($name) === $l) {
                return $name;
            }
            foreach ([' m³', ' m3', ' volumen', ' liefermenge'] as $suf) {
                if (mb_strtolower($name) . $suf === $l) {
                    return $name . ' m³';
                }
            }
        }

        foreach ($this->Drivers() as $d) {
            if (!$d['builtin'] && mb_strtolower($d['name']) === $l) {
                return $d['name'];
            }
        }

        return null;
    }


    /** Tag aus einem vollständigen Datum (2025-03-01, 01.03.2025), sonst null */
    private static function ParseDay(string $s): ?int
    {
        $s = trim($s, " \t\"'");
        if (preg_match('/^\d{4}-\d{1,2}-(\d{1,2})(?:[ T].*)?$/', $s, $m) || preg_match('/^(\d{1,2})\.\d{1,2}\.\d{4}$/', $s, $m)) {
            $d = (int)$m[1];
            return $d >= 1 && $d <= 31 ? $d : null;
        }
        return null;
    }


    private static function ParseNumber(string $s): ?float
    {
        $s = str_replace([' ', "\u{00A0}", "'"], '', trim($s, " \t\"'"));

        if ($s === '' || !preg_match('/^-?[\d.,]+$/', $s)) {
            return null;
        }

        if (strpos($s, ',') !== false) {
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        } elseif (substr_count($s, '.') > 1 || preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s)) {
            $s = str_replace('.', '', $s);
        }

        return is_numeric($s) ? (float)$s : null;
    }


    private static function Ident(string $name): string
    {
        return 'S_' . substr(md5(mb_strtolower($name)), 0, 8);
    }


    private static function MonthLabel(string $mk): string
    {
        return substr($mk, 5, 2) . '/' . substr($mk, 0, 4);
    }


    private static function N($v, int $d = 0): string
    {
        return number_format((float)$v, $d, ',', '.');
    }


    private static function Csv($v, int $d = 3): string
    {
        return $v === null ? '' : number_format((float)$v, $d, ',', '');
    }


    private static function H(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }


    private static function Mix(string $a, string $b, float $t): string
    {
        $pa = sscanf($a, '#%02x%02x%02x');
        $pb = sscanf($b, '#%02x%02x%02x');
        $o = [];
        for ($i = 0; $i < 3; $i++) {
            $o[] = (int)round($pa[$i] + ($pb[$i] - $pa[$i]) * $t);
        }
        return vsprintf('#%02x%02x%02x', $o);
    }

    // ============================================
    // 9. SEITE (Optik wie „EnPI Kühlung“)
    // ============================================

    private const C_UP = '#f97316';
    private const C_DN = '#16a34a';
    private const C_N = '#1f2937';

    private $popCss = '';
    private $flagPills = '';
    private $stand = '';
    /** Ausgangsbasis, Einflussgrößen und Beginn „nicht zugeordnet“ für die aktuelle Seite */
    private $enb = [];
    private $drv = [];
    private $restFrom = null;

    private function Flags(array $model): array
    {
        $f = [];
        $prevKey = date('Y-m', strtotime('first day of last month', $model['now']));
        $prev = $model['months'][$prevKey] ?? null;
        $assigned = array_unique(array_column(array_filter($this->Meters(), static function ($m) {
            return $m['kind'] === 0;
        }), 'assign'));

        if (!in_array('Gesamtstrom', $assigned, true) && ($prev === null || $prev['tot'] === null)) {
            $f[] = ['bad', 'Gesamtstrom: kein Zähler'];
        }

        foreach ($this->SEUs() as $s) {
            if (!in_array($s['Name'], $assigned, true) && ($prev === null || !isset($prev['e'][$s['Name']]))) {
                $f[] = ['warn', $s['Name'] . ': kein Zähler'];
            }
        }

        $miss = [];
        if ($this->Mass() && ($prev === null || $prev['raw'] === null)) {
            $miss[] = $this->ReadPropertyString('RawLabel');
        }
        if ($this->Mass() && ($prev === null || $prev['prod'] === null)) {
            $miss[] = $this->ReadPropertyString('ProdLabel');
        }
        if ($miss) {
            $f[] = ['warn', implode(' + ', $miss) . ' ' . self::MonthLabel($prevKey) . ' fehlt'];
        }

        if ($this->issues) {
            $f[] = ['bad', count(array_unique($this->issues)) . ' Zählerfehler'];
        }

        foreach (array_slice(array_unique($this->warns), 0, 3) as $w) {
            $f[] = ['warn', $w];
        }

        foreach ($model['enb'] as $t => $b) {
            $st = end($b['revs'])['fit']['status'];
            if ($st === 'err') {
                $f[] = ['bad', 'EnB ' . $t . ': keine Basis'];
            } elseif ($st !== 'ok') {
                $f[] = ['warn', 'EnB ' . $t . ': ' . self::STATUS_TEXT[$st]];
            }
        }

        return $f;
    }


    private function RenderPage(array $model): string
    {
        $ents = $this->Entities();
        $months = $model['months'];
        $now = $model['now'];
        $nowKey = $model['nowKey'];
        $prevKey = date('Y-m', strtotime('first day of last month', $now));
        $curYear = (int)date('Y', $now);

        $firstYear = $curYear;
        foreach ($months as $mk => $r) {
            if ($r['tot'] !== null || $r['e'] || $r['raw'] !== null || $r['prod'] !== null) {
                $firstYear = (int)substr($mk, 0, 4);
                break;
            }
        }
        $years = range(max($this->ReadPropertyInteger('StartYear'), min($firstYear, $curYear)), $curYear);

        $this->popCss = '';
        $this->stand = date('d.m.Y H:i', $now);
        $this->flagPills = '';
        $this->enb = $model['enb'];
        $this->drv = $this->Drivers();
        $this->restFrom = $this->RestFrom($ents, $months);
        foreach ($this->Flags($model) as [$cls, $t]) {
            $this->flagPills .= '<span class="pl ' . ($cls === 'bad' ? 'r' : 'y') . '">• ' . self::H($t) . '</span>';
        }

        $tabs = ['ov' => 'Übersicht'];
        foreach ($ents as $e) {
            $tabs[$e['ident']] = $e['name'];
        }
        $tabs['ref'] = 'Bezugsgrößen';

        $h = '<div class="pg">';
        $i = 0;
        foreach ($tabs as $id => $label) {
            $h .= '<input type="radio" name="seutab" class="tabr" id="t-' . $id . '"' . ($i++ === 0 ? ' checked' : '') . '>';
        }

        $h .= '<nav class="tabs">';
        foreach ($tabs as $id => $label) {
            $sub = isset($ents[$label]) && $ents[$label]['parent'] !== null ? ' sub' : '';
            $h .= '<label for="t-' . $id . '" class="tab' . $sub . '">' . self::H($label) . '</label>';
        }
        $h .= '</nav><div class="panes">';

        $h .= '<section class="pane" id="p-ov">' . $this->PaneOverview($ents, $months, $years, $nowKey, $prevKey) . '</section>';

        foreach ($ents as $e) {
            $h .= '<section class="pane" id="p-' . $e['ident'] . '">' . $this->PaneEntity($e, $months, $years, $nowKey, $prevKey) . '</section>';
        }

        $h .= '<section class="pane" id="p-ref">' . $this->PaneRef($months, $years, $nowKey, $prevKey) . '</section>';
        $h .= '</div></div>';

        $tcss = '';
        foreach (array_keys($tabs) as $id) {
            $tcss .= '#t-' . $id . ':checked~.tabs label[for="t-' . $id . '"]{background:#e8f0fb;color:#1d4ed8;border-color:#bcd0ee}'
                . '#t-' . $id . ':checked~.panes #p-' . $id . '{display:block}';
        }

        $font = $this->ReadPropertyString('Font');
        $fontDir = IPS_GetKernelDir() . 'webfront' . DIRECTORY_SEPARATOR . 'user' . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR;
        $fontCss = self::FontCss($font, '/user/fonts/', $font === 'lokal' ? self::FontFiles($fontDir) : []);

        $js = '<script>try{var k="seu-tab-' . $this->InstanceID . '",s=sessionStorage.getItem(k),e=s&&document.getElementById(s);'
            . 'if(e)e.checked=true;document.querySelectorAll("input.tabr").forEach(function(i){i.addEventListener("change",function(){'
            . 'sessionStorage.setItem(k,i.id)})})}catch(x){}</script>';

        return self::VIEWPORT . $fontCss . self::Css() . '<style>' . $tcss . $this->popCss . '</style>' . $h . $js;
    }


    /**
     * Ab wann „nicht zugeordnet“ (Gesamtstrom − SEU) aussagekräftig ist: Einstellung oder erster Monat,
     * in dem Gesamtstrom und alle SEU vorliegen. Davor fehlen SEU (z. B. Altdaten nur Druckluft).
     */
    private function RestFrom(array $ents, array $months): ?string
    {
        $set = self::ParseMonth($this->ReadPropertyString('RestFrom'));
        if ($set !== null) {
            return $set;
        }
        $top = array_filter($ents, static function ($e) { return $e['parent'] === null; });
        foreach ($months as $mk => $r) {
            if ($r['tot'] === null) {
                continue;
            }
            foreach ($top as $e) {
                if (!isset($r['e'][$e['name']])) {
                    continue 2;
                }
            }
            return $mk;
        }
        return null;
    }


    private function RestOk(array $r): bool
    {
        return $this->restFrom !== null && $r['mk'] >= $this->restFrom;
    }


    // ---------- Bausteine ----------

    private function PaneHead(string $title, string $info, string $pills): string
    {
        return '<div class="ph"><h1>' . self::H($title) . self::Inf($info) . '</h1>'
            . '<div class="pr">' . $pills . $this->flagPills . '<span class="st">Stand ' . $this->stand . '</span></div></div>';
    }


    private static function Inf(string $text): string
    {
        return $text === '' ? '' : '<span class="inf" title="' . self::H($text) . '">i</span>';
    }


    private static function Tile(string $label, string $info, ?string $trend, string $value, string $unit, string $color,
                                 string $sub, ?string $link = null): string
    {
        $icons = self::Inf($info);
        if ($trend !== null) {
            $icons .= '<label class="trd" for="' . $trend . '" title="Monatsverlauf"><svg viewBox="0 0 16 16"><path d="M2 12 L6 7.5 L9 10 L14 4" '
                . 'fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></label>';
        }
        $tag = $link !== null ? 'label for="' . $link . '"' : 'div';
        $end = $link !== null ? 'label' : 'div';

        return '<' . $tag . ' class="tile' . ($link !== null ? ' lnk' : '') . '"><div class="tl"><span>' . self::H($label) . '</span><span class="tic">' . $icons . '</span></div>'
            . '<div class="tv" style="color:' . $color . '">' . $value . ($unit !== '' ? '<small>' . $unit . '</small>' : '') . '</div>'
            . '<div class="ts">' . $sub . '</div></' . $end . '>';
    }


    /** „Vorjahr 11,9 % · +0,1 Pp.“ */
    private static function Cmp(string $label, ?float $a, ?float $b, int $dec, string $unit, string $mode): string
    {
        if ($b === null) {
            return '';
        }
        $t = $label . ' <b>' . self::N($b, $dec) . $unit . '</b>';
        if ($a !== null && !($mode === 'pct' && $b == 0)) {
            $d = $mode === 'pp' ? $a - $b : 100 * ($a / $b - 1);
            $cls = abs($d) < ($mode === 'pp' ? 0.05 : 0.05) ? 'eq' : ($d > 0 ? 'up' : 'dn');
            $t .= ' · <b class="' . $cls . '">' . self::Sign($d) . self::N(abs($d), 1) . ($mode === 'pp' ? ' Pp.' : ' %') . '</b>';
        }
        return $t;
    }


    private static function Sign(float $d): string
    {
        return $d > 0.0499 ? '+' : ($d < -0.0499 ? '−' : '±');
    }


    private static function Better(?float $a, ?float $b): string
    {
        if ($a === null || $b === null || abs($a - $b) < 0.05) {
            return self::C_N;
        }
        return $a < $b ? self::C_DN : self::C_UP;
    }


    private static function Legend(string $mode = 'rel'): string
    {
        if ($mode === 'div') {
            return '<span class="lg"><i style="background:#ddf3e3"></i>unter Erwartung<i style="background:#fdf3c8"></i>wie erwartet<i style="background:#fcdede"></i>über Erwartung</span>';
        }
        return '<span class="lg"><i style="background:#ddf3e3"></i>niedrig<i style="background:#fdf3c8"></i>Median<i style="background:#fcdede"></i>hoch</span>';
    }


    /** Farbskala um 100 % (Ist ÷ Erwartet), symmetrisch, mindestens ± 5 % */
    private static function DivScale(array $vals): array
    {
        $m = 5.0;
        foreach ($vals as $v) {
            if ($v !== null && is_finite($v)) {
                $m = max($m, abs($v - 100));
            }
        }
        return [100 - $m, 100.0, 100 + $m];
    }


    private static function StatusPill(string $st): string
    {
        return '<span class="pl ' . ['ok' => 'g', 'warn' => 'y', 'fb' => 'n', 'err' => 'r'][$st] . '">• ' . self::STATUS_TEXT[$st] . '</span>';
    }


    /** Kurzbeschreibung des Modells, z. B. „Regression: Kühlgradtage, Produktion“ */
    private function ModelShort(array $f): string
    {
        $lab = function ($n) { return $this->drv[$n]['label'] ?? $n; };
        switch ($f['kind']) {
            case 'reg':
                return 'Regression: ' . implode(', ', array_map($lab, $f['vars']));
            case 'ratio':
                return 'Verhältnis je ' . $lab($f['vars'][0]);
            case 'mean':
                return 'Mittelwert je Tag';
        }
        return '–';
    }


    /** Ist und Erwartet im laufenden Jahr bis $toKey (abgeschlossene Monate im Berichtszeitraum) → [ΣIst, ΣErwartet, Monate] */
    private static function EnbYtd(array $b, string $toKey): array
    {
        $y = substr($toKey, 0, 4);
        $sa = 0.0;
        $sx = 0.0;
        $c = 0;
        foreach ($b['m'] as $mk => $v) {
            if (substr($mk, 0, 4) !== $y || $mk > $toKey || !$v['rep'] || $v['p'] || $v['a'] === null || $v['x'] === null) {
                continue;
            }
            $sa += $v['a'];
            $sx += $v['x'];
            $c++;
        }
        return [$sa, $sx, $c];
    }


    /** Karte „Energetische Ausgangsbasis und normalisierte EnPI“ mit Kacheln, Diagrammen und Tabelle Ist ÷ Erwartet */
    private function EnBCard(string $t, string $color, array $months, array $years, string $nowKey, string $prevKey): string
    {
        $info = 'ISO 50006: Der Erwartungswert ist der Verbrauch, der unter den Bedingungen des Monats (Einflussgrößen) mit dem Verhalten aus dem Basiszeitraum zu erwarten wäre. '
            . 'Ist ÷ Erwartet unter 100 % = Verbesserung. CUSUM = Summe der Monatsabweichungen seit „gültig ab“.';
        $head = '<div class="card"><div class="chd"><span class="ct">Energetische Ausgangsbasis und normalisierte EnPI</span>' . self::Inf($info);

        $b = $this->enb[$t] ?? null;

        if ($b === null) {
            return $head . '</div><div class="empty">Für ' . self::H($t) . ' ist noch keine Ausgangsbasis festgelegt. Im Instanzformular unter „Ausgangsbasis (EnB)“ '
                . 'Basiszeitraum und Einflussgrößen wählen (oder „automatisch“).</div></div>';
        }

        $revs = $b['revs'];
        $rev = end($revs);
        $f = $rev['fit'];
        $py = (int)substr($prevKey, 0, 4);
        $range = self::MonRange($prevKey);

        $h = $head . '<span class="sp"></span>' . self::StatusPill($f['status']) . '</div>';

        // Modell
        $stats = [];
        if ($f['r2'] !== null) {
            $stats[] = 'R² <b>' . self::N($f['r2'], 2) . '</b>';
        }
        if ($f['r2a'] !== null) {
            $stats[] = 'korr. R² ' . self::N($f['r2a'], 2);
        }
        if ($f['cv'] !== null) {
            $stats[] = 'CV(RMSE) ' . self::N($f['cv'], 1) . ' %';
        }
        $stats[] = 'n = ' . $f['n'] . ' Monate';
        if ($f['kind'] === 'reg') {
            $stats[] = self::H($this->PList($f));
        }

        $h .= '<div class="mdl"><div>Basis <b>' . self::MonthLabel($rev['from']) . '–' . self::MonthLabel($rev['to']) . '</b> · gültig ab <b>'
            . self::MonthLabel($rev['validFrom']) . '</b> · ' . self::H(self::MODEL_NAMES[$rev['model']]) . ($rev['auto'] ? ' (Einflussgrößen automatisch geprüft)' : '') . '</div>'
            . '<div class="frm">' . self::H($this->Formula($f)) . '</div>'
            . '<div class="sts">' . implode(' · ', $stats) . '</div>';
        foreach ($f['msgs'] as $msg) {
            $h .= '<div class="msg">• ' . self::H($msg) . '</div>';
        }
        if ($rev['note'] !== '') {
            $h .= '<div class="sts">Begründung: ' . self::H($rev['note']) . '</div>';
        }
        if (count($revs) > 1) {
            $old = [];
            foreach (array_slice($revs, 0, -1) as $o) {
                $old[] = 'ab ' . self::MonthLabel($o['validFrom']) . ': Basis ' . self::MonthLabel($o['from']) . '–' . self::MonthLabel($o['to']) . ', ' . $this->ModelShort($o['fit']);
            }
            $h .= '<div class="sts">Frühere Ausgangsbasis: ' . self::H(implode(' · ', $old)) . '</div>';
        }
        $h .= '</div>';

        // Kacheln
        [$sa, $sx, $c] = self::EnbYtd($b, $prevKey);
        $q = $sx > 0 ? 100 * $sa / $sx : null;
        $pm = $b['m'][$prevKey] ?? null;
        $dm = ($pm && $pm['a'] !== null && $pm['x'] !== null && $pm['x'] > 0 && !$pm['p']) ? 100 * ($pm['a'] / $pm['x'] - 1) : null;
        $cus = $b['cus'] ? end($b['cus']) : null;
        $cusFrom = $b['cus'] ? $revs[$b['m'][array_key_last($b['cus'])]['rev']]['validFrom'] : $rev['validFrom'];
        $col = static function (?float $d) { return $d === null || abs($d) < 0.05 ? self::C_N : ($d < 0 ? self::C_DN : self::C_UP); };

        $h .= '<div class="tiles in">';
        $h .= self::Tile('Ist ÷ Erwartet ' . $py . ' (' . $range . ')', 'Summe Ist ÷ Summe Erwartungswert der abgeschlossenen Monate im Berichtszeitraum', null,
            self::Opt($q, 1), ' %', $col($q === null ? null : $q - 100),
            $q !== null ? 'Ist <b>' . self::N($sa / 1000, 1) . ' MWh</b> · erwartet <b>' . self::N($sx / 1000, 1) . ' MWh</b> · ' . $c . ' Mon.'
                : 'Berichtszeitraum ab ' . self::MonthLabel($rev['validFrom']));
        $h .= self::Tile('Abweichung ' . self::MonthName($prevKey), 'Ist − Erwartungswert im Vormonat', null,
            $dm === null ? '–' : self::Sign($dm) . self::N(abs($dm), 1), ' %', $col($dm),
            $dm !== null ? 'Ist <b>' . self::N($pm['a']) . ' kWh</b> · erwartet <b>' . self::N($pm['x']) . ' kWh</b>'
                : ($pm && $pm['x'] === null ? 'Einflussgrößen fehlen' : 'noch kein vollständiger Wert'));
        $h .= self::Tile('CUSUM seit ' . self::MonthLabel($cusFrom), 'Kumulierte Abweichung Ist − Erwartet; negativ = Einsparung gegenüber der Ausgangsbasis', null,
            $cus === null ? '–' : self::Sign($cus / 1000) . self::N(abs($cus) / 1000, 1), ' MWh', $col($cus === null ? null : $cus / 1000),
            $cus === null ? 'ab dem ersten abgeschlossenen Monat' : ($cus < 0 ? 'Minderverbrauch gegenüber der Ausgangsbasis' : 'Mehrverbrauch gegenüber der Ausgangsbasis'));
        $h .= '</div>';

        // Diagramme
        $h .= '<div class="g2c"><div><div class="pch">Ist und Erwartungswert je Monat</div>' . $this->ActExpChart($b, $color, $nowKey) . '</div>'
            . '<div><div class="pch">Monatsabweichung und CUSUM</div>' . $this->CusumChart($b) . '</div></div>';

        // Modelldetails
        if ($f['kind'] === 'reg') {
            $rows = '<tr><td class="yl">Konstante</td><td>' . self::Coef($f['coef'][0]) . '</td><td>' . self::Coef($f['se'][0]) . '</td><td>'
                . self::N($f['tv'][0], 2) . '</td><td>' . self::PText($f['p'][0]) . '</td></tr>';
            foreach ($f['vars'] as $i => $n) {
                $rows .= '<tr><td class="yl">' . self::H(($this->drv[$n]['label'] ?? $n) . ($this->drv[$n]['unit'] !== '' ? ' (' . $this->drv[$n]['unit'] . ')' : '')) . '</td><td>'
                    . self::Coef($f['coef'][$i + 1]) . '</td><td>' . self::Coef($f['se'][$i + 1]) . '</td><td>' . self::N($f['tv'][$i + 1], 2) . '</td><td>'
                    . self::PText($f['p'][$i + 1]) . '</td></tr>';
            }
            $h .= '<details class="dt"><summary>Modelldetails (Koeffizienten, Standardfehler, t, p)</summary><div class="tw"><table class="tb lg3">'
                . '<thead><tr><th class="yl">Größe</th><th>Koeffizient</th><th>Std.-Fehler</th><th>t</th><th>p</th></tr></thead><tbody>' . $rows
                . '</tbody></table></div><div class="fn">Signifikant, wenn p ≤ ' . self::N($this->ReadPropertyFloat('PMax'), 2)
                . '. Modell gültig ab R² ≥ ' . self::N($this->ReadPropertyFloat('R2Min'), 2) . ' und mindestens ' . $this->ReadPropertyInteger('MinMonths') . ' Monaten.</div></details>';
        }
        $h .= '</div>';

        // Tabelle Ist ÷ Erwartet
        $h .= $this->Matrix('Ist ÷ Erwartungswert ' . $t . ' (%)',
            'Monat = Ist ÷ Erwartungswert (abgeschlossene Monate), Gesamt = Σ Ist ÷ Σ Erwartet. Im Basiszeitraum zeigt die Tabelle die Modellgüte (um 100 %). Grün = weniger als erwartet, rot = mehr.',
            $months, $years,
            static function ($r) use ($b) {
                $v = $b['m'][$r['mk']] ?? null;
                return $v && !$v['cur'] && $v['a'] !== null && $v['x'] !== null && $v['x'] > 0 ? [100 * $v['a'], $v['x'], $v['p'], $v['est']] : null;
            }, 1, true, 'ratio', ' %', null, 'Noch kein Monat mit Ist- und Erwartungswert.', false, 'div');

        return $h;
    }


    /** Balken Ist, Linie Erwartungswert (letzte 24 Monate ab Beginn der Basis) */
    private function ActExpChart(array $b, string $color, string $nowKey): string
    {
        $keys = [];
        $t = strtotime($nowKey . '-01');
        for ($i = 23; $i >= 0; $i--) {
            $mk = date('Y-m', strtotime('-' . $i . ' months', $t));
            if ($mk >= $b['start']) {
                $keys[] = $mk;
            }
        }
        $max = 0.0;
        foreach ($keys as $mk) {
            $v = $b['m'][$mk] ?? null;
            $max = max($max, (float)($v['a'] ?? 0), (float)($v['x'] ?? 0));
        }
        if (!$keys || $max <= 0) {
            return '<div class="empty">Noch keine Werte.</div>';
        }

        [$ticks, $top] = self::NiceTicks($max);
        $W = 700;
        $H = 260;
        $x0 = 96;
        $y0 = 10;
        $pw = $W - $x0 - 8;
        $ph = $H - $y0 - 42;
        $bw = $pw / max(12, count($keys));

        $s = '<svg class="svg" viewBox="0 0 ' . $W . ' ' . $H . '">';
        foreach ($ticks as $tv) {
            $yy = $y0 + $ph - $ph * $tv / $top;
            $s .= '<line x1="' . $x0 . '" x2="' . ($W - 8) . '" y1="' . round($yy, 1) . '" y2="' . round($yy, 1) . '" class="grid"/>'
                . '<text x="' . ($x0 - 6) . '" y="' . round($yy + 4, 1) . '" class="ax" text-anchor="end">' . self::Kilo($tv) . '</text>';
        }

        $line = '';
        $pen = 'M';
        $dots = '';
        foreach ($keys as $i => $mk) {
            $v = $b['m'][$mk] ?? ['a' => null, 'x' => null, 'p' => false, 'cur' => false, 'rep' => false];
            $cx = $x0 + ($i + 0.5) * $bw;
            $tip = self::MonthName($mk) . ($v['cur'] ? ' (laufend)' : '') . "\nIst: " . ($v['a'] === null ? '–' : self::N($v['a']) . ' kWh')
                . "\nErwartet: " . ($v['x'] === null ? '–' : self::N($v['x']) . ' kWh');
            if ($v['a'] !== null) {
                $hh = $ph * $v['a'] / $top;
                $s .= '<rect x="' . round($cx - $bw * 0.32, 1) . '" y="' . round($y0 + $ph - $hh, 1) . '" width="' . round($bw * 0.64, 1) . '" height="' . round($hh, 1)
                    . '" rx="2" fill="' . $color . '"' . ($v['cur'] || $v['p'] ? ' fill-opacity=".45"' : (!$v['rep'] ? ' fill-opacity=".7"' : '')) . '><title>' . self::H($tip) . '</title></rect>';
            }
            if ($v['x'] !== null && !$v['cur']) {
                $yy = $y0 + $ph - $ph * $v['x'] / $top;
                $line .= $pen . round($cx, 1) . ' ' . round($yy, 1) . ' ';
                $pen = 'L';
                $dots .= '<circle cx="' . round($cx, 1) . '" cy="' . round($yy, 1) . '" r="3.5" fill="#1f2937"><title>' . self::H($tip) . '</title></circle>';
            } else {
                $pen = 'M';
            }
            $m = (int)substr($mk, 5, 2);
            $s .= '<text x="' . round($cx, 1) . '" y="' . ($y0 + $ph + 17) . '" class="ax" text-anchor="middle">' . self::MON[$m - 1] . '</text>';
            if ($m === 1 || $i === 0) {
                $s .= '<text x="' . round($cx, 1) . '" y="' . ($y0 + $ph + 35) . '" class="ax b" text-anchor="middle">' . substr($mk, 0, 4) . '</text>';
            }
        }
        if ($line !== '') {
            $s .= '<path d="' . $line . '" fill="none" stroke="#1f2937" stroke-width="2" stroke-dasharray="5 4"/>' . $dots;
        }
        $s .= '</svg>';

        return '<div class="sx s2">' . $s . '</div><div class="leg"><span><i style="background:' . $color . '"></i>Ist</span>'
            . '<span><i style="background:' . $color . ';opacity:.7"></i>Basiszeitraum</span><span><i class="ln"></i>Erwartungswert</span></div>';
    }


    /** Balken Monatsabweichung (Ist − Erwartet), Linie CUSUM */
    private function CusumChart(array $b): string
    {
        $cus = $b['cus'];
        if (!$cus) {
            return '<div class="empty">Die CUSUM-Kurve beginnt mit dem ersten abgeschlossenen Monat ab „gültig ab“ (' . self::MonthLabel(end($b['revs'])['validFrom']) . ').</div>';
        }
        $keys = array_keys($cus);
        if (count($keys) > 36) {
            $keys = array_slice($keys, -36);
        }

        $vals = [0.0];
        foreach ($keys as $mk) {
            $vals[] = $cus[$mk];
            $vals[] = $b['m'][$mk]['a'] - $b['m'][$mk]['x'];
        }
        $lo = min($vals);
        $hi = max($vals);
        [$tk] = self::NiceTicks(max(1.0, $hi - $lo));
        $step = count($tk) > 1 ? $tk[1] - $tk[0] : 1;
        $lo = floor($lo / $step) * $step;
        $hi = ceil($hi / $step) * $step;
        if ($hi - $lo < $step) {
            $hi = $lo + $step;
        }

        $W = 700;
        $H = 260;
        $x0 = 96;
        $y0 = 10;
        $pw = $W - $x0 - 8;
        $ph = $H - $y0 - 42;
        $bw = $pw / max(12, count($keys));
        $Y = static function ($v) use ($y0, $ph, $lo, $hi) { return $y0 + $ph - $ph * ($v - $lo) / ($hi - $lo); };

        $s = '<svg class="svg" viewBox="0 0 ' . $W . ' ' . $H . '">';
        for ($v = $lo; $v <= $hi + 1e-6; $v += $step) {
            $yy = $Y($v);
            $s .= '<line x1="' . $x0 . '" x2="' . ($W - 8) . '" y1="' . round($yy, 1) . '" y2="' . round($yy, 1) . '" class="grid' . (abs($v) < 1e-6 ? ' zero' : '') . '"/>'
                . '<text x="' . ($x0 - 6) . '" y="' . round($yy + 4, 1) . '" class="ax" text-anchor="end">' . self::KiloS($v) . '</text>';
        }

        $line = '';
        $dots = '';
        foreach ($keys as $i => $mk) {
            $cx = $x0 + ($i + 0.5) * $bw;
            $d = $b['m'][$mk]['a'] - $b['m'][$mk]['x'];
            $ya = $Y(max(0, $d));
            $yb = $Y(min(0, $d));
            $tip = self::MonthName($mk) . "\nAbweichung: " . self::Sign($d) . self::N(abs($d)) . ' kWh' . "\nCUSUM: " . self::Sign($cus[$mk]) . self::N(abs($cus[$mk])) . ' kWh';
            $s .= '<rect x="' . round($cx - $bw * 0.3, 1) . '" y="' . round($ya, 1) . '" width="' . round($bw * 0.6, 1) . '" height="' . round(max(0.5, $yb - $ya), 1)
                . '" rx="2" fill="' . ($d < 0 ? '#86d6a0' : '#f9b98a') . '"><title>' . self::H($tip) . '</title></rect>';
            $line .= ($i === 0 ? 'M' : 'L') . round($cx, 1) . ' ' . round($Y($cus[$mk]), 1) . ' ';
            $dots .= '<circle cx="' . round($cx, 1) . '" cy="' . round($Y($cus[$mk]), 1) . '" r="3.5" fill="#1d4ed8"><title>' . self::H($tip) . '</title></circle>';
            $m = (int)substr($mk, 5, 2);
            $s .= '<text x="' . round($cx, 1) . '" y="' . ($y0 + $ph + 17) . '" class="ax" text-anchor="middle">' . self::MON[$m - 1] . '</text>';
            if ($m === 1 || $i === 0) {
                $s .= '<text x="' . round($cx, 1) . '" y="' . ($y0 + $ph + 35) . '" class="ax b" text-anchor="middle">' . substr($mk, 0, 4) . '</text>';
            }
        }
        $s .= '<path d="' . $line . '" fill="none" stroke="#1d4ed8" stroke-width="2.5" stroke-linejoin="round"/>' . $dots . '</svg>';

        return '<div class="sx s2">' . $s . '</div><div class="leg"><span><i style="background:#86d6a0"></i>unter Erwartung</span>'
            . '<span><i style="background:#f9b98a"></i>über Erwartung</span><span><i style="background:#1d4ed8"></i>CUSUM</span></div>';
    }


    private static function KiloS(float $v): string
    {
        if (abs($v) < 1e-6) {
            return '0';
        }
        return ($v < 0 ? '−' : '') . self::Kilo(abs($v));
    }


    private static function MonRange(string $prevKey): string
    {
        $m = (int)substr($prevKey, 5, 2);
        return $m === 1 ? 'Jan' : 'Jan–' . self::MON_SHORT[$m - 1];
    }


    /** Erster Monat mit automatisch erfassten Werten (Zähler) */
    private function AutoSince(array $months, string $n): ?string
    {
        foreach ($months as $mk => $r) {
            if (!empty($r['auto'][$n])) {
                return $mk;
            }
        }
        return null;
    }


    // ---------- Übersicht ----------

    private function PaneOverview(array $ents, array $months, array $years, string $nowKey, string $prevKey): string
    {
        $curYear = (int)substr($nowKey, 0, 4);
        $py = (int)substr($prevKey, 0, 4);
        $range = self::MonRange($prevKey);
        $top = array_filter($ents, static function ($e) { return $e['parent'] === null; });

        $h = $this->PaneHead('EnPI Übersicht wesentliche Energieeinsätze (SEU)',
            'Anteil = Strom der SEU ÷ Gesamtstrom (Summe der Hauptzähler), Kalendermonate. Vergleiche mit dem Vorjahr nur über abgeschlossene Monate, die in beiden Jahren vorliegen.', '');

        $h .= '<div class="tiles">';

        [$t0, $t1] = $this->Ytd($months, $prevKey, static function ($r) { return [$r['tot'], 1.0]; });
        $h .= self::Tile('Gesamtstrom ' . $py . ' (' . $range . ')', 'Summe der Hauptzähler bzw. importierte Monatswerte', null,
            self::Opt($t0 !== null ? $t0 / 1000 : null, 1), ' MWh', self::C_N,
            self::Cmp('Vorjahr', $t0 !== null ? $t0 / 1000 : null, $t1 !== null ? $t1 / 1000 : null, 1, ' MWh', 'pct'), 't-ref');

        [$s0, $s1] = $this->Ytd($months, $prevKey, function ($r) use ($top) {
            if ($r['tot'] === null || !$this->RestOk($r)) {
                return null;
            }
            $s = null;
            foreach ($top as $e) {
                if (isset($r['e'][$e['name']])) {
                    $s = ($s ?? 0) + 100 * $r['e'][$e['name']];
                }
            }
            return $s === null ? null : [$s, $r['tot']];
        });
        $h .= self::Tile('Anteil aller SEU ' . $py . ' (' . $range . ')', 'Summe der SEU (Gruppen einmal gezählt) ÷ Gesamtstrom', null,
            self::Opt($s0, 1), ' %', self::C_N, $s0 !== null ? 'nicht zugeordnet <b>' . self::N(100 - $s0, 1) . ' %</b>' : '');

        foreach ($ents as $e) {
            $n = $e['name'];
            [$a, $b] = $this->Ytd($months, $prevKey, static function ($r) use ($n) {
                return isset($r['e'][$n]) && $r['tot'] !== null ? [100 * $r['e'][$n], $r['tot']] : null;
            });
            if ($a !== null) {
                $h .= self::Tile('Anteil ' . $n . ' ' . $py . ' (' . $range . ')', '', null, self::N($a, 1), ' %', self::Better($a, $b),
                    self::Cmp('Vorjahr', $a, $b, 1, ' %', 'pp'), 't-' . $e['ident']);
            } elseif (isset($months[$nowKey]) && self::Share($months[$nowKey], $n) !== null) {
                $since = $this->AutoSince($months, $n);
                $h .= self::Tile('Anteil ' . $n . ' ' . self::MonthName($nowKey), '', null, self::N(self::Share($months[$nowKey], $n), 1), ' %',
                    self::C_N, 'laufender Monat' . ($since ? ' · Erfassung seit ' . self::MonthLabel($since) : ''), 't-' . $e['ident']);
            }
        }
        $h .= '</div>';

        $h .= '<div class="card"><div class="chd"><span class="ct">Strom je SEU pro Monat</span>'
            . self::Inf('Letzte 24 Monate. Grau = nicht zugeordnet (Gesamtstrom − SEU). Blasser Balken = laufender Monat. Balken überfahren = Werte.')
            . '</div>' . $this->StackChart($ents, $months, $nowKey) . '</div>';

        $h .= '<div class="g2b">' . $this->EnBOverview($ents, $prevKey) . $this->SeuCheck($ents, $months, $nowKey) . '</div>';

        foreach ([$curYear, $curYear - 1] as $y) {
            $h .= $this->ShareTable($ents, $months, $y);
        }

        return $h;
    }


    /** Stand der Ausgangsbasis aller Bereiche */
    private function EnBOverview(array $ents, string $prevKey): string
    {
        $py = (int)substr($prevKey, 0, 4);
        $h = '<div class="card"><div class="chd"><span class="ct">Energetische Ausgangsbasis (EnB) – Stand</span>'
            . self::Inf('Normalisierte EnPI nach ISO 50006: Ist ÷ Erwartungswert aus der Ausgangsbasis. Unter 100 % = weniger Energie als unter gleichen Bedingungen (Einflussgrößen) im Basiszeitraum. CUSUM = kumulierte Abweichung seit „gültig ab“.')
            . '</div>';

        if (!$this->enb) {
            return $h . '<div class="empty">Noch keine Ausgangsbasis festgelegt – im Instanzformular unter „Ausgangsbasis (EnB)“ je SEU eintragen.</div></div>';
        }

        $order = array_merge(['Gesamtstrom'], array_keys($ents));
        $rows = '';

        foreach ($order as $t) {
            if (!isset($this->enb[$t])) {
                continue;
            }
            $b = $this->enb[$t];
            $rev = end($b['revs']);
            $f = $rev['fit'];
            [$sa, $sx] = self::EnbYtd($b, $prevKey);
            $q = $sx > 0 ? 100 * $sa / $sx : null;
            $cus = $b['cus'] ? end($b['cus']) : null;
            $link = $t === 'Gesamtstrom' ? 't-ref' : 't-' . $ents[$t]['ident'];
            $rows .= '<tr><td class="yl' . ($t !== 'Gesamtstrom' && $ents[$t]['parent'] !== null ? ' ind' : '') . '"><label for="' . $link . '">' . self::H($t) . '</label></td>'
                . '<td>' . self::MonthLabel($rev['from']) . '–' . self::MonthLabel($rev['to']) . '</td>'
                . '<td class="lft">' . self::H($this->ModelShort($f)) . '</td>'
                . '<td>' . ($f['r2'] !== null ? self::N($f['r2'], 2) : '–') . '</td>'
                . '<td>' . ($q === null ? '–' : '<span class="bd" style="' . self::Badge(self::DivScale([$q]), $q, false) . '">' . self::N($q, 1) . ' %</span>') . '</td>'
                . '<td>' . ($cus === null ? '–' : '<b class="' . ($cus < 0 ? 'dn' : 'up') . '">' . self::Sign($cus / 1000) . self::N(abs($cus) / 1000, 1) . ' MWh</b>') . '</td>'
                . '<td>' . self::StatusPill($f['status']) . '</td></tr>';
        }

        return $h . '<div class="tw"><table class="tb lg3"><thead><tr><th class="yl">Bereich</th><th>Basis</th><th class="lft">Modell</th><th>R²</th>'
            . '<th>Ist ÷ Erw. ' . $py . '</th><th>CUSUM</th><th>Status</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . '<div class="fn">Ist ÷ Erw. = abgeschlossene Monate ' . $py . ' im Berichtszeitraum · CUSUM negativ = Einsparung gegenüber der Ausgangsbasis</div></div>';
    }


    /** SEU-Prüfung: Anteil je SEU und Abdeckung über die letzten 12 abgeschlossenen Monate (ISO 50001, 6.3) */
    private function SeuCheck(array $ents, array $months, string $nowKey): string
    {
        $min = $this->ReadPropertyFloat('SeuShareMin');
        $cover = $this->ReadPropertyFloat('CoverMin');
        $top = array_filter($ents, static function ($e) { return $e['parent'] === null; });

        $keys = [];
        for ($i = 12; $i >= 1; $i--) {
            $keys[] = date('Y-m', strtotime('-' . $i . ' months', strtotime($nowKey . '-01')));
        }

        $tot = 0.0;
        $totN = 0;
        $sum = [];
        $cnt = [];
        $allTot = 0.0;
        $allSeu = 0.0;
        $allN = 0;

        foreach ($keys as $mk) {
            $r = $months[$mk] ?? null;
            if (!$r || $r['tot'] === null || !($r['tot'] > 0)) {
                continue;
            }
            $tot += $r['tot'];
            $totN++;
            $full = true;
            $s = 0.0;
            foreach ($top as $e) {
                $n = $e['name'];
                if (isset($r['e'][$n])) {
                    $sum[$n] = ($sum[$n] ?? 0.0) + $r['e'][$n];
                    $cnt[$n] = ($cnt[$n] ?? 0) + 1;
                    $s += $r['e'][$n];
                } else {
                    $full = false;
                }
            }
            if ($full && $this->RestOk($r)) {
                $allTot += $r['tot'];
                $allSeu += $s;
                $allN++;
            }
        }

        $h = '<div class="card"><div class="chd"><span class="ct">SEU-Prüfung · ' . self::MonthLabel($keys[0]) . '–' . self::MonthLabel($keys[11]) . '</span>'
            . self::Inf('Letzte 12 abgeschlossene Monate. Prüft, ob jede SEU das Kriterium der energetischen Bewertung noch erfüllt und welchen Anteil alle SEU zusammen abdecken. Schwellwerte im Instanzformular unter „Einstellungen“.')
            . '</div>';

        if ($totN === 0) {
            return $h . '<div class="empty">Noch kein Gesamtstrom in den letzten 12 Monaten.</div></div>';
        }

        $rows = '';
        foreach ($top as $e) {
            $n = $e['name'];
            // Monate, in denen die SEU vorliegt, bezogen auf den Gesamtstrom derselben Monate
            $den = 0.0;
            foreach ($keys as $mk) {
                $r = $months[$mk] ?? null;
                if ($r && isset($r['e'][$n]) && $r['tot'] > 0) {
                    $den += $r['tot'];
                }
            }
            $sh = $den > 0 ? 100 * ($sum[$n] ?? 0) / $den : null;
            $ok = $sh !== null && $sh >= $min;
            $rows .= '<tr><td class="yl"><label for="t-' . $e['ident'] . '">' . self::H($n) . '</label></td>'
                . '<td>' . ($sh === null ? '–' : self::N($sh, 1) . ' %') . '</td><td>' . ($cnt[$n] ?? 0) . '</td>'
                . '<td>≥ ' . self::N($min, 1) . ' %</td>'
                . '<td>' . ($sh === null ? '<span class="pl n">keine Werte</span>' : ($ok ? '<span class="pl g">✓ erfüllt</span>' : '<span class="pl r">✗ unter Schwelle</span>')) . '</td></tr>';
        }

        if ($allN > 0) {
            $cov = 100 * $allSeu / $allTot;
            $rows .= '<tr class="sum"><td class="yl">Σ alle SEU</td><td>' . self::N($cov, 1) . ' %</td><td>' . $allN . '</td><td>≥ ' . self::N($cover, 0) . ' %</td>'
                . '<td>' . ($cov >= $cover ? '<span class="pl g">✓ erfüllt</span>' : '<span class="pl y">Abdeckung zu gering</span>') . '</td></tr>'
                . '<tr><td class="yl">nicht zugeordnet (Rest)</td><td>' . self::N(100 - $cov, 1) . ' %</td><td>' . $allN . '</td><td></td>'
                . '<td>' . self::N(($allTot - $allSeu) / 1000, 1) . ' MWh</td></tr>';
        }

        $note = $allN < $totN
            ? 'Abdeckung und Rest nur aus ' . $allN . ' Monaten, in denen alle SEU erfasst sind' . ($this->restFrom ? ' (ab ' . self::MonthLabel($this->restFrom) . ')' : '') . '.'
            : 'Grundlage für die energetische Bewertung (ISO 50001, 6.3).';

        return $h . '<div class="tw"><table class="tb lg3"><thead><tr><th class="yl">SEU</th><th>Anteil</th><th>Monate</th><th>Kriterium</th><th>Ergebnis</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div><div class="fn">' . self::H($note) . '</div></div>';
    }


    private function ShareTable(array $ents, array $months, int $y): string
    {
        $top = array_filter($ents, static function ($e) { return $e['parent'] === null; });

        $rows = [];
        foreach ($ents as $e) {
            $rows[] = [$e['name'], $e['parent'] !== null, static function ($r) use ($e) {
                return isset($r['e'][$e['name']]) ? $r['e'][$e['name']] : null;
            }];
        }
        $rows[] = ['Σ SEU', false, function ($r) use ($top) {
            if (!$this->RestOk($r)) {
                return null;
            }
            $s = null;
            foreach ($top as $e) {
                if (isset($r['e'][$e['name']])) {
                    $s = ($s ?? 0) + $r['e'][$e['name']];
                }
            }
            return $s;
        }];
        $rows[] = ['nicht zugeordnet', false, function ($r) use ($top) {
            if (!$this->RestOk($r)) {
                return null;
            }
            $s = 0.0;
            foreach ($top as $e) {
                $s += $r['e'][$e['name']] ?? 0.0;
            }
            return max(0.0, $r['tot'] - $s);
        }];

        $body = '';
        $any = false;

        foreach ($rows as [$label, $member, $num]) {
            $tr = '<tr' . ($label === 'Σ SEU' ? ' class="sum"' : '') . '><td class="yl' . ($member ? ' ind' : '') . '">' . self::H($label) . '</td>';
            $sn = 0.0;
            $sd = 0.0;
            for ($m = 1; $m <= 12; $m++) {
                $r = $months[sprintf('%04d-%02d', $y, $m)] ?? null;
                $v = ($r && $r['tot'] > 0) ? $num($r) : null;
                if ($v !== null) {
                    $tr .= '<td' . ($r['cur'] ? ' class="cur"' : '') . '>' . self::N(100 * $v / $r['tot'], 1) . ' %' . ($r['totP'] && !$r['cur'] ? '<sup>*</sup>' : '') . '</td>';
                    if (!$r['cur']) {
                        $sn += $v;
                        $sd += $r['tot'];
                    }
                    $any = true;
                } else {
                    $tr .= '<td class="na">–</td>';
                }
            }
            $body .= $tr . '<td class="tot">' . ($sd > 0 ? self::N(100 * $sn / $sd, 1) . ' %' : '–') . '</td></tr>';
        }

        if (!$any) {
            return '';
        }

        return '<div class="card"><div class="chd"><span class="ct">Anteil am Gesamtstrom ' . $y . '</span>'
            . self::Inf('Gesamt = abgeschlossene Monate des Jahres') . '</div><div class="tw"><table class="tb">'
            . self::THead('') . '<tbody>' . $body . '</tbody></table></div></div>';
    }


    private static function THead(string $first): string
    {
        $h = '<thead><tr><th class="yl">' . ($first === '' ? 'Jahr' : $first) . '</th>';
        foreach (self::MON_SHORT as $m) {
            $h .= '<th>' . $m . '</th>';
        }
        return $h . '<th class="tot">Gesamt</th></tr></thead>';
    }


    // ---------- SEU-Seite ----------

    private function PaneEntity(array $e, array $months, array $years, string $nowKey, string $prevKey): string
    {
        $n = $e['name'];
        $id = $e['ident'];
        $unit = $this->ReadPropertyString('MassUnit');
        $py = (int)substr($prevKey, 0, 4);
        $range = self::MonRange($prevKey);

        // Monatsverlauf-Popup (Jahr antippen)
        [$popHtml, $popYears] = $this->MonthPopup($e, $months, $years, $nowKey);
        $trendYear = $popYears ? (in_array($py, $popYears, true) ? $py : end($popYears)) : null;
        $trend = $trendYear !== null ? 'yr-' . $id . '-' . $trendYear : null;

        // Kennzahlen
        [$ys, $ys1] = $this->Ytd($months, $prevKey, static function ($r) use ($n) {
            return isset($r['e'][$n]) && $r['tot'] !== null ? [100 * $r['e'][$n], $r['tot']] : null;
        });
        [$ye, $ye1] = $this->Ytd($months, $prevKey, static function ($r) use ($n) {
            return isset($r['e'][$n]) ? [$r['e'][$n], 1.0] : null;
        });
        $pr = $months[$prevKey] ?? null;
        $vj = $months[sprintf('%04d-%s', $py - 1, substr($prevKey, 5, 2))] ?? null;
        $ms = $pr ? self::Share($pr, $n) : null;
        $ms1 = $vj ? self::Share($vj, $n) : null;
        $msLabel = 'Anteil ' . self::MonthName($prevKey);
        if ($ms === null && isset($months[$nowKey]) && self::Share($months[$nowKey], $n) !== null) {
            $ms = self::Share($months[$nowKey], $n);
            $msLabel = 'Anteil ' . self::MonthName($nowKey) . ' (laufend)';
            $ms1 = null;
        }

        $full = $this->FullYears($months, $n);
        $since = $this->AutoSince($months, $n);

        // Kopf
        $pills = '';
        if ($ys !== null && $ys1 !== null) {
            $pills .= $ys > $ys1 + 0.049 ? '<span class="pl y">• über Vorjahr</span>' : '<span class="pl g">• unter Vorjahr</span>';
        }
        if ($since !== null) {
            $pills .= '<span class="pl n">• ab ' . self::MonthLabel($since) . ': '
                . ($e['kind'] === 'group' ? 'Summe ' . self::H(implode(' + ', array_map([self::class, 'Short'], $e['members']))) : 'Zählerauswertung') . '</span>';
        }

        $info = $e['kind'] === 'group'
            ? 'Gruppe = Summe aus ' . implode(' und ', $e['members']) . '. Monate vor der Aufteilung aus der Gesamterfassung (Import).'
            : 'Anteil = Strom ' . $n . ' ÷ Gesamtstrom. Kalendermonate, Zählerwerte bzw. Eingaben/Importe.';

        $h = $popHtml . $this->PaneHead('EnPI ' . $n . ' (SEU)', $info, $pills);

        // Kacheln
        $h .= '<div class="tiles">';
        $h .= self::Tile('Anteil ' . $n . ' ' . $py . ' (' . $range . ')', 'Strom ' . $n . ' ÷ Gesamtstrom, abgeschlossene Monate', $trend,
            self::Opt($ys, 1), ' %', $ys === null ? self::C_N : ($ys1 === null ? self::C_N : ($ys > $ys1 + 0.049 ? self::C_UP : self::C_DN)),
            self::Cmp('Vorjahr', $ys, $ys1, 1, ' %', 'pp') ?: ($since ? 'Erfassung seit ' . self::MonthLabel($since) : ''));
        $h .= self::Tile('Strom ' . $n . ' ' . $py . ' (' . $range . ')', '', $trend,
            self::Opt($ye !== null ? $ye / 1000 : null, 1), ' MWh', self::C_N,
            self::Cmp('Vorjahr', $ye !== null ? $ye / 1000 : null, $ye1 !== null ? $ye1 / 1000 : null, 1, ' MWh', 'pct'));
        $h .= self::Tile($msLabel, '', $trend, self::Opt($ms, 1), ' %', self::Better($ms, $ms1),
            self::Cmp('Vorjahresmonat', $ms, $ms1, 1, ' %', 'pp'));

        if (count($full) >= 2) {
            $fy = array_key_first($full);
            $ly = array_key_last($full);
            $d = $full[$ly] - $full[$fy];
            $h .= self::Tile('Entwicklung seit ' . $fy, 'Anteil im letzten vollständigen Jahr minus Anteil im ersten Jahr', $trend,
                self::Sign($d) . self::N(abs($d), 1), ' Pp.', $d < -0.049 ? self::C_DN : ($d > 0.049 ? self::C_UP : self::C_N),
                $fy . ' <b>' . self::N($full[$fy], 1) . ' %</b> → ' . $ly . ' <b>' . self::N($full[$ly], 1) . ' %</b>');
        } else {
            $h .= self::Tile('Entwicklung', '', null, '–', '', self::C_N, 'ab zwei vollständigen Jahren');
        }
        $h .= '</div>';

        // Tabellen
        $h .= $this->Matrix('Stromverbrauch ' . $n . ' (kWh)', 'Monatswerte in kWh. Gesamt = Summe der vorhandenen Monate.',
            $months, $years,
            static function ($r) use ($n) {
                return isset($r['e'][$n]) ? [$r['e'][$n], 1.0, !empty($r['p'][$n]), !empty($r['est'][$n])] : null;
            }, 0, false, 'sum', '', $id);

        $h .= $this->Matrix('Anteil ' . $n . ' am Gesamtstrom', 'Strom ' . $n . ' ÷ Gesamtstrom. Farben relativ: grün = niedrig, gelb = Median, rot = hoch (abgeschlossene Monate).',
            $months, $years,
            static function ($r) use ($n) {
                return isset($r['e'][$n]) && $r['tot'] !== null && $r['tot'] > 0
                    ? [100 * $r['e'][$n], $r['tot'], !empty($r['p'][$n]) || $r['totP'], !empty($r['est'][$n])] : null;
            }, 1, true, 'ratio', ' %', $id, '', true);

        $h .= $this->EnBCard($n, $e['color'], $months, $years, $nowKey, $prevKey);

        $sub = '';
        foreach ($this->Mass() ? ['raw' => 'RawLabel', 'prod' => 'ProdLabel'] : [] as $base => $prop) {
            $sub .= $this->Matrix('Strom ' . $n . ' je ' . $unit . ' ' . $this->ReadPropertyString($prop) . ' (kWh/' . $unit . ')',
                'Strom ' . $n . ' ÷ ' . $this->ReadPropertyString($prop) . ' des Monats',
                $months, $years,
                static function ($r) use ($n, $base) {
                    return isset($r['e'][$n]) && $r[$base] !== null && $r[$base] > 0
                        ? [$r['e'][$n], $r[$base], !empty($r['p'][$n]), !empty($r['est'][$n])] : null;
                }, 1, true, 'ratio', '', $id,
                'Noch kein Monat, in dem Strom ' . $n . ' und ' . $this->ReadPropertyString($prop) . ' gemeinsam vorliegen.');
        }
        if ($sub !== '') {
            $h .= '<div class="g2">' . $sub . '</div>';
        }

        if ($e['vol']) {
            $h .= $this->Matrix('Spezifische Energie ' . $n . ' (kWh/m³)', 'Strom ÷ Liefermenge (Volumenzähler)', $months, $years,
                static function ($r) use ($n) {
                    return isset($r['e'][$n], $r['m3'][$n]) && $r['m3'][$n] > 0
                        ? [$r['e'][$n], $r['m3'][$n], !empty($r['p'][$n]), !empty($r['est'][$n])] : null;
                }, 3, true, 'ratio', '', $id, 'Liefermenge liegt noch nicht vor.');
        }

        if ($e['kind'] === 'group') {
            $h .= $this->SplitTable($e, $months, $years);
        }

        $h .= '<div class="g2b"><div class="card"><div class="chd"><span class="ct">Jahresentwicklung Anteil</span>'
            . self::Inf('Anteil am Gesamtstrom je Jahr, laufendes Jahr bis zum letzten abgeschlossenen Monat') . '</div>'
            . $this->YearBars($n, $months, $years, $nowKey) . '</div>'
            . '<div class="card"><div class="chd"><span class="ct">Bewertung</span></div>'
            . $this->Assessment($e, $months, $nowKey, $prevKey) . '</div></div>';

        return $h;
    }


    /** Anteil je vollständigem Jahr [Jahr => %] */
    private function FullYears(array $months, string $n): array
    {
        $out = [];
        $years = array_unique(array_map(static function ($k) { return (int)substr($k, 0, 4); }, array_keys($months)));
        sort($years);
        foreach ($years as $y) {
            $sn = 0.0;
            $sd = 0.0;
            $c = 0;
            for ($m = 1; $m <= 12; $m++) {
                $r = $months[sprintf('%04d-%02d', $y, $m)] ?? null;
                if ($r && !$r['cur'] && isset($r['e'][$n]) && $r['tot'] > 0) {
                    $sn += $r['e'][$n];
                    $sd += $r['tot'];
                    $c++;
                }
            }
            if ($c === 12) {
                $out[$y] = 100 * $sn / $sd;
            }
        }
        return $out;
    }


    /**
     * Tabelle Jahre × Monate. $cell(r) → [Zähler, Nenner, unvollständig, ergänzt] oder null.
     * Monat = Zähler/Nenner · Gesamt = ΣZähler/ΣNenner (laufender Monat nur bei 'sum')
     */
    private function Matrix(string $title, string $info, array $months, array $years, callable $cell, int $dec, bool $badge,
                            string $yearMode, string $unit, ?string $popId, string $empty = '', bool $foot = false,
                            string $scaleMode = 'rel'): string
    {
        $data = [];
        $vals = [];

        foreach ($years as $y) {
            $row = [];
            $sn = 0.0;
            $sd = 0.0;
            $cnt = 0;
            $cur = false;
            $part = false;
            $last = 0;

            for ($m = 1; $m <= 12; $m++) {
                $mk = sprintf('%04d-%02d', $y, $m);
                $r = $months[$mk] ?? null;
                $c = $r ? $cell($r) : null;
                if ($c === null || $c[1] == 0) {
                    $row[$m] = null;
                    continue;
                }
                $v = $c[0] / $c[1];
                $row[$m] = [$v, $c[2] && !$r['cur'], $c[3], $r['cur']];
                $cnt++;
                $cur = $cur || $r['cur'];
                if (!$r['cur'] || $yearMode === 'sum') {
                    $sn += $c[0];
                    $sd += $c[1];
                    $last = $r['cur'] ? $last : $m;
                }
                $part = $part || $c[2];
                if (!$r['cur'] && !$c[2]) {
                    $vals[] = $v;
                }
            }

            if ($cnt === 0) {
                continue;
            }

            $yv = $yearMode === 'sum' ? $sn : ($sd > 0 ? $sn / $sd : null);
            $data[$y] = ['m' => $row, 'y' => $yv, 'open' => $cnt < 12 || $cur || $part, 'last' => $last, 'cur' => $cur];
        }

        $h = '<div class="card"><div class="chd"><span class="ct">' . self::H($title) . '</span>' . self::Inf($info)
            . ($badge && $data ? '<span class="sp"></span>' . self::Legend($scaleMode) : '') . '</div>';

        if (!$data) {
            return $h . '<div class="empty">' . self::H($empty !== '' ? $empty : 'Noch keine Werte.') . '</div></div>';
        }

        $scale = $badge ? ($scaleMode === 'div' ? self::DivScale($vals) : self::HeatScale($vals)) : null;
        $h .= '<div class="tw"><table class="tb">' . self::THead('') . '<tbody>';

        foreach ($data as $y => $d) {
            $lab = $popId !== null ? '<label for="yr-' . $popId . '-' . $y . '">' . $y . '</label>' : (string)$y;
            $h .= '<tr' . ($d['cur'] ? ' class="cy"' : '') . '><td class="yl">' . $lab . '</td>';

            for ($m = 1; $m <= 12; $m++) {
                $c = $d['m'][$m];
                if ($c === null) {
                    $h .= '<td class="na">–</td>';
                    continue;
                }
                [$v, $partial, $est, $isCur] = $c;
                $txt = self::N($v, $dec) . $unit;
                $inner = $badge ? '<span class="bd" style="' . self::Badge($scale, $v, false) . '">' . $txt . '</span>' : $txt;
                $cls = trim(($isCur ? 'cur ' : '') . ($est ? 'est' : ''));
                $h .= '<td' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '>' . ($est ? '<span class="ap">≈</span><span class="ev">' . $inner . '</span>' : $inner)
                    . ($partial ? '<sup>*</sup>' : '') . '</td>';
            }

            if ($d['y'] === null) {
                $h .= '<td class="tot na">–</td>';
            } else {
                $txt = self::N($d['y'], $dec) . $unit;
                $h .= '<td class="tot">' . ($badge ? '<span class="bd s" style="' . self::Badge($scale, $d['y'], true) . '">' . $txt . '</span>' : $txt) . '</td>';
            }
            $h .= '</tr>';
        }

        $h .= '</tbody></table></div>';

        if ($foot) {
            $h .= '<div class="fn"><i class="cur">kursiv</i> = laufender Monat · * = unvollständiger Monat (Zählerwerte fehlen) · '
                . '≈ bzw. gepunktet unterstrichen = ergänzt (Eingabe/Import) · Vergleiche mit dem Vorjahr nur über abgeschlossene Monate · Jahr antippen für Monatsverlauf</div>';
        }

        return $h . '</div>';
    }


    private function SplitTable(array $g, array $months, array $years): string
    {
        $rows = '';

        foreach ($years as $y) {
            foreach ($g['members'] as $mem) {
                $cells = '';
                $sum = 0.0;
                $any = false;
                $cur = false;
                for ($m = 1; $m <= 12; $m++) {
                    $r = $months[sprintf('%04d-%02d', $y, $m)] ?? null;
                    if ($r && isset($r['e'][$mem]) && !empty($r['auto'][$g['name']])) {
                        $pct = isset($r['e'][$g['name']]) && $r['e'][$g['name']] > 0 ? 100 * $r['e'][$mem] / $r['e'][$g['name']] : null;
                        $cells .= '<td' . ($r['cur'] ? ' class="cur"' : '') . ' title="' . ($pct !== null ? self::N($pct, 1) . ' % von ' . self::H($g['name']) : '') . '">'
                            . self::N($r['e'][$mem]) . '</td>';
                        $sum += $r['e'][$mem];
                        $any = true;
                        $cur = $cur || $r['cur'];
                    } else {
                        $cells .= '<td class="na">–</td>';
                    }
                }
                if ($any) {
                    $rows .= '<tr' . ($cur ? ' class="cy"' : '') . '><td class="yl">' . self::H(self::Short($mem)) . ' ' . $y . '</td>' . $cells
                        . '<td class="tot">' . self::N($sum) . '</td></tr>';
                }
            }
        }

        $h = '<div class="card"><div class="chd"><span class="ct">Aufteilung ' . self::H($g['name']) . ' (kWh)</span>'
            . self::Inf('Strom je Teil-SEU seit Beginn der getrennten Erfassung; Zelle überfahren = Anteil an ' . $g['name']) . '</div>';

        if ($rows === '') {
            return $h . '<div class="empty">Die getrennte Erfassung beginnt mit den ersten Zählerwerten von '
                . self::H(implode(' und ', $g['members'])) . '.</div></div>';
        }

        return $h . '<div class="tw"><table class="tb">' . self::THead('Teil') . '<tbody>' . $rows . '</tbody></table></div></div>';
    }


    private function YearBars(string $n, array $months, array $years, string $nowKey): string
    {
        $data = [];

        foreach ($years as $y) {
            $sn = 0.0;
            $sd = 0.0;
            $c = 0;
            $last = 0;
            $curOnly = null;
            for ($m = 1; $m <= 12; $m++) {
                $r = $months[sprintf('%04d-%02d', $y, $m)] ?? null;
                if (!$r || !isset($r['e'][$n]) || !($r['tot'] > 0)) {
                    continue;
                }
                if ($r['cur']) {
                    $curOnly = 100 * $r['e'][$n] / $r['tot'];
                    continue;
                }
                $sn += $r['e'][$n];
                $sd += $r['tot'];
                $c++;
                $last = $m;
            }
            if ($c > 0) {
                $data[$y] = [100 * $sn / $sd, $c < 12 ? ($last === 1 ? 'Jan' : 'bis ' . self::MON_SHORT[$last - 1]) : ''];
            } elseif ($curOnly !== null) {
                $data[$y] = [$curOnly, 'lfd. Monat'];
            }
        }

        if (!$data) {
            return '<div class="empty">Noch keine Jahreswerte.</div>';
        }

        $vals = array_column($data, 0);
        $max = max($vals);
        $scale = self::HeatScale($vals);
        $h = '<div class="ybs">';

        foreach ($data as $y => [$v, $note]) {
            $c = self::Rgb(self::Heat3($scale, $v, [34, 160, 80], [245, 190, 60], [230, 72, 77]));
            $h .= '<div class="yb"><span class="yy">' . $y . ($note !== '' ? ' <small>' . $note . '</small>' : '') . '</span>'
                . '<span class="trk"><i style="width:' . round(100 * $v / $max, 1) . '%;background:' . $c . '"></i></span>'
                . '<b>' . self::N($v, 1) . ' %</b></div>';
        }

        return $h . '</div>';
    }


    /** Monatsverlauf je Jahr als CSS-Popup (Radio je Jahr, ohne JavaScript) */
    private function MonthPopup(array $e, array $months, array $years, string $nowKey): array
    {
        $n = $e['name'];
        $id = $e['ident'];
        $yrs = [];
        $maxE = 0.0;
        $sh = [];

        foreach ($years as $y) {
            for ($m = 1; $m <= 12; $m++) {
                $r = $months[sprintf('%04d-%02d', $y, $m)] ?? null;
                if ($r && isset($r['e'][$n])) {
                    $yrs[$y] = true;
                    $maxE = max($maxE, $r['e'][$n]);
                    $s = self::Share($r, $n);
                    if ($s !== null) {
                        $sh[] = $s;
                    }
                }
            }
        }
        $yrs = array_keys($yrs);

        if (!$yrs) {
            return ['', []];
        }

        $radios = '<input type="radio" class="yr" name="yr-' . $id . '" id="yr-' . $id . '-0">';
        foreach ($yrs as $y) {
            $radios .= '<input type="radio" class="yr" name="yr-' . $id . '" id="yr-' . $id . '-' . $y . '">';
            $this->popCss .= '#yr-' . $id . '-' . $y . ':checked~#pop-' . $id . '{display:flex}'
                . '#yr-' . $id . '-' . $y . ':checked~#pop-' . $id . ' .v' . $y . ',#yr-' . $id . '-' . $y . ':checked~#pop-' . $id . ' .q' . $y . '{display:inline}'
                . '#yr-' . $id . '-' . $y . ':checked~#pop-' . $id . ' label[for="yr-' . $id . '-' . $y . '"]{background:#1d4ed8;color:#fff;border-color:#1d4ed8}';
        }

        // Diagramm 1: Strom je Monat (Balken), Vorjahr grau
        [$ticks, $top] = self::NiceTicks($maxE);
        $W = 900;
        $x0 = 110;
        $pw = $W - $x0 - 12;
        $sw = $pw / 12;
        $H1 = 230;
        $y0 = 12;
        $ph = $H1 - $y0 - 28;

        $s1 = '<svg class="svg" viewBox="0 0 ' . $W . ' ' . $H1 . '">';
        foreach ($ticks as $tv) {
            $yy = $y0 + $ph - $ph * $tv / $top;
            $s1 .= '<line x1="' . $x0 . '" x2="' . ($W - 12) . '" y1="' . round($yy, 1) . '" y2="' . round($yy, 1) . '" class="grid"/>'
                . '<text x="' . ($x0 - 8) . '" y="' . round($yy + 4, 1) . '" class="ax" text-anchor="end">' . self::Kilo($tv) . '</text>';
        }
        for ($m = 1; $m <= 12; $m++) {
            $s1 .= '<text x="' . round($x0 + ($m - 0.5) * $sw, 1) . '" y="' . ($H1 - 8) . '" class="ax" text-anchor="middle">' . self::MON_SHORT[$m - 1] . '</text>';
        }
        foreach ($yrs as $y) {
            foreach (['v' . $y => [$e['color'], 0.52], 'q' . ($y + 1) => ['#cbd5e1', 0.12]] as $cls => [$col, $off]) {
                $s1 .= '<g class="' . $cls . '">';
                for ($m = 1; $m <= 12; $m++) {
                    $r = $months[sprintf('%04d-%02d', $y, $m)] ?? null;
                    if (!$r || !isset($r['e'][$n])) {
                        continue;
                    }
                    $hh = $ph * $r['e'][$n] / $top;
                    $s1 .= '<rect x="' . round($x0 + ($m - 1) * $sw + $off * $sw, 1) . '" y="' . round($y0 + $ph - $hh, 1) . '" width="' . round($sw * 0.36, 1)
                        . '" height="' . round($hh, 1) . '" rx="2" fill="' . $col . '"' . ($r['cur'] ? ' fill-opacity=".5"' : '') . '>'
                        . '<title>' . self::MON_LONG[$m - 1] . ' ' . $y . ': ' . self::N($r['e'][$n]) . ' kWh</title></rect>';
                }
                $s1 .= '</g>';
            }
        }
        $s1 .= '</svg>';

        // Diagramm 2: Anteil je Monat (Linie), Vorjahr gestrichelt
        $lo = $sh ? min($sh) : 0;
        $hi = $sh ? max($sh) : 1;
        $pad = max(0.5, ($hi - $lo) * 0.15);
        $lo = max(0, floor($lo - $pad));
        $hi = ceil($hi + $pad);
        $H2 = 200;
        $ph2 = $H2 - $y0 - 28;
        $s2 = '<svg class="svg" viewBox="0 0 ' . $W . ' ' . $H2 . '">';
        $step = max(1, (int)ceil(($hi - $lo) / 4));
        for ($tv = $lo; $tv <= $hi + 1e-9; $tv += $step) {
            $yy = $y0 + $ph2 - $ph2 * ($tv - $lo) / max(1e-9, $hi - $lo);
            $s2 .= '<line x1="' . $x0 . '" x2="' . ($W - 12) . '" y1="' . round($yy, 1) . '" y2="' . round($yy, 1) . '" class="grid"/>'
                . '<text x="' . ($x0 - 8) . '" y="' . round($yy + 4, 1) . '" class="ax" text-anchor="end">' . self::N($tv, 0) . ' %</text>';
        }
        for ($m = 1; $m <= 12; $m++) {
            $s2 .= '<text x="' . round($x0 + ($m - 0.5) * $sw, 1) . '" y="' . ($H2 - 8) . '" class="ax" text-anchor="middle">' . self::MON_SHORT[$m - 1] . '</text>';
        }
        foreach ($yrs as $y) {
            foreach (['v' . $y => [$e['color'], '', 3], 'q' . ($y + 1) => ['#94a3b8', ' stroke-dasharray="6 5"', 2]] as $cls => [$col, $dash, $w]) {
                $d = '';
                $pen = 'M';
                $dots = '';
                for ($m = 1; $m <= 12; $m++) {
                    $r = $months[sprintf('%04d-%02d', $y, $m)] ?? null;
                    $v = $r ? self::Share($r, $n) : null;
                    if ($v === null) {
                        $pen = 'M';
                        continue;
                    }
                    $xx = $x0 + ($m - 0.5) * $sw;
                    $yy = $y0 + $ph2 - $ph2 * ($v - $lo) / max(1e-9, $hi - $lo);
                    $d .= $pen . round($xx, 1) . ' ' . round($yy, 1) . ' ';
                    $pen = 'L';
                    $dots .= '<circle cx="' . round($xx, 1) . '" cy="' . round($yy, 1) . '" r="' . ($w + 1.5) . '" fill="' . $col . '"><title>'
                        . self::MON_LONG[$m - 1] . ' ' . $y . ': ' . self::N($v, 1) . ' %</title></circle>';
                    if (strpos($cls, 'v') === 0) {
                        $dots .= '<text x="' . round($xx, 1) . '" y="' . round($yy - 10, 1) . '" class="ax b" text-anchor="middle">' . self::N($v, 1) . '</text>';
                    }
                }
                if ($d !== '') {
                    $s2 .= '<g class="' . $cls . '"><path d="' . $d . '" fill="none" stroke="' . $col . '" stroke-width="' . $w . '"' . $dash
                        . ' stroke-linejoin="round"/>' . $dots . '</g>';
                }
            }
        }
        $s2 .= '</svg>';

        $ysel = '';
        $pills = '';
        foreach ($yrs as $y) {
            $ysel .= '<span class="v' . $y . '">' . $y . (in_array($y - 1, $yrs, true) ? ' <small>vs. ' . ($y - 1) . '</small>' : '') . '</span>';
            $pills .= '<label for="yr-' . $id . '-' . $y . '">' . $y . '</label>';
        }

        $pop = '<div class="pop" id="pop-' . $id . '"><label class="pbg" for="yr-' . $id . '-0"></label><div class="pbox">'
            . '<div class="phd"><div><div class="ptt">Monatsverlauf ' . self::H($n) . ' <span class="ysel">' . $ysel . '</span></div>'
            . '<div class="pst">Farbe = gewähltes Jahr · grau bzw. gestrichelt = Vorjahr · Punkte/Balken überfahren = Werte</div></div>'
            . '<label class="px" for="yr-' . $id . '-0">×</label></div>'
            . '<div class="ypl">' . $pills . '</div>'
            . '<div class="pch">Stromverbrauch (kWh)</div><div class="sx">' . $s1 . '</div>'
            . '<div class="pch">Anteil am Gesamtstrom</div><div class="sx">' . $s2 . '</div>'
            . '</div></div>';

        return [$radios . $pop, $yrs];
    }


    // ---------- Bezugsgrößen ----------

    private function PaneRef(array $months, array $years, string $nowKey, string $prevKey): string
    {
        $unit = $this->ReadPropertyString('MassUnit');
        $rl = $this->ReadPropertyString('RawLabel');
        $pl = $this->ReadPropertyString('ProdLabel');

        $mass = $this->Mass();
        $h = $mass
            ? $this->PaneHead('Gesamtstrom, Bezugsgrößen und Einflussgrößen', 'Grundlage für den Anteil am Gesamtstrom, für kWh/' . $unit . ' und für die Ausgangsbasis (relevante Variablen nach ISO 50006)', '')
            : $this->PaneHead('Gesamtstrom und Einflussgrößen', 'Grundlage für den Anteil am Gesamtstrom und für die Ausgangsbasis (relevante Variablen nach ISO 50006)', '');

        $h .= $this->Matrix('Gesamtstrom (kWh)', 'Summe der Hauptzähler bzw. importierte Monatswerte', $months, $years,
            static function ($r) { return $r['tot'] !== null ? [$r['tot'], 1.0, $r['totP'], !empty($r['est']['Gesamtstrom'])] : null; },
            0, false, 'sum', '', null, 'Noch kein Gesamtstrom – Hauptzähler in der Instanz unter „Zähler“ zuordnen.');

        if (isset($this->enb['Gesamtstrom'])) {
            $h .= $this->EnBCard('Gesamtstrom', '#475569', $months, $years, $nowKey, $prevKey);
        }

        $g = '';
        foreach ($mass ? ['raw' => $rl, 'prod' => $pl] : [] as $k => $label) {
            $g .= $this->Matrix($label . ' (' . $unit . ')', 'Monatswerte aus Eingabe, Import oder Schnittstelle', $months, $years,
                static function ($r) use ($k) { return $r[$k] !== null ? [$r[$k], 1.0, false, false] : null; }, 1, false, 'sum', '', null,
                'Noch keine Werte – siehe „So kommen die Werte ins System“.');
        }
        foreach ($mass ? ['prod' => $pl, 'raw' => $rl] : [] as $k => $label) {
            $g .= $this->Matrix('Gesamtstrom je ' . $unit . ' ' . $label . ' (kWh/' . $unit . ')', 'Gesamtstrom ÷ ' . $label, $months, $years,
                static function ($r) use ($k) {
                    return $r['tot'] !== null && $r[$k] !== null && $r[$k] > 0 ? [$r['tot'], $r[$k], $r['totP'], false] : null;
                }, 1, true, 'ratio', '', null, 'Wird berechnet, sobald Gesamtstrom und ' . $label . ' vorliegen.');
        }
        if ($g !== '') {
            $h .= '<div class="g2">' . $g . '</div>';
        }

        // Einflussgrößen (relevante Variablen)
        $dg = '';
        foreach ($this->drv as $d) {
            if ($d['builtin']) {
                continue;
            }
            $mean = $d['kind'] === 4;
            $info = [0 => 'Kühlgradtage = Σ (Tagesmittel − ' . self::N($d['base'], 1) . ' °C) über alle Tage über der Basistemperatur',
                1 => 'Heizgradtage = Σ (' . self::N($d['base'], 1) . ' °C − Tagesmittel) über alle Tage unter der Basistemperatur',
                2 => 'Differenz des Zählerstands im Monat × Faktor', 3 => 'Stunden mit Status „ein“ im Monat',
                4 => 'zeitgewichteter Mittelwert des Monats (Gesamt = Mittel der Monate)', 5 => 'Monatswerte aus Eingabe/Import'][$d['kind']]
                . '. * = unvollständig, ≈ = ergänzt (Eingabe/Import).';
            $dg .= $this->Matrix($d['label'] . ($d['unit'] !== '' ? ' (' . $d['unit'] . ')' : ''), $info, $months, $years,
                static function ($r) use ($d) {
                    $n = $d['name'];
                    return isset($r['x'][$n]) ? [$r['x'][$n], 1.0, !empty($r['xp'][$n]), !empty($r['xe'][$n])] : null;
                }, $mean ? 1 : 0, false, $mean ? 'ratio' : 'sum', '', null,
                'Noch keine Werte – Variable archivieren und „Zählerwerte aus Archiv nachladen“ oder Monats-/Tageswerte importieren.');
        }
        $h .= $dg !== '' ? '<div class="g2">' . $dg . '</div>'
            : '<div class="card"><div class="chd"><span class="ct">Einflussgrößen</span></div><div class="empty">Noch keine eigenen Einflussgrößen – im Instanzformular unter „Einflussgrößen“ z. B. Außentemperatur oder Betriebsstunden anlegen. '
            . ($mass ? self::H($rl) . ', ' . self::H($pl) . ' und Kalendertage stehen' : 'Kalendertage stehen') . ' immer zur Verfügung.</div></div>';

        // fehlende Eingaben
        $miss = [];
        $first = null;
        foreach ($mass ? $months : [] as $mk => $r) {
            if ($r['raw'] !== null || $r['prod'] !== null) {
                $first = $mk;
                break;
            }
        }
        if ($first !== null) {
            foreach ($months as $mk => $r) {
                if ($mk >= $first && $mk < $nowKey && ($r['raw'] === null || $r['prod'] === null)) {
                    $miss[] = self::MonthLabel($mk) . ($r['raw'] === null ? ' ' . $rl : '') . ($r['prod'] === null ? ' ' . $pl : '');
                }
            }
        }

        $help = !$mass
            ? '<div class="card"><div class="chd"><span class="ct">So kommen die Werte ins System</span></div><div class="help"><ol>'
            . '<li><b>Zähler:</b> Energiezähler der Instanz unter „Zähler“ zuordnen – werden alle 60 s gelesen; Altdaten über „aus Archiv nachladen“.</li>'
            . '<li><b>Datei:</b> fehlende Monatswerte (z. B. KAESER-Auswertung) als CSV im Formular importieren oder in den Import-Ordner legen: '
            . '<code>Monat;Schluessel;Wert</code>, z. B. <code>2026-01;Druckluft;405112</code></li>'
            . '<li><b>Einflussgrößen:</b> Variablen archivieren oder Monats-/Tageswerte importieren (Schlüssel = Name der Einflussgröße).</li></ol>'
            . '<p>Rohstoffeinsatz und Produktionsvolumen (t) sind ausgeschaltet – im Instanzformular unter „Bezugsgrößen“ einschalten, sobald die Schnittstelle steht. '
            . 'Jede Eingabe und jeder Import wird mit Zeit, altem und neuem Wert protokolliert (ISO 50001, 7.5).</p></div></div>'
            : '<div class="card"><div class="chd"><span class="ct">So kommen die Werte ins System</span></div><div class="help">'
            . ($miss ? '<div class="miss"><b>Fehlt:</b> ' . self::H(implode(' · ', array_slice($miss, -12))) . '</div>' : '')
            . '<ol><li><b>WebFront / App:</b> Variablen „' . self::H($rl) . ' ' . self::MonthLabel($prevKey) . '“ und „' . self::H($pl) . ' '
            . self::MonthLabel($prevKey) . '“ der Instanz antippen und Wert eingeben (gilt immer für den Vormonat).</li>'
            . '<li><b>Instanzformular:</b> Monat, ' . self::H($rl) . ' und ' . self::H($pl) . ' eintragen → „Speichern“ (auch ältere Monate).</li>'
            . '<li><b>Datei:</b> CSV in den Import-Ordner legen (alle 10 min, danach Unterordner „erledigt“) oder im Formular importieren: '
            . '<code>Monat;Schluessel;Wert</code> bzw. <code>Monat;Rohstoff;Produktion</code></li>'
            . '<li><b>Schnittstelle (z. B. proALPHA):</b> <code>SEU_SetMonthValue(' . $this->InstanceID . ', "2026-11", "Rohstoff", 1234.5);</code> '
            . 'per Skript/JSON-RPC oder ERP-Export in den Import-Ordner.</li></ol>'
            . '<p>Jede Eingabe und jeder Import wird mit Zeit, altem und neuem Wert protokolliert (ISO 50001, 7.5).</p></div></div>';

        // Änderungsprotokoll (Importe zusammengefasst)
        $raw = json_decode($this->ReadAttributeString('ChangeLog'), true);
        $raw = is_array($raw) ? $raw : [];
        $log = [];
        foreach ($raw as $l) {
            $gk = $l['t'] . '|' . $l['s'];
            if (!isset($log[$gk])) {
                $log[$gk] = $l + ['cnt' => 0, 'm1' => $l['m'], 'm2' => $l['m']];
            }
            $log[$gk]['cnt']++;
            $log[$gk]['m1'] = min($log[$gk]['m1'], $l['m']);
            $log[$gk]['m2'] = max($log[$gk]['m2'], $l['m']);
            $log[$gk]['k'] = $log[$gk]['cnt'] > 1 ? $log[$gk]['cnt'] . ' Werte' : $l['k'];
            $log[$gk]['o'] = $log[$gk]['cnt'] > 1 ? null : $l['o'];
            $log[$gk]['n'] = $l['n'];
        }
        $log = array_slice(array_reverse(array_values($log)), 0, 12);

        $lh = '<div class="card"><div class="chd"><span class="ct">Änderungsprotokoll</span>'
            . self::Inf('Letzte Einträge, Importe zusammengefasst. Vollständig (300 Einträge) im Attribut der Instanz.') . '</div>';
        if (!$log) {
            $lh .= '<div class="empty">Noch keine Eingaben oder Importe.</div>';
        } else {
            $lh .= '<div class="tw"><table class="tb lg2"><thead><tr><th class="yl">Zeit</th><th>Monat</th><th>Kennzahl</th><th>alt</th><th>neu</th><th>Quelle</th></tr></thead><tbody>';
            foreach ($log as $l) {
                $many = $l['cnt'] > 1;
                $mon = $l['m'] === '' ? '' : ($many && $l['m1'] !== $l['m2'] ? self::MonthLabel($l['m1']) . ' – ' . self::MonthLabel($l['m2']) : self::MonthLabel($l['m']));
                $lh .= '<tr><td class="yl">' . date('d.m.Y H:i', (int)$l['t']) . '</td><td>' . $mon . '</td><td>' . self::H((string)$l['k']) . '</td>'
                    . '<td>' . ($l['o'] === null ? '–' : self::N($l['o'], 1)) . '</td><td>' . ($many || $l['n'] === null ? '–' : self::N($l['n'], 1)) . '</td>'
                    . '<td>' . self::H((string)$l['s']) . '</td></tr>';
            }
            $lh .= '</tbody></table></div>';
        }
        $lh .= '</div>';

        return $h . '<div class="g2b">' . $help . $lh . '</div>';
    }


    // ---------- Bewertung ----------

    private function Assessment(array $e, array $months, string $nowKey, string $prevKey): string
    {
        $n = $e['name'];
        $unit = $this->ReadPropertyString('MassUnit');
        $out = [];
        $full = $this->FullYears($months, $n);

        if ($full) {
            $ly = array_key_last($full);
            $t = 'Im Jahr ' . $ly . ' lag der Anteil von ' . $n . ' am Gesamtstrom bei ' . self::N($full[$ly], 1) . ' %';
            if (isset($full[$ly - 1])) {
                $t .= ' (' . ($ly - 1) . ': ' . self::N($full[$ly - 1], 1) . ' %, ' . self::Sign($full[$ly] - $full[$ly - 1])
                    . self::N(abs($full[$ly] - $full[$ly - 1]), 1) . ' Pp.)';
            }
            $out[] = $t . '.';
        }

        $py = (int)substr($prevKey, 0, 4);
        $pm = (int)substr($prevKey, 5, 2);
        [$a, $b] = $this->Ytd($months, $prevKey, static function ($r) use ($n) {
            return isset($r['e'][$n]) && $r['tot'] !== null ? [100 * $r['e'][$n], $r['tot']] : null;
        });
        if ($a !== null && !isset($full[$py])) {
            $t = $py . ' (bis ' . self::MON_LONG[$pm - 1] . ') beträgt der Anteil ' . self::N($a, 1) . ' %';
            if ($b !== null) {
                $t .= ' gegenüber ' . self::N($b, 1) . ' % im Vorjahreszeitraum (' . self::Sign($a - $b) . self::N(abs($a - $b), 1) . ' Pp.)';
            }
            [$ye, $ye1] = $this->Ytd($months, $prevKey, static function ($r) use ($n) { return isset($r['e'][$n]) ? [$r['e'][$n], 1.0] : null; });
            if ($ye !== null && $ye1 !== null && $ye1 > 0) {
                $d = 100 * ($ye / $ye1 - 1);
                $t .= '; der Stromverbrauch ' . ($d >= 0 ? 'stieg' : 'sank') . ' um ' . self::N(abs($d), 1) . ' % auf ' . self::N($ye / 1000, 1) . ' MWh';
            }
            $out[] = $t . '.';
        }

        [$p, $p1] = $this->Mass() ? $this->Ytd($months, $prevKey, static function ($r) use ($n) {
            return isset($r['e'][$n]) && $r['prod'] !== null ? [$r['e'][$n], $r['prod']] : null;
        }) : [null, null];
        if ($p !== null) {
            $t = 'Bezogen auf das ' . $this->ReadPropertyString('ProdLabel') . ' wurden ' . self::N($p, 1) . ' kWh/' . $unit . ' benötigt';
            if ($p1 !== null && $p1 > 0) {
                $t .= ' (' . self::Sign(100 * ($p / $p1 - 1)) . self::N(abs(100 * ($p / $p1 - 1)), 1) . ' % ggü. Vorjahreszeitraum)';
            }
            $out[] = $t . '.';
        }

        if (count($full) >= 3) {
            $fy = array_key_first($full);
            $ly = array_key_last($full);
            $d = $full[$ly] - $full[$fy];
            $out[] = 'Seit ' . $fy . ' ist der Anteil von ' . self::N($full[$fy], 1) . ' % auf ' . self::N($full[$ly], 1) . ' % '
                . ($d < 0 ? 'gesunken' : 'gestiegen') . ' (' . self::Sign($d) . self::N(abs($d), 1) . ' Pp.).';
        }

        $rc = $months[$nowKey] ?? null;
        if ($rc && isset($rc['e'][$n]) && !isset($months[$prevKey]['e'][$n])) {
            $sh = self::Share($rc, $n);
            $since = $this->AutoSince($months, $n);
            $t = 'Getrennte Erfassung seit ' . ($since ? self::MonthName($since) : self::MonthName($nowKey)) . ': im laufenden Monat bisher '
                . self::N($rc['e'][$n]) . ' kWh' . ($sh !== null ? ', Anteil ' . self::N($sh, 1) . ' %' : '');
            if (isset($rc['m3'][$n]) && $rc['m3'][$n] > 0) {
                $t .= ', spezifische Energie ' . self::N($rc['e'][$n] / $rc['m3'][$n], 3) . ' kWh/m³';
            }
            $out[] = $t . '. Vergleiche folgen, sobald abgeschlossene Monate vorliegen.';
        }

        // normalisierte EnPI (Ausgangsbasis)
        $b = $this->enb[$n] ?? null;
        if ($b !== null) {
            $rev = end($b['revs']);
            $f = $rev['fit'];
            [$sa, $sx, $c] = self::EnbYtd($b, $prevKey);
            if ($f['kind'] !== 'none' && $sx > 0) {
                $d = 100 * ($sa / $sx - 1);
                $t = 'Gegenüber der energetischen Ausgangsbasis (' . self::MonthLabel($rev['from']) . '–' . self::MonthLabel($rev['to']) . ', '
                    . $this->ModelShort($f) . ') lag der Verbrauch ' . $py . ' (' . self::MonRange($prevKey) . ') '
                    . (abs($d) < 0.05 ? 'auf dem Niveau des Erwartungswerts' : self::N(abs($d), 1) . ' % ' . ($d < 0 ? 'unter' : 'über') . ' dem Erwartungswert');
                if ($b['cus']) {
                    $cv = end($b['cus']);
                    $t .= '; kumuliert ergibt sich ein ' . ($cv < 0 ? 'Minderverbrauch' : 'Mehrverbrauch') . ' von ' . self::N(abs($cv) / 1000, 1) . ' MWh';
                }
                $t .= '.';
                if ($f['status'] !== 'ok') {
                    $t .= ' Hinweis: Modell ' . self::STATUS_TEXT[$f['status']] . ($f['msgs'] ? ' (' . implode('; ', $f['msgs']) . ')' : '') . '.';
                }
                $out[] = $t;
            } elseif ($f['kind'] !== 'none') {
                $out[] = 'Die Ausgangsbasis ' . self::MonthLabel($rev['from']) . '–' . self::MonthLabel($rev['to']) . ' ist festgelegt; der Vergleich mit dem Erwartungswert beginnt ab '
                    . self::MonthName($rev['validFrom']) . '.';
            }
        }

        if ($e['kind'] === 'group') {
            $out[] = 'Die Gruppe ist die Summe von ' . implode(' und ', $e['members'])
                . '; vor der Aufteilung erfasste Monate stammen aus der Gesamterfassung und laufen lückenlos weiter.';
        }

        // eigener Text aus der SEU-Liste (z. B. aus dem Energiebericht), danach automatische Bewertung
        $h = '';
        $own = $this->OwnText($n);
        if ($own !== '') {
            $h .= '<p>' . nl2br(self::H($own)) . '</p>';
        }

        if ($out) {
            $h .= '<p class="auto">' . self::H(implode(' ', $out)) . '</p>';
        }

        return $h !== '' ? '<div class="assess">' . $h . '</div>'
            : '<div class="empty">Sobald Monatswerte vorliegen, steht hier eine kurze Bewertung für den Energiebericht.</div>';
    }


    private function OwnText(string $n): string
    {
        foreach ($this->SEUs() as $s) {
            if ($s['Name'] === $n) {
                return $s['Text'];
            }
        }
        return self::GROUP_TEXT[$n] ?? '';
    }


    /** Laufendes Jahr bis Monat $toKey und gleicher Zeitraum Vorjahr; $f(r) → [Zähler, Nenner] oder null */
    private function Ytd(array $months, string $toKey, callable $f): array
    {
        $y = (int)substr($toKey, 0, 4);
        $mTo = (int)substr($toKey, 5, 2);
        $a = [0.0, 0.0];
        $b = [0.0, 0.0];
        $aOnly = [0.0, 0.0];
        $c = 0;
        $cb = 0;

        for ($m = 1; $m <= $mTo; $m++) {
            $r0 = $months[sprintf('%04d-%02d', $y, $m)] ?? null;
            $r1 = $months[sprintf('%04d-%02d', $y - 1, $m)] ?? null;
            $v0 = $r0 ? $f($r0) : null;
            $v1 = $r1 ? $f($r1) : null;
            $ok0 = $v0 !== null && $v0[0] !== null && $v0[1] !== null && $v0[1] > 0;
            $ok1 = $v1 !== null && $v1[0] !== null && $v1[1] !== null && $v1[1] > 0;
            if ($ok0) {
                $aOnly[0] += $v0[0];
                $aOnly[1] += $v0[1];
                $c++;
            }
            if ($ok0 && $ok1) {
                $a[0] += $v0[0];
                $a[1] += $v0[1];
                $b[0] += $v1[0];
                $b[1] += $v1[1];
                $cb++;
            }
        }

        $cur = $c > 0 && $aOnly[1] > 0 ? $aOnly[0] / $aOnly[1] : null;
        $prev = ($cb > 0 && $cb === $c && $b[1] > 0) ? $b[0] / $b[1] : null;

        return [$cur, $prev];
    }


    // ============================================
    // 10. DIAGRAMME
    // ============================================

    private function StackChart(array $ents, array $months, string $nowKey): string
    {
        $keys = [];
        $t = strtotime($nowKey . '-01');
        for ($i = 23; $i >= 0; $i--) {
            $keys[] = date('Y-m', strtotime('-' . $i . ' months', $t));
        }

        $top = array_filter($ents, static function ($e) { return $e['parent'] === null; });
        $bars = [];
        $max = 0.0;

        foreach ($keys as $mk) {
            $r = $months[$mk] ?? null;
            $segs = [];
            $sum = 0.0;
            if ($r) {
                foreach ($top as $e) {
                    $n = $e['name'];
                    if (!isset($r['e'][$n])) {
                        continue;
                    }
                    $useMembers = $e['kind'] === 'group' && !empty($r['auto'][$n]);
                    if ($useMembers) {
                        foreach ($e['members'] as $m) {
                            if (isset($r['e'][$m])) {
                                $segs[] = [$m, $r['e'][$m], $ents[$m]['color']];
                            }
                        }
                    } else {
                        $segs[] = [$n, $r['e'][$n], $e['color']];
                    }
                    $sum += $r['e'][$n];
                }
                if ($r['tot'] !== null && $r['tot'] > $sum) {
                    $segs[] = $this->RestOk($r) ? ['nicht zugeordnet', $r['tot'] - $sum, '#d9dee6'] : ['übrige (SEU nicht erfasst)', $r['tot'] - $sum, '#eef1f5'];
                }
            }
            $max = max($max, $sum, (float)($r['tot'] ?? 0));
            $bars[$mk] = ['segs' => $segs, 'tot' => $r['tot'] ?? null, 'cur' => $mk === $nowKey];
        }

        if ($max <= 0) {
            return '<div class="empty">Noch keine Monatswerte in den letzten 24 Monaten.</div>';
        }

        [$ticks, $topV] = self::NiceTicks($max);
        $W = 1400;
        $H = 300;
        $x0 = 104;
        $y0 = 12;
        $pw = $W - $x0 - 10;
        $ph = $H - $y0 - 44;
        $bw = $pw / count($keys);

        $s = '<svg class="svg" viewBox="0 0 ' . $W . ' ' . $H . '">';
        foreach ($ticks as $tv) {
            $y = $y0 + $ph - $ph * $tv / $topV;
            $s .= '<line x1="' . $x0 . '" x2="' . ($W - 10) . '" y1="' . round($y, 1) . '" y2="' . round($y, 1) . '" class="grid"/>'
                . '<text x="' . ($x0 - 10) . '" y="' . round($y + 4, 1) . '" class="ax" text-anchor="end">' . self::Kilo($tv) . '</text>';
        }

        $i = 0;
        foreach ($bars as $mk => $b) {
            $x = $x0 + $i * $bw + $bw * 0.16;
            $w = $bw * 0.68;
            $y = $y0 + $ph;
            $tip = self::MonthName($mk) . ($b['cur'] ? ' (laufend)' : '');
            foreach ($b['segs'] as [$label, $v, $c]) {
                $tip .= "\n" . $label . ': ' . self::N($v) . ' kWh' . ($b['tot'] > 0 ? ' (' . self::N(100 * $v / $b['tot'], 1) . ' %)' : '');
            }
            if ($b['tot'] !== null) {
                $tip .= "\nGesamtstrom: " . self::N($b['tot']) . ' kWh';
            }
            $s .= '<g><title>' . self::H($tip) . '</title>';
            $segs = $b['segs'];
            foreach ($segs as $k => [$label, $v, $c]) {
                $hgt = $ph * $v / $topV;
                $y -= $hgt;
                $s .= '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($w, 1) . '" height="' . round(max(0, $hgt), 1)
                    . '" fill="' . $c . '"' . ($b['cur'] ? ' fill-opacity=".5"' : '') . '/>';
            }
            $s .= '<rect x="' . round($x0 + $i * $bw, 1) . '" y="' . $y0 . '" width="' . round($bw, 1) . '" height="' . $ph . '" fill="transparent"/></g>';
            $m = (int)substr($mk, 5, 2);
            $s .= '<text x="' . round($x + $w / 2, 1) . '" y="' . ($y0 + $ph + 18) . '" class="ax" text-anchor="middle">' . self::MON_SHORT[$m - 1] . '</text>';
            if ($m === 1 || $i === 0) {
                $s .= '<text x="' . round($x + $w / 2, 1) . '" y="' . ($y0 + $ph + 37) . '" class="ax b" text-anchor="middle">' . substr($mk, 0, 4) . '</text>';
            }
            $i++;
        }
        $s .= '</svg>';

        $leg = '<div class="leg">';
        foreach ($ents as $e) {
            $leg .= '<span><i style="background:' . $e['color'] . '"></i>' . self::H($e['name']) . '</span>';
        }
        $leg .= '<span><i style="background:#d9dee6"></i>nicht zugeordnet</span></div>';

        return '<div class="sx">' . $s . '</div>' . $leg;
    }


    private static function NiceTicks(float $max): array
    {
        if ($max <= 0) {
            return [[0, 1], 1];
        }
        $raw = $max / 4;
        $mag = pow(10, floor(log10($raw)));
        $step = $mag;
        foreach ([1, 2, 2.5, 5, 10] as $f) {
            if ($f * $mag >= $raw) {
                $step = $f * $mag;
                break;
            }
        }
        $top = ceil($max / $step) * $step;
        $ticks = [];
        for ($v = 0; $v <= $top + 1e-9; $v += $step) {
            $ticks[] = $v;
        }
        return [$ticks, $top];
    }


    private static function Kilo(float $v): string
    {
        if ($v >= 1e6) {
            return self::N($v / 1e6, fmod($v, 1e6) ? 1 : 0) . ' GWh';
        }
        if ($v >= 1e3) {
            return self::N($v / 1e3, fmod($v, 1e3) ? 1 : 0) . ' MWh';
        }
        return self::N($v, 0);
    }


    // ============================================
    // 11. FARBEN / FORMAT
    // ============================================

    /** Skala wie Excel-3-Farbskala: Minimum, Median, Maximum */
    private static function HeatScale(array $vals): ?array
    {
        $v = array_values(array_filter($vals, static function ($x) { return $x !== null && is_finite($x); }));
        if (count($v) < 2) {
            return null;
        }
        sort($v);
        $n = count($v);
        $mid = $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
        return [$v[0], $mid, $v[$n - 1]];
    }


    private static function Heat3(?array $sc, float $x, array $G, array $Y, array $R): array
    {
        if ($sc === null || $sc[2] - $sc[0] < 1e-12) {
            return $Y;
        }
        [$a, $m, $b] = $sc;
        if ($x <= $m) {
            $t = $m > $a ? max(0.0, min(1.0, ($x - $a) / ($m - $a))) : 1.0;
            $p = $G;
            $q = $Y;
        } else {
            $t = $b > $m ? max(0.0, min(1.0, ($x - $m) / ($b - $m))) : 0.0;
            $p = $Y;
            $q = $R;
        }
        return [$p[0] + ($q[0] - $p[0]) * $t, $p[1] + ($q[1] - $p[1]) * $t, $p[2] + ($q[2] - $p[2]) * $t];
    }


    private static function Rgb(array $c): string
    {
        return sprintf('#%02x%02x%02x', (int)round($c[0]), (int)round($c[1]), (int)round($c[2]));
    }


    /** Pastell-Badge: Hintergrund und Schrift aus der Skala */
    private static function Badge(?array $sc, float $x, bool $strong): string
    {
        $bg = $strong
            ? self::Heat3($sc, $x, [196, 236, 206], [250, 229, 158], [248, 196, 196])
            : self::Heat3($sc, $x, [221, 243, 227], [253, 243, 200], [252, 222, 222]);
        $fg = $strong
            ? self::Heat3($sc, $x, [21, 101, 52], [133, 90, 0], [176, 30, 30])
            : self::Heat3($sc, $x, [46, 125, 67], [161, 110, 0], [200, 50, 50]);
        return 'background:' . self::Rgb($bg) . ';color:' . self::Rgb($fg);
    }


    private static function Opt(?float $v, int $d): string
    {
        return $v === null ? '–' : self::N($v, $d);
    }


    private static function MonthName(string $mk): string
    {
        return self::MON_LONG[(int)substr($mk, 5, 2) - 1] . ' ' . substr($mk, 0, 4);
    }


    /** Kurzform, z. B. „Druckluft HD“ → „DL HD“ */
    private static function Short(string $n): string
    {
        return preg_replace('/^Druckluft\b/u', 'DL', $n);
    }


    private static function FontFiles(string $dir): array
    {
        $cuts = [400 => 'Poppins-Regular', 500 => 'Poppins-Medium', 600 => 'Poppins-SemiBold', 700 => 'Poppins-Bold'];
        $found = [];
        foreach ($cuts as $w => $base) {
            foreach (['woff2', 'woff', 'ttf'] as $ext) {
                if (is_file($dir . $base . '.' . $ext)) {
                    $found[$w] = $base . '.' . $ext;
                    break;
                }
            }
        }
        return $found;
    }


    private static function FontCss(string $mode, string $url, array $files): string
    {
        if ($mode === 'google') {
            return '<style>@import url(\'https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap\');</style>';
        }
        if ($mode !== 'lokal' || !$files) {
            return '';
        }
        $fmt = ['ttf' => 'truetype', 'woff2' => 'woff2', 'woff' => 'woff'];
        $css = '';
        foreach ($files as $w => $file) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $base = pathinfo($file, PATHINFO_FILENAME);
            $css .= "@font-face{font-family:'Poppins';font-style:normal;font-weight:" . $w . ';font-display:swap;'
                . "src:local('" . str_replace('-', ' ', $base) . "'),local('" . $base . "'),"
                . "url('" . rtrim($url, '/') . '/' . rawurlencode($file) . "') format('" . $fmt[$ext] . "');}\n";
        }
        return '<style>' . $css . '</style>';
    }


    private static function Css(): string
    {
        return <<<'CSS'
<style>
html { font-size: clamp(11px, calc(7.5px + 0.32vw), 14px); -webkit-text-size-adjust: 100%; text-size-adjust: 100%; }
html, body { margin: 0; padding: 0; background: #fff; }
.pg { font-family: 'Poppins', Arial, sans-serif; color: #374151; background: #fff; padding: .7rem .7rem .6rem;
      box-sizing: border-box; line-height: 1.4; min-height: 100vh; }
.pg * { box-sizing: border-box; font-family: inherit; }
.tabr, .yr { position: absolute; opacity: 0; pointer-events: none; }

/* Reiter */
.tabs { display: flex; gap: .35rem; margin-bottom: .8rem; overflow-x: auto; scrollbar-width: none; padding-bottom: 2px; }
.tabs::-webkit-scrollbar { display: none; }
.tab { cursor: pointer; white-space: nowrap; border: 1px solid #e5e7eb; background: #fff; border-radius: 999px;
       padding: .3rem .85rem; font-size: .82rem; font-weight: 600; color: #4b5563; user-select: none; }
.tab.sub { font-weight: 500; }
.tab:hover { border-color: #bcd0ee; }
.pane { display: none; }

/* Kopf */
.ph { display: flex; align-items: center; gap: .4rem 1rem; flex-wrap: wrap; margin: 0 0 .8rem; }
.ph h1 { margin: 0; font-size: 1.55rem; font-weight: 700; color: #1f2937; display: flex; align-items: center; gap: .45rem; }
.pr { margin-left: auto; display: flex; align-items: center; gap: .45rem; flex-wrap: wrap; }
.st { font-size: .8rem; color: #4b5563; white-space: nowrap; }
.pl { border-radius: 999px; padding: .2rem .65rem; font-size: .72rem; font-weight: 600; white-space: nowrap; }
.pl.y { background: #fdf3c8; color: #92400e; }
.pl.g { background: #dcf3e3; color: #166534; }
.pl.n { background: #e9edf3; color: #475569; }
.pl.r { background: #fde2e2; color: #b91c1c; }
.inf { display: inline-flex; align-items: center; justify-content: center; width: 1.05rem; height: 1.05rem; border-radius: 50%;
       background: #eef1f5; color: #6b7280; font-size: .66rem; font-weight: 700; font-style: italic; cursor: help; flex: none; }

/* Kacheln */
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr)); gap: .8rem; margin-bottom: .8rem; }
.tile { background: #eef3f9; border-radius: 10px; padding: .75rem 1rem .8rem; min-width: 0; display: block; color: inherit; }
.tile.lnk { cursor: pointer; }
.tile.lnk:hover { background: #e6eef8; }
.tl { display: flex; justify-content: space-between; gap: .5rem; font-size: .82rem; color: #4b5563; }
.tic { display: flex; gap: .35rem; align-items: center; }
.trd { width: 1.45rem; height: 1.45rem; border-radius: 6px; background: #dbe7f6; color: #3b82f6; display: inline-flex;
       align-items: center; justify-content: center; cursor: pointer; }
.trd svg { width: .95rem; height: .95rem; }
.trd:hover { background: #c9dbf3; }
.tv { font-size: 2.15rem; font-weight: 700; line-height: 1.15; margin: .25rem 0 .15rem; letter-spacing: -.01em; }
.tv small { font-size: 1rem; font-weight: 500; color: #6b7280; margin-left: .25rem; }
.ts { font-size: .76rem; color: #4b5563; }
.ts b { font-weight: 600; color: #374151; }
b.up { color: #ea580c; }
b.dn { color: #16a34a; }
b.eq { color: #6b7280; }

/* Karten und Tabellen */
.card { background: #fff; border: 1px solid #e5e9f0; border-radius: 10px; padding: .75rem 0 .55rem; margin-bottom: .8rem; min-width: 0; }
.chd { display: flex; align-items: center; gap: .45rem; padding: 0 .9rem .55rem; }
.ct { font-weight: 700; font-size: .95rem; color: #1f2937; }
.sp { flex: 1; }
.lg { display: inline-flex; align-items: center; gap: .3rem; font-size: .72rem; color: #4b5563; }
.lg i { display: inline-block; width: .85rem; height: .6rem; border-radius: 3px; margin-left: .45rem; }
.g2, .g2b { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 44rem), 1fr)); gap: 0 .8rem; }
.empty { font-size: .82rem; margin: 0 .9rem; padding: .7rem .8rem; background: #f6f8fb; border-radius: 8px; color: #4b5563; }

.tw { overflow-x: auto; -webkit-overflow-scrolling: touch; }
.tb { width: 100%; border-collapse: collapse; font-size: .8rem; font-variant-numeric: tabular-nums; min-width: 52rem; }
.tb th { background: #f3f5f8; font-weight: 600; color: #374151; text-align: right; padding: .5rem .55rem; white-space: nowrap; }
.tb td { text-align: right; padding: .48rem .55rem; border-bottom: 1px solid #eef1f5; white-space: nowrap; color: #374151; }
.tb tr:last-child td { border-bottom: 0; }
.tb .yl { text-align: left; position: sticky; left: 0; background: #fff; z-index: 1; font-weight: 500; padding-left: .9rem; }
.tb th.yl { background: #f3f5f8; }
.tb td.yl label { cursor: pointer; display: block; }
.tb td.yl label:hover { color: #1d4ed8; text-decoration: underline; }
.tb .tot { font-weight: 700; color: #1f2937; padding-right: .9rem; border-left: 1px solid #eef1f5; }
.tb tr.cy td { background: #f5f8fc; }
.tb tr.cy td.yl { background: #f5f8fc; }
.tb tr.sum td { font-weight: 700; border-top: 1px solid #cbd5e1; }
.tb td.ind { padding-left: 1.7rem; font-weight: 400; }
.tb td.na { color: #c0c7d1; }
.tb td.cur { font-style: italic; color: #2563eb; }
.tb .ev { border-bottom: 1px dotted #94a3b8; padding-bottom: 1px; }
.tb .ap { color: #6b7280; margin-right: .3rem; font-style: normal; }
.tb sup { font-size: .7em; margin-left: 1px; color: #6b7280; }
.bd { display: inline-block; border-radius: 6px; padding: .12rem .45rem; font-weight: 500; }
.bd.s { font-weight: 700; }
.tb.lg2 td { text-align: left; }
.g2 .tb { min-width: 0; font-size: .76rem; }
.g2 .tb th, .g2 .tb td { padding-left: .3rem; padding-right: .3rem; }
.g2 .tb .yl { padding-left: .9rem; }
.g2 .bd { padding: .1rem .3rem; }
.fn { font-size: .7rem; color: #4b5563; padding: .55rem .9rem 0; }
.fn .cur { color: #2563eb; font-style: italic; font-weight: 600; }

/* Jahresentwicklung */
.ybs { padding: .2rem .9rem .3rem; display: flex; flex-direction: column; gap: .55rem; }
.yb { display: grid; grid-template-columns: 6rem 1fr 3.6rem; align-items: center; gap: .6rem; font-size: .8rem; }
.yy small { color: #6b7280; font-size: .7rem; }
.trk { height: .42rem; background: #edf0f4; border-radius: 999px; overflow: hidden; }
.trk i { display: block; height: 100%; border-radius: 999px; }
.yb b { text-align: right; color: #1f2937; }

.assess { padding: .1rem .9rem .3rem; font-size: .82rem; color: #374151; }
.assess p { margin: 0 0 .6rem; }
.assess p.auto { color: #4b5563; }
.help { font-size: .82rem; padding: 0 .9rem .3rem; }
.help ol { padding-left: 1.2rem; margin: .3rem 0; }
.help li { margin-bottom: .4rem; }
.help code { background: #f3f5f8; border-radius: 5px; padding: .05rem .35rem; font-family: Consolas, monospace; font-size: .76rem; }
.miss { background: #fdf3c8; color: #92400e; border-radius: 8px; padding: .4rem .65rem; margin-bottom: .45rem; }

/* Ausgangsbasis */
.mdl { margin: 0 .9rem .7rem; padding: .6rem .8rem; background: #f6f8fb; border-radius: 8px; font-size: .8rem; color: #374151; }
.mdl b { color: #1f2937; font-weight: 600; }
.frm { font-family: Consolas, 'Courier New', monospace; font-size: .82rem; color: #1f2937; margin: .3rem 0; word-break: break-word; }
.sts { color: #4b5563; font-size: .76rem; margin-top: .15rem; }
.msg { color: #92400e; font-size: .76rem; margin-top: .15rem; }
.tiles.in { padding: 0 .9rem; }
.g2c { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 30rem), 1fr)); gap: .4rem 1.2rem; padding: 0 .9rem; }
.g2c .sx { padding: 0; }
.g2c .leg { padding: .2rem 0 0; }
.g2c .pch { margin-top: .1rem; }
.pch { font-size: .85rem; font-weight: 700; color: #1f2937; margin: .7rem 0 .2rem; }
.leg i.ln { background: none; border-top: 2px dashed #1f2937; height: 0; width: 1rem; border-radius: 0; vertical-align: 3px; }
.svg .grid.zero { stroke: #94a3b8; stroke-width: 1.2; }
.dt { margin: .6rem .9rem 0; font-size: .8rem; }
.dt summary { cursor: pointer; color: #1d4ed8; font-weight: 600; }
.dt .tb { min-width: 0; margin-top: .4rem; }
.tb.lg3 { min-width: 0; }
.tb.lg3 td, .tb.lg3 th { text-align: right; }
.tb.lg3 .yl { text-align: left; }
.tb.lg3 .lft, .tb.lg3 td.lft { text-align: left; white-space: normal; }

/* Diagramme */
.svg { width: 100%; height: auto; display: block; }
.svg .grid { stroke: #eef1f5; stroke-width: 1; }
.svg .ax { font-size: 15px; fill: #6b7280; }
.svg .ax.b { font-weight: 600; fill: #374151; font-size: 13px; }
.svg g:hover > rect { filter: brightness(.94); }
.sx { padding: 0 .9rem; }
.leg { display: flex; flex-wrap: wrap; gap: .25rem 1rem; font-size: .75rem; padding: .3rem .9rem 0; color: #4b5563; }
.leg i { display: inline-block; width: .75rem; height: .75rem; border-radius: 3px; margin-right: .35rem; vertical-align: -1px; }

/* Popup Monatsverlauf */
.pop { position: fixed; inset: 0; z-index: 50; display: none; align-items: center; justify-content: center; }
.pbg { position: absolute; inset: 0; background: rgba(17,24,39,.35); cursor: pointer; }
.pbox { position: relative; background: #fff; border-radius: 12px; width: min(1100px, 94vw); max-height: 92vh; overflow: auto;
        padding: 1rem 1.2rem 1rem; box-shadow: 0 20px 50px rgba(15,23,42,.25); }
.phd { display: flex; justify-content: space-between; gap: 1rem; border-bottom: 1px solid #eef1f5; padding-bottom: .6rem; }
.ptt { font-size: 1.15rem; font-weight: 700; color: #1f2937; }
.ptt small { font-weight: 500; color: #6b7280; font-size: .8rem; }
.pst { font-size: .75rem; color: #6b7280; }
.px { width: 2rem; height: 2rem; border-radius: 50%; background: #f1f4f8; display: flex; align-items: center; justify-content: center;
      font-size: 1.2rem; cursor: pointer; flex: none; }
.ypl { display: flex; gap: .35rem; flex-wrap: wrap; margin: .7rem 0 .2rem; }
.ypl label { cursor: pointer; border: 1px solid #e5e7eb; border-radius: 999px; padding: .2rem .7rem; font-size: .78rem; font-weight: 600; }
.pch { font-size: .85rem; font-weight: 700; color: #1f2937; margin: .7rem 0 .2rem; }
.pop .sx { padding: 0; }
.pop svg .v, .pop svg [class^="v"], .pop svg [class^="q"], .ysel span { display: none; }

/* Smartphone */
@media (max-width: 640px) {
    .pg { padding: .5rem .45rem; }
    .ph h1 { font-size: 1.2rem; }
    .pr { margin-left: 0; }
    .tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .5rem; }
    .tile { padding: .6rem .65rem; }
    .tv { font-size: 1.55rem; }
    .tl { font-size: .74rem; }
    .tb, .g2 .tb { min-width: 46rem; }
    .chd { flex-wrap: wrap; }
    .yb { grid-template-columns: 4.6rem 1fr 3.2rem; }
    .sx { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .sx .svg { min-width: 760px; }
    .svg .ax { font-size: 20px; }
    .pbox { width: 100vw; max-height: 100vh; height: 100%; border-radius: 0; padding: .8rem; }
    .sx.s2 .svg { min-width: 600px; }
    .sx.s2 .svg .ax { font-size: 17px; }
    .g2c { padding: 0 .6rem; }
    .mdl { margin: 0 .6rem .6rem; }
    .tiles.in { padding: 0 .6rem; }
}
</style>
CSS;
    }
}
