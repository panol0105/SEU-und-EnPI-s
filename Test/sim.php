<?php
// Offline-Simulation: php sim.php  → demo.html (im Browser öffnen)
require __DIR__ . '/stubs.php';
require __DIR__ . '/../SEUEnPI/SEUEnPI/module.php';
class T extends SEUEnPI {
    protected function Now(): int { return $GLOBALS['SIMTIME']; }
    protected function EnableAction($i) {}
    public function Run2() { $this->Update(); }
}
@mkdir('/tmp/symcon/enpi', 0777, true);
@mkdir('/tmp/symcon', 0777, true);
date_default_timezone_set('Europe/Berlin');
mt_srand(7);
$end = strtotime($argv[1] ?? '2026-12-14 10:40:00');
$GLOBALS['SIMTIME'] = strtotime('2026-12-14 08:00:00');

// Zähler: 2 Trafos (Gesamt), Maschinen, Prozesskälte – archiviert seit 1.1.2025
$tr1 = _newVar(2); $tr2 = _newVar(2); $ma = _newVar(2); $pk = _newVar(2);
$hd = _newVar(2); $nd = _newVar(2); $hv = _newVar(2); $nv = _newVar(2);
// Einflussgrößen: Außentemperatur (archiviert ab 07/2025, davor DWD-Tageswerte per CSV),
// Betriebsstundenzähler Kompressoren, Status Kältemaschine KM1
$temp = _newVar(2); $rt = _newVar(2); $km = _newVar(0);
$val = [$tr1 => 8.0e6, $tr2 => 5.5e6, $ma => 3.1e6, $pk => 1.2e6, $hd => 2.2e6, $nd => 1.4e6, $hv => 9.0e7, $nv => 6.0e7, $rt => 41250.0];
foreach ($val as $v => $x) { $GLOBALS['AC'][$v] = true; }
$GLOBALS['AC'][$temp] = $GLOBALS['AC'][$km] = true;
// Druckluft 2026 aus KAESER (wie bisher monatlich), Gesamt passt dazu
$dl26 = [405112, 371880, 420050, 377400, 430900, 401200, 455300, 470100, 440800, 432000, 418700];
$csv = "Monat;Schluessel;Wert\n";
$dwd = "Datum;Außentemperatur\n";
$prodSum = [];
$td = 0.0; $tdDay = '';
for ($t = strtotime('2025-01-01'); $t < $end; $t += 3600) {
    $m = (int)date('n', $t); $y = (int)date('Y', $t); $hour = (int)date('G', $t); $wd = (int)date('N', $t);
    $mk = date('Y-m', $t);
    if ($tdDay !== date('Y-m-d', $t)) {   // Tagesmittel mit Wetterschwankung
        $tdDay = date('Y-m-d', $t);
        $doy = (int)date('z', $t);
        $td = 0.6 * $td + 2.6 * (mt_rand() / mt_getrandmax() - 0.5) * 2;
        $noise = 0.85 + 0.3 * mt_rand() / mt_getrandmax();
        $tMean = 10.0 - 9.5 * cos(2 * M_PI * ($doy - 15) / 365) + $td;
        if ($t < strtotime('2025-07-01')) $dwd .= date('d.m.Y', $t) . ';' . number_format($tMean, 1, ',', '') . "\n";
    }
    $T = $tMean + 4 * sin(2 * M_PI * ($hour - 9) / 24);
    $prod = ($wd <= 5 ? 1.0 : 0.35) * ($hour >= 6 && $hour < 22 ? 1.0 : 0.6);
    $prodSum[$mk] = ($prodSum[$mk] ?? 0) + $prod;
    $dlH = ($y === 2026 && $m <= 11) ? $dl26[$m - 1] / (date('t', $t) * 24) : 600 * $prod;
    $maH = 480 * $prod * (0.95 + 0.1 * mt_rand() / mt_getrandmax()) * ($y === 2026 ? 1.03 : 1.0);
    $pkH = (120 + 20 * max(0, $T - 10) * (0.75 + 0.25 * $prod)) * $noise * ($t >= strtotime('2026-04-01') ? 0.9 : 1.0);
    $rest = 560 + 260 * $prod;
    $tot = $dlH + $maH + $pkH + $rest;
    $val[$tr1] += 0.58 * $tot; $val[$tr2] += 0.42 * $tot; $val[$ma] += $maH; $val[$pk] += $pkH;
    $val[$rt] += 0.55 + 0.4 * $prod;
    if ($t >= strtotime('2026-12-01')) { $val[$hd] += 0.69 * $dlH; $val[$nd] += 0.31 * $dlH; $val[$hv] += 0.69 * $dlH / 0.118; $val[$nv] += 0.31 * $dlH / 0.094; }
    foreach ($val as $v => $x) if ($t >= strtotime('2026-12-01') || !in_array($v, [$hd, $nd, $hv, $nv], true)) $GLOBALS['ACLOG'][$v][] = [$t, $x];
    if ($t >= strtotime('2025-07-01')) $GLOBALS['ACLOG'][$temp][] = [$t, round($T, 2)];
    $GLOBALS['ACLOG'][$km][] = [$t, $pkH > 200];
    SetValue($temp, $T); SetValue($km, $pkH > 200);
}
foreach ($val as $v => $x) SetValue($v, $x);
foreach ($dl26 as $i => $v) $csv .= sprintf("2026-%02d;Druckluft;%d\n", $i + 1, $v);
// Produktion aus der simulierten Auslastung (t), Rohstoff = Produktion ÷ 0,93; 2025 + 2026 bis Oktober
foreach ($prodSum as $mk => $ps) {
    if ($mk > '2026-10') break;
    $pr = $ps * 2.0 * (0.98 + 0.04 * mt_rand() / mt_getrandmax());
    $csv .= sprintf("%s;Rohstoff;%s\n%s;Produktion;%s\n", $mk, number_format($pr / 0.93, 1, ',', ''), $mk, number_format($pr, 1, ',', ''));
}
file_put_contents('/tmp/symcon/werte2026.csv', $csv);
file_put_contents('/tmp/symcon/dwd_tageswerte.csv', $dwd);


