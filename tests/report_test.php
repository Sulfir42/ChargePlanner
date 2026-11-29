<?php
/* Comptage d'énergie, bilan hebdomadaire, Wallbox muette, jour/nuit :
 *   php tests/report_test.php */
date_default_timezone_set('Europe/Paris');
$GLOBALS['CONFIG'] = array(); $GLOBALS['CMDS'] = array(); $GLOBALS['LOG'] = array(); $GLOBALS['SENT'] = array();
function __($s, $f = '') { return $s; }
class log { public static function add($p, $l, $m) { $GLOBALS['LOG'][] = "[$l] $m"; } }
class config {
    public static function byKey($k, $p = 'core', $d = '') { return array_key_exists($k, $GLOBALS['CONFIG']) ? $GLOBALS['CONFIG'][$k] : $d; }
    public static function save($k, $v, $p = 'core') { $GLOBALS['CONFIG'][$k] = $v; }
}
class cmd {
    public $human; public $type = 'info'; public $value; public $date;
    public static function byId($id) { return null; }
    public static function byString($s) { foreach ($GLOBALS['CMDS'] as $c) { if ($c->human === $s) { return $c; } } throw new Exception('?'); }
    public function getType() { return $this->type; }
    public function execCmd($o = array()) { if ($this->type === 'action') { $GLOBALS['SENT'][] = $o['message']; return; } return $this->value; }
    public function getCollectDate() { return $this->date; }
    public function setCache($k, $v = null) {}
}
class eqLogic {
    public $cache = array(); public $infos = array(); public $name = ''; public $borne = 1; public $type = 'vehicule';
    public static function byType($t, $e = false) { return $GLOBALS['EQS']; }
    public function getCache($k, $d = '') { return array_key_exists($k, $this->cache) ? $this->cache[$k] : $d; }
    public function setCache($k, $v) { $this->cache[$k] = $v; }
    public function checkAndUpdateCmd($k, $v) { $this->infos[$k] = $v; }
}
class scenario { public static function removeData($k) {} public static function getData($k) { return ''; } }
class system {}
require_once __DIR__ . '/../core/class/ChargePlanner.class.php';
class Car extends eqLogic { public function getPlannerType() { return $this->type; } public function currentBorne() { return $this->borne; } public function getName() { return $this->name; } }

$fail = 0;
function check($l, $c, $d = '') { global $fail; echo ($c ? '  OK   ' : '  FAIL ') . $l . ($d !== '' ? "  [$d]" : '') . "\n"; if (!$c) { $fail++; } }
function mk($h, $v, $type = 'info') { $c = new cmd(); $c->human = $h; $c->value = $v; $c->type = $type; $GLOBALS['CMDS'][] = $c; return $c; }

$p1 = mk('#p1#', 7000); $p2 = mk('#p2#', 0); $edf = mk('#edf#', 9000); mk('#tel#', '', 'action');
$GLOBALS['CONFIG'] = array('borne1_pince' => '#p1#', 'borne2_pince' => '#p2#', 'conso_edf' => '#edf#', 'notify_cmd' => '#tel#',
    'offpeak_day_3' => 1, 'offpeak_day_6' => 1, 'offpeak_day_7' => 1, 'offpeak_holidays' => 1);
$e208 = new Car(); $e208->name = 'E208'; $e208->borne = 1;
$tesla = new Car(); $tesla->name = 'Tesla Y'; $tesla->borne = 2;
$GLOBALS['EQS'] = array($e208, $tesla);
$pil = new eqLogic();
$cal = ChargePlanner::buildCalendar();

