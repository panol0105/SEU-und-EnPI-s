<?php
// Minimale IP-Symcon-Stubs für Offline-Tests
define('KR_READY', 10103);
$GLOBALS['VARS'] = [];
$GLOBALS['NEXTID'] = 10000;
$GLOBALS['SIMTIME'] = time();
$GLOBALS['LOG'] = [];

function _newVar($type, $parent = 0, $ident = '', $name = '') {
    $id = $GLOBALS['NEXTID']++;
    $GLOBALS['VARS'][$id] = ['value' => [false, 0, 0.0, ''][$type], 'type' => $type, 'parent' => $parent,
        'ident' => $ident, 'name' => $name, 'updated' => $GLOBALS['SIMTIME'], 'profile' => ''];
    return $id;
}
function IPS_VariableExists($id) { return isset($GLOBALS['VARS'][$id]); }
function GetValue($id) { return $GLOBALS['VARS'][$id]['value']; }
function SetValue($id, $v) {
    $t = $GLOBALS['VARS'][$id]['type'];
    $GLOBALS['VARS'][$id]['value'] = $t === 0 ? (bool)$v : ($t === 1 ? (int)$v : ($t === 2 ? (float)$v : (string)$v));
    $GLOBALS['VARS'][$id]['updated'] = $GLOBALS['SIMTIME'];
    return true;
}
function IPS_GetVariable($id) { $v = $GLOBALS['VARS'][$id]; return ['VariableType' => $v['type'], 'VariableUpdated' => $v['updated'], 'VariableChanged' => $v['updated']]; }
function IPS_GetObjectIDByIdent($ident, $parent) {
    foreach ($GLOBALS['VARS'] as $id => $v) if ($v['parent'] === $parent && $v['ident'] === $ident) return $id;
    trigger_error('ident not found', E_USER_WARNING); return false;
}
function IPS_SetName($id, $n) { $GLOBALS['VARS'][$id]['name'] = $n; }
function IPS_GetKernelRunlevel() { return KR_READY; }
function IPS_SemaphoreEnter($n, $t) { return true; }
function IPS_SemaphoreLeave($n) { return true; }
function IPS_LogMessage($s, $m) { $GLOBALS['LOG'][] = date('d.m. H:i', $GLOBALS['SIMTIME']) . " $s: $m"; }
function IPS_GetKernelDir() { return '/tmp/symcon/'; }
$GLOBALS['PROFILES'] = [];
function IPS_VariableProfileExists($n) { return isset($GLOBALS['PROFILES'][$n]); }
function IPS_CreateVariableProfile($n, $t) { $GLOBALS['PROFILES'][$n] = ['type' => $t]; }
function IPS_SetVariableProfileText($n, $p, $s) { $GLOBALS['PROFILES'][$n]['suffix'] = $s; }
function IPS_SetVariableProfileDigits($n, $d) { $GLOBALS['PROFILES'][$n]['digits'] = $d; }
function IPS_SetVariableProfileAssociation($n, $v, $t, $i, $c) { $GLOBALS['PROFILES'][$n]['assoc'][$v] = $t; }
function IPS_SetVariableProfileIcon($n, $i) {}