$GLOBALS['AC'][$hd]=$GLOBALS['AC'][$nd]=$GLOBALS['AC'][$hv]=$GLOBALS['AC'][$nv]=true;
$m = new T(1);
$m->Create();
$m->SetProp('SEUs', json_encode([
 ['Name' => 'Druckluft HD', 'Group' => 'Druckluft', 'Text' => ''],
 ['Name' => 'Druckluft ND', 'Group' => 'Druckluft', 'Text' => ''],
 ['Name' => 'Maschinen', 'Group' => '', 'Text' => ''],
 ['Name' => 'Prozesskälte', 'Group' => '', 'Text' => 'Der Anteil von Strom für die Kälteerzeugung ist in den letzten Jahren durch Optimierungen stetig gesunken. Die monatliche Erfassung bildet die Grundlage der Bewertung.']]));
$m->SetProp('Meters', json_encode([
 ['Assign' => 'Gesamtstrom', 'Variable' => $tr1, 'Factor' => 1, 'Label' => 'Trafo 1'],
 ['Assign' => 'Gesamtstrom', 'Variable' => $tr2, 'Factor' => 1, 'Label' => 'Trafo 2'],
 ['Assign' => 'Maschinen', 'Variable' => $ma, 'Factor' => 1, 'Label' => 'UV Maschinen'],
 ['Assign' => 'Prozesskälte', 'Variable' => $pk, 'Factor' => 1, 'Label' => 'Kaltwassersätze'],
 ['Assign' => 'Druckluft HD', 'Kind' => 0, 'Variable' => $hd, 'Factor' => 1, 'Label' => 'SAM HD Gesamtarbeit'],
 ['Assign' => 'Druckluft ND', 'Kind' => 0, 'Variable' => $nd, 'Factor' => 1, 'Label' => 'SAM ND Gesamtarbeit'],
 ['Assign' => 'Druckluft HD', 'Kind' => 1, 'Variable' => $hv, 'Factor' => 1, 'Label' => 'SAM HD Liefervolumen'],
 ['Assign' => 'Druckluft ND', 'Kind' => 1, 'Variable' => $nv, 'Factor' => 1, 'Label' => 'SAM ND Liefervolumen']]));
