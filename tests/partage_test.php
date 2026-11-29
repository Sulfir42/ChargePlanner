<?php
/* Partage avec une borne en pause faute de budget (cas du 29/11/2026) :
 * Tesla (WB2) charge à 32 A, E208 (WB1) en Normal en pause, priorisation désactivée.
 *   php tests/partage_test.php */
date_default_timezone_set('Europe/Paris');
require_once __DIR__ . '/../core/class/ChargePlannerRegulator.class.php';

class IO implements ChargePlannerRegulatorIO {
    public $t = 1764400000; public $v = array(); public $ops = array();
    public function read($k) { return $this->v[$k] ?? ''; }
    public function statusTs($b) { return $this->t - 5; }
    public function slider($b, $a) { $this->ops[] = "WB$b=$a"; }
    public function toggle($b) { $this->ops[] = "toggle WB$b"; }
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
$fail = 0;
function check($l, $c, $d = '') { global $fail; echo ($c ? '  OK   ' : '  FAIL ') . $l . ($d !== '' ? "  [$d]" : '') . "\n"; if (!$c) { $fail++; } }

function situation($maison, $prio = 'Désactivée') {
    $io = new IO(); $st = new St();
    $st->d = array('v4_init' => 1, 'wb1_cible' => 0, 'wb1_slider' => 32, 'wb1_mode_prec' => 'Normal', 'wb1_toggle_ts' => $io->t - 3600,
        'wb2_cible' => 32, 'wb2_slider' => 32, 'wb2_mode_prec' => 'Normal', 'wb2_action_amp_ts' => $io->t - 600, 'wb2_demarrage_ts' => $io->t - 3600);
    $io->v = array('conso_maison' => $maison + 7300, 'conso_edf' => $maison + 7300, 'prod_solaire' => 0, 'soc_batterie' => 20, 'p_batterie' => 0,
        'prod_pv' => 0, 'priorite' => $prio,
        'wb1_status' => 182, 'wb1_pince' => 5, 'wb1_mode' => 'Normal',
        'wb2_status' => 194, 'wb2_pince' => 7300, 'wb2_mode' => 'Normal');
    return array($io, $st);
}

echo "Budget suffisant pour deux (maison 3 kW)\n";
list($io, $st) = situation(3000);
$ref = ChargePlannerRegulator::run($io, $st, array('PARTAGE_PAUSE' => 0));
check('Scénario d\'origine : la E208 reste en pause', $ref['wb1_cible'] == 0, $ref['raison']);
list($io, $st) = situation(3000);
$out = ChargePlannerRegulator::run($io, $st, array());
check('Plugin : les deux bornes partagent', $out['wb1_cible'] >= 6 && $out['wb2_cible'] >= 6 && $out['wb2_cible'] < 32, $out['wb1_cible'] . ' A / ' . $out['wb2_cible'] . ' A');
check('Tesla baissée puis E208 relancée', in_array('WB2=' . $out['wb2_cible'], $io->ops) && in_array('toggle WB1', $io->ops), implode(', ', $io->ops));

echo "Budget trop faible pour deux (compteur limité, 12 A disponibles)\n";
list($io, $st) = situation(3000);
$st->d['wb2_cible'] = 10; $st->d['wb2_slider'] = 10;
$io->v['wb2_pince'] = 2300; $io->v['conso_maison'] = 5300; $io->v['conso_edf'] = 5300;
$out = ChargePlannerRegulator::run($io, $st, array('P_COMPTEUR_MAX' => 6300, 'P_MAISON_MAX' => 6300));
check('La Tesla n\'est pas coupée pour relancer la E208', $out['wb2_cible'] >= 6 && !in_array('toggle WB2', $io->ops), $out['wb1_cible'] . ' A / ' . $out['wb2_cible'] . ' A ' . implode(', ', $io->ops));

echo "Priorité WB2 choisie\n";
list($io, $st) = situation(3000, 'WB2');
$out = ChargePlannerRegulator::run($io, $st, array());
check('La priorité est respectée : la E208 attend', $out['wb2_cible'] == 32 && !in_array('toggle WB1', $io->ops), $out['wb1_cible'] . ' A / ' . $out['wb2_cible'] . ' A');

echo "\n" . ($fail === 0 ? 'Tous les tests passent.' : "$fail échec(s).") . "\n";
exit($fail === 0 ? 0 : 1);
