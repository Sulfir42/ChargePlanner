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
    public $onExec = null;
    public function execCmd($o = array()) {
        if ($this->type === 'action') {
            if (isset($o['message'])) { $GLOBALS['SENT'][] = $o['message']; $GLOBALS['ANSWERS'] = $o['answer'] ?? null; }
            if ($this->onExec) { ($this->onExec)(); }
            return;
        }
        return $this->value;
    }
    public function getCollectDate() { return $this->date; }
    public function setCache($k, $v = null) {}
}
class eqLogic {
    public $cache = array(); public $infos = array(); public $name = ''; public $borne = 1; public $type = 'vehicule';
    public static function byType($t, $e = false) { return $GLOBALS['EQS']; }
    public static function byLogicalId($id, $t) { return $GLOBALS['BORNE_EQS'][$id] ?? null; }
    public $mode = 'Eco';
    public function cmdValue($k, $d = '') { return $k === 'mode' ? $this->mode : $d; }
    public function getCache($k, $d = '') { return array_key_exists($k, $this->cache) ? $this->cache[$k] : $d; }
    public function setCache($k, $v) { $this->cache[$k] = $v; }
    public function checkAndUpdateCmd($k, $v) { $this->infos[$k] = $v; }
}
class scenario { public static $data = array(); public static function removeData($k) { unset(self::$data[$k]); } public static function getData($k) { return self::$data[$k] ?? ''; } }
class system { public static function php($c) {} }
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

echo "Borne verrouillée avec une voiture branchée\n";
$GLOBALS['CONFIG']['fonctionnement'] = 'actif';
$GLOBALS['CONFIG']['borne1_name'] = 'Wallbox 01';
$st->date = date('Y-m-d H:i:s');
$lock = mk('#lock1#', 1); $toggle = mk('#tog1#', null, 'action');
$toggle->onExec = function () use ($lock) { $lock->value = $lock->value ? 0 : 1; };
$GLOBALS['CONFIG']['borne1_lock'] = '#lock1#'; $GLOBALS['CONFIG']['borne1_lock_toggle'] = '#tog1#';
$GLOBALS['SENT'] = array();
$t0 = strtotime('2026-12-05 17:30');
$st->value = 210;
ChargePlannerReport::lockCheck($pil, $t0);
ChargePlannerReport::lockCheck($pil, $t0 + 240);
check('Moins de 5 min : pas de message', count($GLOBALS['SENT']) === 0);
ChargePlannerReport::lockCheck($pil, $t0 + 300);
check('5 min : question envoyée', count($GLOBALS['SENT']) === 1 && strpos($GLOBALS['SENT'][0], 'Wallbox 01 est verrouillée') !== false, $GLOBALS['SENT'][0] ?? '');
check('Choix : déverrouiller / laisser', $GLOBALS['ANSWERS'] === array('Déverrouiller Wallbox 01', 'Laisser verrouillée'), json_encode($GLOBALS['ANSWERS'], JSON_UNESCAPED_UNICODE));
ChargePlannerReport::lockCheck($pil, $t0 + 900);
check('Une seule fois par branchement', count($GLOBALS['SENT']) === 1);
scenario::$data['chargeplanner_reponse'] = 'Déverrouiller Wallbox 01';
ChargePlanner::$unlockWait = 0;
ChargePlanner::handleAnswers($t0 + 910);
check('Réponse : borne déverrouillée', $lock->value === 0 && strpos(end($GLOBALS['SENT']), 'déverrouillée, la charge peut démarrer') !== false, end($GLOBALS['SENT']));
scenario::$data['chargeplanner_reponse'] = 'Déverrouiller Wallbox 01';
ChargePlanner::handleAnswers($t0 + 920);
check('Déjà déverrouillée : pas de bascule (sinon elle se reverrouillerait)', $lock->value === 0 && strpos(end($GLOBALS['SENT']), 'déjà déverrouillée') !== false, end($GLOBALS['SENT']));
$st->value = 194; ChargePlannerReport::lockCheck($pil, $t0 + 1000);
$st->value = 210; $GLOBALS['SENT'] = array();
ChargePlannerReport::lockCheck($pil, $t0 + 2000); ChargePlannerReport::lockCheck($pil, $t0 + 2400);
check('Nouveau branchement : nouvelle question', count($GLOBALS['SENT']) === 1);
echo "Session en pause sur une borne verrouillée\n";
$b1 = new eqLogic(); $GLOBALS['BORNE_EQS'] = array('borne1' => $b1);
$st->value = 194; ChargePlannerReport::lockCheck($pil, $t0 + 2500);
$lock->value = 1; $st->value = 182; $b1->mode = 'Eco'; $GLOBALS['SENT'] = array();
ChargePlannerReport::lockCheck($pil, $t0 + 2600); ChargePlannerReport::lockCheck($pil, $t0 + 3000);
check('En pause, verrouillée, borne en Eco : pas d\'alerte (pause normale)', count($GLOBALS['SENT']) === 0);
check('lockedNotCharging vrai', ChargePlannerReport::lockedNotCharging(1));
$b1->mode = 'Normal';
ChargePlannerReport::lockCheck($pil, $t0 + 3100); ChargePlannerReport::lockCheck($pil, $t0 + 3400);
check('En pause, verrouillée, borne en Normal (boost) : question après 5 min', count($GLOBALS['SENT']) === 1 && strpos($GLOBALS['SENT'][0], 'ne peut pas reprendre') !== false, $GLOBALS['SENT'][0] ?? '');
$lock->value = 0;
check('Déverrouillée : plus bloquée', !ChargePlannerReport::lockedNotCharging(1));
$lock->value = 1; $st->value = 194;
check('Verrouillée mais en charge (armée) : pas bloquée', !ChargePlannerReport::lockedNotCharging(1));
$lock->value = 0; $b1->mode = 'Eco';

$st->value = 209; $GLOBALS['SENT'] = array();
ChargePlannerReport::lockCheck($pil, $t0 + 3000); ChargePlannerReport::lockCheck($pil, $t0 + 4000);
check('Verrouillée sans voiture : rien', count($GLOBALS['SENT']) === 0);

echo "Jour / nuit\n";
check('29/11 à 12h : jour', ChargePlannerReport::isDaylight(strtotime('2026-11-29 12:00')));
check('29/11 à 19h : nuit', !ChargePlannerReport::isDaylight(strtotime('2026-11-29 19:00')));

echo "\n" . ($fail === 0 ? 'Tous les tests passent.' : "$fail échec(s).") . "\n";
exit($fail === 0 ? 0 : 1);
