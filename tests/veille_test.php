<?php
/* Veille stable : deux voitures pleines en Normal, budget qui varie de ±1 A.
 *   php tests/veille_test.php */
date_default_timezone_set('Europe/Paris');
require_once __DIR__ . '/../core/class/ChargePlannerRegulator.class.php';

class IO implements ChargePlannerRegulatorIO {
    public $t; public $v; public $sliders = array();
    public function __construct() { $this->t = 1764000000; }
    public function read($k) { return $this->v[$k] ?? ''; }
    public function statusTs($b) { return $this->t - 5; }
    public function slider($b, $a) { $this->sliders[] = "WB$b=$a"; }
    public function toggle($b) {}
    public function prioOff() {}
    public function now() { return $this->t; }
    public function sleep($s) {}
    public function log($t) {}
}
class St implements ChargePlannerRegulatorState {
    public $d = array();
    public function getData($k) { return $this->d[$k] ?? ''; }
    public function setData($k, $v) { $this->d[$k] = $v; }
}

function simulate($stable) {
    $io = new IO(); $st = new St();
    $res = array();
    for ($i = 0; $i < 60; $i++) {
        $maison = 650 + (($i * 37) % 300); // 650..950 W : le reste varie de ±1 A
        $io->v = array('conso_maison' => $maison, 'conso_edf' => $maison + 60, 'prod_solaire' => 0,
            'soc_batterie' => 20, 'p_batterie' => 60, 'prod_pv' => 0, 'priorite' => 'Désactivée',
            'wb1_status' => 181, 'wb1_pince' => 5, 'wb1_mode' => 'Normal',
            'wb2_status' => 181, 'wb2_pince' => 6, 'wb2_mode' => 'Normal');
        $io->sliders = array();
        $out = ChargePlannerRegulator::run($io, $st, array('VEILLE_STABLE' => $stable));
        $res[] = array($out['wb1_cible'], $out['wb2_cible'], count($io->sliders));
        $io->t += 15;
    }
    return $res;
}

$fail = 0;
function check($l, $c, $d = '') { global $fail; echo ($c ? '  OK   ' : '  FAIL ') . $l . ($d !== '' ? "  [$d]" : '') . "\n"; if (!$c) { $fail++; } }

$ref = simulate(0);
$flips = 0; foreach ($ref as $i => $r) { if ($i > 20 && $r[0] !== $ref[$i - 1][0]) { $flips++; } }
check('Sans l\'option : le scénario alterne (comportement d\'origine)', $flips > 20, "$flips changements WB1");

$new = simulate(1);
$sent = 0; foreach (array_slice($new, 20) as $r) { $sent += $r[2]; }
$last = end($new);
check('Avec l\'option : consignes stables une fois le démarrage passé (délai de grâce)', $sent === 0, "$sent consigne(s) envoyée(s)");
check('Une borne à 32 A, l\'autre au reste (≥ 6 A)', max($last[0], $last[1]) === 32 && min($last[0], $last[1]) >= 6, json_encode($last));

echo "\n" . ($fail === 0 ? 'Tous les tests passent.' : "$fail échec(s).") . "\n";
exit($fail === 0 ? 0 : 1);