class IPSModule {
    public $InstanceID;
    private $props = []; private $attrs = []; public $timers = []; public $status = 0;
    public function __construct($id) { $this->InstanceID = $id; }
    public function Create() {}
    public function ApplyChanges() {}
    protected function RegisterPropertyString($n, $v) { $this->props[$n] = $v; }
    protected function RegisterPropertyInteger($n, $v) { $this->props[$n] = $v; }
    protected function RegisterPropertyFloat($n, $v) { $this->props[$n] = $v; }
    protected function RegisterPropertyBoolean($n, $v) { $this->props[$n] = $v; }
    protected function ReadPropertyString($n) { return (string)$this->props[$n]; }
    protected function ReadPropertyInteger($n) { return (int)$this->props[$n]; }
    protected function ReadPropertyFloat($n) { return (float)$this->props[$n]; }
    protected function ReadPropertyBoolean($n) { return (bool)$this->props[$n]; }
    public function ReadProp($n) { return $this->props[$n]; }
    public function SetProp($n, $v) { if (!array_key_exists($n, $this->props)) throw new Exception("unknown prop $n"); $this->props[$n] = $v; }
    protected function RegisterAttributeString($n, $v) { $this->attrs[$n] = $v; }
    protected function ReadAttributeString($n) { return $this->attrs[$n]; }
    protected function WriteAttributeString($n, $v) { $this->attrs[$n] = $v; }
    public function Attr($n) { return $this->attrs[$n]; }
    public function AttrSize() { $o = []; foreach ($this->attrs as $k => $v) $o[$k] = strlen($v); return $o; }
    protected function RegisterTimer($n, $i, $s) { $this->timers[$n] = $i; }
    protected function SetTimerInterval($n, $i) { $this->timers[$n] = $i; }
    private function regVar($type, $ident, $name, $profile, $pos) {
        foreach ($GLOBALS['VARS'] as $id => $v) if ($v['parent'] === $this->InstanceID && $v['ident'] === $ident) return $id;
        $id = _newVar($type, $this->InstanceID, $ident, $name); $GLOBALS['VARS'][$id]['profile'] = $profile; return $id;
    }
    protected function RegisterVariableString($i, $n, $p = '', $pos = 0) { return $this->regVar(3, $i, $n, $p, $pos); }
    protected function RegisterVariableBoolean($i, $n, $p = '', $pos = 0) { return $this->regVar(0, $i, $n, $p, $pos); }
    protected function RegisterVariableInteger($i, $n, $p = '', $pos = 0) { return $this->regVar(1, $i, $n, $p, $pos); }
    protected function RegisterVariableFloat($i, $n, $p = '', $pos = 0) { return $this->regVar(2, $i, $n, $p, $pos); }
    protected function UnregisterVariable($i) { $id = @IPS_GetObjectIDByIdent($i, $this->InstanceID); if ($id) unset($GLOBALS['VARS'][$id]); }
    protected function GetIDForIdent($i) { return IPS_GetObjectIDByIdent($i, $this->InstanceID); }
    protected function SetValue($i, $v) { return SetValue($this->GetIDForIdent($i), $v); }
    protected function SetStatus($s) { $this->status = $s; }
    protected function SendDebug($a, $b, $c) { }
}

function IPS_GetInstanceListByModuleID($g) { return ['{43192F0B-135B-4CE7-A0A7-1475603F3060}' === $g ? 99999 : 0]; }
$GLOBALS['AC'] = [];
function AC_GetLoggingStatus($a, $v) { return !empty($GLOBALS['AC'][$v]); }
function AC_SetLoggingStatus($a, $v, $s) { $GLOBALS['AC'][$v] = $s; }
function AC_SetAggregationType($a, $v, $t) {}
function IPS_ApplyChanges($id) {}
function IPS_GetChildrenIDs($p) { $o = []; foreach ($GLOBALS['VARS'] as $id => $v) if ($v['parent'] === $p) $o[] = $id; return $o; }
function IPS_GetObject($id) { return ['ObjectIdent' => $GLOBALS['VARS'][$id]['ident'], 'ObjectName' => $GLOBALS['VARS'][$id]['name']]; }
function IPS_GetName($id) { return $GLOBALS['VARS'][$id]['name']; }
function IPS_InstanceExists($id) { return false; }
$GLOBALS['ACLOG'] = [];
function AC_GetLoggedValues($a, $v, $s, $e, $limit) {
    $o = [];
    foreach (array_reverse($GLOBALS['ACLOG'][$v] ?? []) as [$t, $val]) if ($t >= $s && $t <= $e) { $o[] = ['TimeStamp' => $t, 'Value' => $val]; if ($limit && count($o) >= $limit) break; }
    return $o;
}
// Tagesmittel (Stufe 1) aus den simulierten Archivwerten
function AC_GetAggregatedValues($a, $v, $level, $s, $e, $limit) {
    $days = [];
    foreach ($GLOBALS['ACLOG'][$v] ?? [] as [$t, $val]) {
        if ($t < $s || $t > $e) continue;
        $d = strtotime(date('Y-m-d', $t));
        $days[$d][] = (float)$val;
    }
    $o = [];
    foreach ($days as $d => $vals) {
        $o[] = ['TimeStamp' => $d, 'Avg' => array_sum($vals) / count($vals), 'Min' => min($vals), 'Max' => max($vals), 'Duration' => min(86400, count($vals) * 3600)];
    }
    return array_reverse($o);
}