echo "Comptage\n";
$t = strtotime('2026-11-29 20:00');                 // dimanche (jour creux)
ChargePlannerReport::account($pil, $t, $cal);
for ($i = 1; $i <= 60; $i++) { ChargePlannerReport::account($pil, $t + 60 * $i, $cal); }
$d = $pil->getCache('energy_report');
check('1 h à 7 kW en jour creux, tout du réseau : 7 kWh', abs($d['cars']['E208']['offpeak'] - 7) < 0.01, json_encode($d['cars']));
$edf->value = 3000;                                 // 4 kW de solaire pour la voiture
$t2 = strtotime('2026-12-01 12:00');                // mardi (jour plein)
$pil->cache['energy_report']['last'] = $t2;
for ($i = 1; $i <= 60; $i++) { ChargePlannerReport::account($pil, $t2 + 60 * $i, $cal); }
$d = $pil->getCache('energy_report');
check('Mardi : 4 kWh solaire, 3 kWh heures pleines', abs($d['cars']['E208']['solar'] - 4) < 0.01 && abs($d['cars']['E208']['full'] - 3) < 0.01, json_encode($d['cars']['E208']));
$billData = $d;
$p1->value = 0; $p2->value = 50;                    // veille de la borne 2 : ignorée
ChargePlannerReport::account($pil, $t2 + 3660, $cal);
check('Veille d\'une borne non comptée', !isset($pil->getCache('energy_report')['cars']['Tesla Y']));
$pil->cache['energy_report']['last'] = $t2 + 3660 - 3600;
$before = $pil->getCache('energy_report')['cars']['E208'];
ChargePlannerReport::account($pil, $t2 + 3660, $cal);
check('Trou de plus de 10 min : rien compté', $pil->getCache('energy_report')['cars']['E208'] == $before);

echo "Bilan\n";
$txt = ChargePlannerReport::text($billData, strtotime('2026-12-06 20:00'));
check('Coût : 7 × 0,17 + 3 × 0,21 = 1,82 €', strpos($txt, '1,82 €') !== false, $txt);
check('Économie vs heures pleines : 14 × 0,21 − 1,82 = 1,12 €', strpos($txt, '1,12 €') !== false);
ChargePlannerReport::weekly($pil, strtotime('2026-12-06 19:00'));
check('Pas avant dimanche 20h', count($GLOBALS['SENT']) === 0);
ChargePlannerReport::weekly($pil, strtotime('2026-12-06 20:01'));
check('Dimanche 20h : bilan envoyé et compteurs remis à zéro', count($GLOBALS['SENT']) === 1 && empty($pil->getCache('energy_report')['cars']));
ChargePlannerReport::weekly($pil, strtotime('2026-12-06 20:10'));
check('Une fois par semaine', count($GLOBALS['SENT']) === 1);

echo "Wallbox muette\n";
$st = mk('#st1#', 194); $st->date = date('Y-m-d H:i:s', time() - 3600);
$GLOBALS['CONFIG']['borne1_status'] = '#st1#';
$GLOBALS['CONFIG']['fonctionnement'] = 'actif';
$GLOBALS['SENT'] = array();
ChargePlannerReport::staleCheck($pil, time());
check('Pas de nouvelles depuis 60 min : alerte', count($GLOBALS['SENT']) === 1 && strpos($GLOBALS['SENT'][0], 'ne donne plus de nouvelles') !== false, $GLOBALS['SENT'][0] ?? '');
ChargePlannerReport::staleCheck($pil, time());
check('Une seule alerte', count($GLOBALS['SENT']) === 1);
$st->date = date('Y-m-d H:i:s');
ChargePlannerReport::staleCheck($pil, time());
check('Retour : message', count($GLOBALS['SENT']) === 2 && strpos($GLOBALS['SENT'][1], 'répond de nouveau') !== false);
$GLOBALS['CONFIG']['fonctionnement'] = 'observation';
$st->date = date('Y-m-d H:i:s', time() - 7200);
ChargePlannerReport::staleCheck($pil, time());
check('En observation : pas d\'alerte', count($GLOBALS['SENT']) === 2);

echo "Jour / nuit\n";
check('29/11 à 12h : jour', ChargePlannerReport::isDaylight(strtotime('2026-11-29 12:00')));
check('29/11 à 19h : nuit', !ChargePlannerReport::isDaylight(strtotime('2026-11-29 19:00')));

echo "\n" . ($fail === 0 ? 'Tous les tests passent.' : "$fail échec(s).") . "\n";
exit($fail === 0 ? 0 : 1);