$m->SetProp('Drivers', json_encode([
 ['Name' => 'Außentemperatur', 'Kind' => 0, 'Variable' => $temp, 'Factor' => 1, 'Base' => 12, 'Unit' => ''],
 ['Name' => 'Außentemperatur Mittel', 'Kind' => 4, 'Variable' => $temp, 'Factor' => 1, 'Base' => 0, 'Unit' => '°C'],
 ['Name' => 'Laufzeit Kompressoren', 'Kind' => 2, 'Variable' => $rt, 'Factor' => 1, 'Base' => 0, 'Unit' => 'h'],
 ['Name' => 'Betrieb Kältemaschine KM1', 'Kind' => 3, 'Variable' => $km, 'Factor' => 1, 'Base' => 0, 'Unit' => '']], JSON_UNESCAPED_UNICODE));
$m->SetProp('Baselines', json_encode([
 ['Target' => 'Druckluft', 'From' => '2025-01', 'To' => '2025-12', 'D1' => 'Laufzeit Kompressoren', 'D2' => 'Produktion', 'D3' => '', 'Model' => 0, 'ValidFrom' => '', 'Note' => 'Energiebericht 2025'],
 ['Target' => 'Maschinen', 'From' => '2025-01', 'To' => '2025-12', 'D1' => 'Produktion', 'D2' => '', 'D3' => '', 'Model' => 0, 'ValidFrom' => '', 'Note' => ''],
 ['Target' => 'Prozesskälte', 'From' => '2025-01', 'To' => '2025-12', 'D1' => 'Außentemperatur', 'D2' => '', 'D3' => '', 'Model' => 0, 'ValidFrom' => '', 'Note' => '']], JSON_UNESCAPED_UNICODE));
$m->ApplyChanges();
echo $m->ImportCSV(__DIR__ . '/../Vorlage/Altdaten_Druckluft_2020-2025.csv'), "\n";
echo $m->ImportCSV('/tmp/symcon/werte2026.csv'), "\n";
echo $m->ImportCSV('/tmp/symcon/dwd_tageswerte.csv'), "\n";
echo $m->LoadArchive('2025-01', '2026-12'), "\n";
echo $m->SetMonthValue('11/2026', 'Rohstoff', 1201.5), "\n";
// Live-Betrieb
for ($i = 0; $i < 60; $i++) {
    $GLOBALS['SIMTIME'] += 60;
    foreach ([$tr1 => 0.58, $tr2 => 0.42] as $v => $f) SetValue($v, GetValue($v) + $f * 1800 / 60);
    SetValue($ma, GetValue($ma) + 480 / 60); SetValue($rt, GetValue($rt) + 0.95 / 60); SetValue($temp, 3.5 + $i / 30); SetValue($pk, GetValue($pk) + 140 / 60); SetValue($hd, GetValue($hd) + 400/60); SetValue($nd, GetValue($nd) + 180/60); SetValue($hv, GetValue($hv) + 3400/60); SetValue($nv, GetValue($nv) + 1900/60);
    $m->Run2();
}
$b = json_decode($m->ReadProp('Baselines'), true);
$b[] = ['Target' => 'Prozesskälte', 'From' => '2025-10', 'To' => '2026-09', 'D1' => 'Außentemperatur', 'D2' => '', 'D3' => '', 'Model' => 0, 'ValidFrom' => '2026-10', 'Note' => 'Test: neue Kälteanlage KM2'];
if (!empty($argv[2])) { $m->SetProp('Baselines', json_encode($b, JSON_UNESCAPED_UNICODE)); $m->ApplyChanges(); }
$m->Render();
$html = GetValue(IPS_GetObjectIDByIdent('Report', 1));
file_put_contents(__DIR__ . '/demo.html', '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
echo 'HTML ', strlen($html), " Bytes\n";
echo GetValue(IPS_GetObjectIDByIdent('Status', 1)), "\n";
foreach ($GLOBALS['VARS'] as $id => $v) if ($v['parent'] === 1) printf("  %-14s %-45s %s\n", $v['ident'], $v['name'], is_string($v['value']) ? mb_substr($v['value'], 0, 30) : $v['value']);
echo $m->Export(), "\n";
file_put_contents(__DIR__ . '/form_test.json', $m->GetConfigurationForm());
