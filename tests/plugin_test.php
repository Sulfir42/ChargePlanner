<?php
/*
 * Test d'intégration de la classe Jeedom avec un faux noyau minimal :
 *   php tests/plugin_test.php
 * Vérifie la prise et la remise de main sur le mode des bornes, le boost,
 * le mode simulation et la reprise en main manuelle.
 */
date_default_timezone_set('Europe/Paris');

$GLOBALS['NOW'] = strtotime('2026-11-10 21:00'); // mardi soir
$GLOBALS['CONFIG'] = array();
$GLOBALS['CMDS'] = array();
$GLOBALS['LOG'] = array();

function __($s, $f = '') { return $s; }

class log {
    public static function add($plugin, $level, $msg) { $GLOBALS['LOG'][] = "[$level] $msg"; }
}
class config {
    public static function byKey($key, $plugin = 'core', $default = '') {
        if (!array_key_exists($key, $GLOBALS['CONFIG'])) { return $default; }
        $v = $GLOBALS['CONFIG'][$key];
        // Comme Jeedom : une valeur JSON est rendue décodée.
        if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) { $d = json_decode($v, true); if (is_array($d)) { return $d; } }
        return $v;
    }
    public static function save($key, $value, $plugin = 'core') { $GLOBALS['CONFIG'][$key] = $value; }
}
class cmd {
    public $id; public $type = 'info'; public $subType = 'string'; public $value = ''; public $date = '';
    public $onExec = null; public $logicalId = ''; public $eqLogic = null; public $configuration = array();
    public static function byId($id) { return $GLOBALS['CMDS'][$id] ?? null; }
    public static function byString($s) {
        foreach ($GLOBALS['CMDS'] as $c) { if ($c->human === $s) return $c; }
        throw new Exception('not found');
    }
    public $human = '';
    public function getType() { return $this->type; }
    public function setType($t) { $this->type = $t; }
    public function setSubType($t) { $this->subType = $t; }
    public function execCmd($o = array()) {
        if ($this->type === 'action') { $f = $this->onExec; if ($f) { $f(); } $GLOBALS['LOG'][] = 'EXEC ' . $this->human; return; }
        return $this->value;
    }
    public $vdate = null;
    public function getCollectDate() { return $this->date; }
    public function getValueDate() { return $this->vdate ?? $this->date; }
    public function setLogicalId($l) { $this->logicalId = $l; }
    public function getLogicalId() { return $this->logicalId; }
    public function setEqLogic_id($id) {}
    public function setName($n) {}
    public function setIsVisible($v) {}
    public function setIsHistorized($v) {}
    public function setOrder($v) {}
    public function setUnite($v) {}
    public function setConfiguration($k, $v) { $this->configuration[$k] = $v; }
    public function save() {}
    public function getEqLogic() { return $this->eqLogic; }
    public $cache = array(); public $lastOptions = null;
    public function setCache($k, $v = null) { $this->cache[$k] = $v; }
}
class scenario {
    public static $data = array();
    public static function getData($k) { return self::$data[$k] ?? ''; }
    public static function removeData($k) { unset(self::$data[$k]); }
}
class eqLogic {
    public $conf = array(); public $cache = array(); public $cmds = array(); public $infos = array();
    public static function byType($t, $onlyEnable = false) { return $GLOBALS['EQ']; }
    public static function byLogicalId($id, $type) { return $GLOBALS['BYLOGICAL'][$id] ?? null; }
    public function getName() { return 'eq'; }
    public function getIsEnable() { return 1; }
    public function getConfiguration($k, $d = '') { return array_key_exists($k, $this->conf) ? $this->conf[$k] : $d; }
    public function setConfiguration($k, $v) { $this->conf[$k] = $v; }
    public function getCache($k, $d = '') { return array_key_exists($k, $this->cache) ? $this->cache[$k] : $d; }
    public function setCache($k, $v) { $this->cache[$k] = $v; }
    public function getCmd($t, $logicalId) {
        if (!isset($this->cmds[$logicalId])) return null;
        return $this->cmds[$logicalId];
    }
    public function checkAndUpdateCmd($logicalId, $value) {
        $this->infos[$logicalId] = $value;
        if (isset($this->cmds[$logicalId])) $this->cmds[$logicalId]->value = $value;
    }
    public function getHumanName() { return '[Garage][E208]'; }
    public function getId() { return 1; }
    public function save($direct = false) {}
}

require_once __DIR__ . '/../core/class/ChargePlanner.class.php';

/* ChargePlanner utilise time() : on le pilote via un namespace-less override */
// time() ne se surcharge pas : on décale la logique en injectant NOW dans les tests via une sous-classe.
class TestPlanner extends ChargePlanner {
    protected function now() { return $GLOBALS['NOW']; }
    public function at($when) { $GLOBALS['NOW'] = strtotime($when); return $this->evaluate(); }
    public function actAt($when, $action, $opt = array()) { $GLOBALS['NOW'] = strtotime($when); return $this->execute(array('action' => $action) + $opt); }
}

function mkcmd($id, $human, $type, $value = '') {
    $c = new cmd(); $c->id = $id; $c->human = $human; $c->type = $type; $c->value = $value; $c->date = '2026-11-10 20:00:00';
    $GLOBALS['CMDS'][$id] = $c; return $c;
}
// Équipement Borne 1 du plugin, qui porte le mode
$borne1 = new TestPlanner();
$borne1->conf = array('type' => 'borne', 'borne_id' => 1);
$mode = new cmd(); $mode->value = 'Eco'; $borne1->cmds['mode'] = $mode;
$GLOBALS['BYLOGICAL'] = array('borne1' => $borne1);
$status = mkcmd(13, '#[M][WB1][Statut ID]#', 'info', 182);
$energy = mkcmd(14, '#[M][WB1][Energie]#', 'info', 0);
$soc = mkcmd(20, '#[G][E208][Batterie]#', 'info', 50);

$GLOBALS['CONFIG'] = array(
    'fonctionnement' => 'actif', 'boost_time' => '00:05', 'offpeak_holidays' => 1,
    'offpeak_day_3' => 1, 'offpeak_day_6' => 1, 'offpeak_day_7' => 1,
    'borne1_name' => 'Wallbox 01',
    'borne1_status' => '#[M][WB1][Statut ID]#', 'borne1_energy' => '#[M][WB1][Energie]#',
);

$eq = new TestPlanner();
$eq->conf = array('soc_cmd' => '#[G][E208][Batterie]#', 'capacity_kwh' => 52, 'efficiency' => 90, 'power_w' => 7200,
    'margin_min' => 30, 'prefer_offpeak' => 1, 'default_borne' => 1);
$pilot = new cmd(); $pilot->value = 1; $eq->cmds['pilot'] = $pilot;
$GLOBALS['EQ'] = array($eq);

$failures = 0;
function check($label, $cond, $detail = '') {
    global $failures;
    echo ($cond ? '  OK   ' : '  FAIL ') . $label . ($detail !== '' ? '  [' . $detail . ']' : '') . "\n";
    if (!$cond) $failures++;
}

echo "Boost mardi soir pour mercredi 0h05\n";
$eq->actAt('2026-11-10 21:00', 'boost_on');
check('Boost programmé, borne toujours en Eco', $mode->value === 'Eco' && $eq->infos['boost_text'] === 'Programmé mer. 0h05', $eq->infos['boost_text']);
$eq->at('2026-11-11 00:05');
check('0h05 : borne passée en Normal', $mode->value === 'Normal', $eq->infos['reason']);
check('Le plugin détient le mode', $eq->cache['owned'] === 1 && $eq->cache['restore_mode'] === 'Eco');
$status->value = 194;
$eq->at('2026-11-11 03:00');
check('3h en charge : toujours Normal', $mode->value === 'Normal');
$status->value = 181; // voiture pleine, attend une demande
$eq->at('2026-11-11 05:00');
check('Fin détectée, attente 15 min', $mode->value === 'Normal');
$eq->at('2026-11-11 05:20');
check('Charge terminée : boost effacé, secteur maintenu (préchauffage)', $mode->value === 'Normal' && $eq->infos['boost'] === 0 && strpos($eq->infos['reason'], 'débranchement') !== false, $eq->infos['reason']);
$eq->at('2026-11-11 08:00');
check('Le matin : toujours Normal tant que branchée', $mode->value === 'Normal', $eq->infos['reason']);
$status->value = 161;
$eq->at('2026-11-11 08:30');
check('Débranchée : retour Eco', $mode->value === 'Eco' && ($eq->cache['hold_kind'] ?? '') === '', $eq->infos['reason']);

echo "Boost immédiat puis débranchement\n";
$status->value = 182;
$eq->actAt('2026-11-12 18:00', 'boost_now');
check('Boost immédiat : Normal', $mode->value === 'Normal');
$status->value = 161; // débranchée
$eq->at('2026-11-12 18:10');
check('Débranchée : retour Eco, boost effacé', $mode->value === 'Eco' && $eq->infos['boost'] === 0);

echo "Reprise en main manuelle\n";
$status->value = 182;
$eq->actAt('2026-11-12 19:00', 'boost_now');
check('Boost : Normal', $mode->value === 'Normal');
$mode->value = 'Eco'; // l'utilisateur clique sur la pastille Eco
$eq->at('2026-11-12 19:05');
check('Le plugin ne reforce pas Normal', $mode->value === 'Eco' && strpos($eq->infos['reason'], 'main') !== false, $eq->infos['reason']);
$eq->actAt('2026-11-12 19:10', 'boost_off');
check('Boost annulé : rien ne bouge', $mode->value === 'Eco' && $eq->infos['boost'] === 0);

echo "Mode Normal choisi par l'utilisateur, sans plan\n";
$mode->value = 'Normal';
$eq->at('2026-11-12 20:00');
check('Le plugin ne remet pas Eco ce qu\'il n\'a pas forcé', $mode->value === 'Normal');
$mode->value = 'Eco';

echo "Objectif dimanche 22h 100 %\n";
$eq->conf += array('obj1_enabled' => 1, 'obj1_day' => 7, 'obj1_time' => '22:00', 'obj1_target' => 100);
$soc->value = 50; $soc->date = '2026-11-15 11:00:00'; $energy->value = 0;
$eq->at('2026-11-15 12:00');
check('Midi : Eco, départ 17h15', $mode->value === 'Eco' && $eq->infos['start'] === '17h15', $eq->infos['start'] . ' / ' . $eq->infos['reason']);
$eq->at('2026-11-15 17:15');
check('17h15 : Normal', $mode->value === 'Normal', $eq->infos['reason']);
$status->value = 194; $energy->value = 10;
$eq->at('2026-11-15 18:45');
check('Estimation SOC avec 10 kWh borne : ~67 %', abs($eq->infos['soc'] - 67.3) < 0.2, (string) $eq->infos['soc']);
check('Toujours Normal (verrou)', $mode->value === 'Normal', $eq->infos['reason']);
$soc->value = 100; $soc->date = '2026-11-15 21:30:00';
$eq->at('2026-11-15 21:35');
check('100 % atteint : secteur maintenu jusqu\'à 22h30', $mode->value === 'Normal' && strpos($eq->infos['reason'], '22h30') !== false, $eq->infos['reason']);
$eq->at('2026-11-15 22:20');
check('Toujours Normal avant 22h30', $mode->value === 'Normal');
$eq->at('2026-11-15 22:31');
check('22h31, voiture pas partie : retour Eco', $mode->value === 'Eco', $eq->infos['reason']);

echo "Batterie voiture réécrite sans changer (synchro sans nouvelle donnée)\n";
$eq->cache['soc_ref_key'] = ''; $status->value = 194; $energy->value = 0;
$soc->value = 24; $soc->date = '2026-12-27 16:30:00'; $soc->vdate = '2026-12-27 16:30:00';
$eq->at('2026-12-27 16:35');
$energy->value = 3.1; $soc->date = '2026-12-27 17:20:00';   // le plugin constructeur réécrit 24 à 17h20
$eq->at('2026-12-27 17:21');
check('24 % réécrit sans changement : l\'énergie de la borne compte quand même (~29 %)', abs($eq->infos['soc'] - 29.4) < 0.3, (string) $eq->infos['soc']);
$soc->value = 31; $soc->date = $soc->vdate = '2026-12-27 17:25:00';
$eq->at('2026-12-27 17:26');
check('Nouvelle valeur constructeur : on repart d\'elle', $eq->infos['soc'] == 31, (string) $eq->infos['soc']);
$soc->vdate = null; $mode->value = 'Eco'; $status->value = 182;
$eq->cache['owned'] = 0; $eq->cache['latched'] = 0; $eq->cache['hold_kind'] = '';

echo "Actualisation de la voiture pendant la charge\n";
$wake = mkcmd(40, '#[G][E208][Actualiser]#', 'action');
$wakes = 0; $wake->onExec = function () use (&$wakes) { $wakes++; };
$eq->conf['refresh_cmd'] = '#[G][E208][Actualiser]#';
$soc->vdate = '2026-12-27 12:00:00';                       // dernière remontée de la voiture : midi
$status->value = 182; $eq->wakeCheck(strtotime('2026-12-27 17:00'));
$status->value = 194; $eq->wakeCheck(strtotime('2026-12-27 17:01'));
check('Début de charge : pas encore', $wakes === 0);
$eq->wakeCheck(strtotime('2026-12-27 17:01:50'));
check('Moins d\'1 min : pas encore', $wakes === 0);
$eq->wakeCheck(strtotime('2026-12-27 17:02'));
check('1 min après : voiture actualisée', $wakes === 1);
$eq->wakeCheck(strtotime('2026-12-27 17:20'));
check('Moins de 30 min après : rien', $wakes === 1);
$eq->wakeCheck(strtotime('2026-12-27 17:32'));
check('30 min après : nouvelle actualisation', $wakes === 2);
$soc->vdate = '2026-12-27 17:50:00';                       // la voiture remonte d'elle-même
$eq->wakeCheck(strtotime('2026-12-27 18:05'));
check('La voiture a remonté une valeur il y a 15 min : rien', $wakes === 2);
$eq->wakeCheck(strtotime('2026-12-27 18:21'));
check('30 min après sa remontée : actualisation', $wakes === 3);
$status->value = 182; $eq->wakeCheck(strtotime('2026-12-27 18:30'));
$status->value = 194; $eq->wakeCheck(strtotime('2026-12-27 18:31')); $eq->wakeCheck(strtotime('2026-12-27 18:32'));
check('Reprise après pause, dernier réveil < 30 min : rien', $wakes === 3);
$status->value = 181; $eq->wakeCheck(strtotime('2026-12-27 19:30'));
check('Charge terminée (voiture pleine) : rien', $wakes === 3);
unset($eq->conf['refresh_cmd']); $status->value = 182; $soc->vdate = null;

echo "Fonctionnement observation\n";
$GLOBALS['CONFIG']['fonctionnement'] = 'observation';
$soc->value = 40; $soc->date = '2026-11-22 10:00:00'; $status->value = 182; $energy->value = 0;
$eq->at('2026-11-22 20:00');
check('Observation : décision Normal affichée, borne inchangée', $eq->infos['decision'] === 'Normal' && $mode->value === 'Eco', $eq->infos['reason']);
check('Raison préfixée [Observation]', strpos($eq->infos['reason'], '[Observation]') === 0);
$GLOBALS['CONFIG']['fonctionnement'] = 'actif';

echo "Voiture non branchée\n";
$status->value = 161;
$eq->at('2026-11-22 20:05');
check('Non branchée : pas d\'action, message', $mode->value === 'Eco' && strpos($eq->infos['reason'], 'non branchée') !== false, $eq->infos['reason']);

echo "Départ anticipé et alerte Telegram (dimanche 29/11, objectif lundi 7h00 100 %)\n";
$notify = mkcmd(30, '#[Tel][Romain][Message]#', 'action');
$notify->onExec = null;
$sent = array();
class NotifyCmd extends cmd { public function execCmd($o = array()) { $GLOBALS['SENT'][] = $o; } }
$n = new NotifyCmd(); $n->id = 31; $n->human = '#[Tel][Romain][Msg]#'; $n->type = 'action'; $GLOBALS['CMDS'][31] = $n;
$GLOBALS['SENT'] = array();
$GLOBALS['CONFIG']['notify_cmd'] = '#[Tel][Romain][Msg]#';
$GLOBALS['CONFIG']['borne1_pince'] = '#[M][WB1][Pince]#';
$pince = mkcmd(15, '#[M][WB1][Pince]#', 'info', 0);
$decisionCmd = new cmd(); $eq->cmds['decision'] = $decisionCmd; $eq->cmds['soc'] = new cmd();
$eq->conf['obj1_day'] = 1; $eq->conf['obj1_time'] = '07:00'; $eq->conf['capacity_kwh'] = 50;
$soc->value = 44; $soc->date = '2026-11-29 12:00:00'; $status->value = 182; $energy->value = 0; $mode->value = 'Eco';
$eq->cache['latched'] = 0; $eq->cache['owned'] = 0;
$eq->at('2026-11-29 14:00');
check('14h, soleil : Eco en attendant', $mode->value === 'Eco', $eq->infos['reason']);
$eq->at('2026-11-29 17:00');
check('17h, nuit : départ anticipé', $mode->value === 'Normal' && strpos($eq->infos['reason'], 'anticipé') !== false, $eq->infos['reason']);
$status->value = 194; $pince->value = 4000; $energy->value = 1;
$eq->at('2026-11-29 17:05');
check('Pas d\'alerte avant 10 min de charge', count($GLOBALS['SENT']) === 0);
$eq->at('2026-11-29 19:15');
check('Alerte envoyée : % attendu à minuit', count($GLOBALS['SENT']) === 1 && preg_match('/environ \d+ % à lundi 0h00/u', $GLOBALS['SENT'][0]['message']), $GLOBALS['SENT'][0]['message'] ?? '');
check('Le message explique : Eco sur les 2 bornes', strpos($GLOBALS['SENT'][0]['message'], 'les 2 bornes passent en mode Eco') !== false);
$ans = $GLOBALS['SENT'][0]['answer'] ?? array();
check('Choix proposés (sans priorité)', count($ans) === 2 && in_array('Arrêter les charges à lundi 0h00', $ans) && in_array('Laisser faire', $ans), implode(' / ', $ans));
check('Réponse attendue sur la variable du plugin', $n->cache['ask::variable'] === 'chargeplanner_reponse');
check('Réponses acceptées enregistrées (sinon le noyau les ignore)', ($n->cache['ask::answer'] ?? null) === $ans);
$eq->at('2026-11-29 19:30');
check('Une seule alerte par jour creux', count($GLOBALS['SENT']) === 1);
$eq->actAt('2026-11-29 19:31', 'refresh');
check('« Recalculer » renvoie la question', count($GLOBALS['SENT']) === 2, (string) count($GLOBALS['SENT']));
array_pop($GLOBALS['SENT']);
scenario::$data['chargeplanner_reponse'] = 'Arrêter les charges à lundi 0h00';
ChargePlanner::handleAnswers(strtotime('2026-11-29 19:31'));
check('Coupure programmée de lundi 0h à mercredi', (int) $GLOBALS['CONFIG']['cut_from'] === strtotime('2026-11-30 00:00') && (int) $GLOBALS['CONFIG']['cut_until'] === strtotime('2026-12-02 00:00'));
check('Confirmation envoyée', count($GLOBALS['SENT']) === 2 && strpos($GLOBALS['SENT'][1]['message'], 'reprendront mercredi 0h00') !== false, $GLOBALS['SENT'][1]['message'] ?? '');
$eq->at('2026-11-29 21:00');
check('Estimation avant l\'arrêt publiée', preg_match('/^~\d+ % lun\. 0h00$/u', $eq->infos['estimate'] ?? ''), $eq->infos['estimate'] ?? '');
$eq->at('2026-11-29 23:50');
check('Avant minuit : toujours Normal', $mode->value === 'Normal');
$eq->at('2026-11-30 00:05');
check('Après minuit : charge coupée', $mode->value === 'Eco' && strpos($eq->infos['reason'], 'coupée') !== false, $eq->infos['reason']);
$eq->at('2026-11-30 03:00');
check('3h (le plan voudrait charger) : reste coupée', $mode->value === 'Eco', $eq->infos['reason']);
check('Pendant la coupure : départ à la reprise, plus d\'estimation', $eq->infos['start'] === 'mer. 0h00' && $eq->infos['estimate'] === '—', $eq->infos['start'] . ' / ' . $eq->infos['estimate']);
$eq->at('2026-11-30 09:00');
check('Pendant la coupure, un départ prévu après la reprise reste affiché', $eq->infos['start'] !== 'mer. 0h00' && $eq->infos['start'] !== '—', $eq->infos['start'] . ' | ' . $eq->infos['reason']);
$eq->at('2026-12-02 00:05');
check('Mercredi 0h05 : la coupure est levée', strpos($eq->infos['reason'], 'coupée') === false, $eq->infos['reason']);

echo "Rappel de branchement (objectif dimanche 22h00 100 %)\n";
$eq->conf['obj1_day'] = 7; $eq->conf['obj1_time'] = '22:00'; $eq->conf['obj1_target'] = 100;
$soc->value = 50; $soc->date = '2026-12-04 10:00:00'; $status->value = 161; $pince->value = 0; $mode->value = 'Eco';
$eq->cache['latched'] = 0; $eq->cache['owned'] = 0; $eq->cache['obj_charging'] = 0;
$GLOBALS['SENT'] = array();
$eq->at('2026-12-04 19:30');                     // vendredi, avant l'heure du rappel
check('Vendredi 19h30 : pas encore de rappel', count($GLOBALS['SENT']) === 0);
$eq->at('2026-12-04 20:05');
check('Vendredi 20h05 : rappel pour le week-end', count($GLOBALS['SENT']) === 1 && strpos($GLOBALS['SENT'][0]['message'], 'Demain est un jour creux') !== false, $GLOBALS['SENT'][0]['message'] ?? '');
$eq->at('2026-12-04 21:00');
check('Une seule fois', count($GLOBALS['SENT']) === 1);
$eq->at('2026-12-06 12:00');                     // dimanche midi, départ prévu plus tard
check('Dimanche midi : pas de rappel (départ plus tard)', count($GLOBALS['SENT']) === 1);
$eq->at('2026-12-06 17:30');                     // l'heure de départ (anticipé) est passée
check('Dimanche 17h30 : rappel « maintenant »', count($GLOBALS['SENT']) === 2 && strpos($GLOBALS['SENT'][1]['message'], 'maintenant') !== false, $GLOBALS['SENT'][1]['message'] ?? '');
$status->value = 182;
$GLOBALS['SENT'] = array();
$eq->at('2026-12-06 17:35');
check('Branchée : charge lancée, pas de rappel', $mode->value === 'Normal' && count($GLOBALS['SENT']) === 0, $eq->infos['reason']);

echo "Fin de charge\n";
$status->value = 194; $pince->value = 7000;
$eq->at('2026-12-06 18:00');
$soc->value = 100; $soc->date = '2026-12-06 21:00:00';
$eq->at('2026-12-06 21:05');
check('Objectif 100 % atteint : reste Normal et message', $mode->value === 'Normal' && count($GLOBALS['SENT']) === 1 && strpos($GLOBALS['SENT'][0]['message'], 'charge terminée') !== false && strpos($GLOBALS['SENT'][0]['message'], 'reste en Normal jusqu\'à aujourd\'hui 22h30') !== false, $GLOBALS['SENT'][0]['message'] ?? '');
$eq->at('2026-12-06 21:10');
check('Une seule notification', count($GLOBALS['SENT']) === 1);
$GLOBALS['SENT'] = array();
$soc->value = 60; $status->value = 182;
$eq->actAt('2026-12-07 10:00', 'boost_now');
$status->value = 181;
$eq->at('2026-12-07 12:00');
$eq->at('2026-12-07 12:20');
check('Boost terminé : message', count($GLOBALS['SENT']) === 1 && strpos($GLOBALS['SENT'][0]['message'], 'fin du boost') !== false && strpos($GLOBALS['SENT'][0]['message'], 'jusqu\'au débranchement') !== false, $GLOBALS['SENT'][0]['message'] ?? '');
$status->value = 161; $eq->at('2026-12-07 13:00');

echo "Objectif sous 100 % (vendredi 7h00 60 %)\n";
$eq->conf['obj1_day'] = 5; $eq->conf['obj1_time'] = '07:00'; $eq->conf['obj1_target'] = 60;
$soc->value = 40; $soc->date = '2026-12-09 18:00:00'; $status->value = 182; $pince->value = 0; $mode->value = 'Eco';
$eq->cache['latched'] = 0; $eq->cache['owned'] = 0; $eq->cache['obj_charging'] = 0;
$GLOBALS['SENT'] = array();
$eq->at('2026-12-09 20:00');                     // mercredi, jour creux : charge pour vendredi
check('Mercredi : charge pour vendredi', $mode->value === 'Normal', $eq->infos['reason']);
$status->value = 194; $pince->value = 7000;
$eq->at('2026-12-09 20:30');
$soc->value = 61; $soc->date = '2026-12-09 22:00:00'; $status->value = 181;
$eq->at('2026-12-09 22:05');
check('60 % atteint : retour Eco', $mode->value === 'Eco', $eq->infos['reason']);
check('Message : Normal de 6h30 à 7h30', count($GLOBALS['SENT']) === 1 && strpos($GLOBALS['SENT'][0]['message'], 'puis en Normal de vendredi 6h30 à 7h30') !== false, $GLOBALS['SENT'][0]['message'] ?? '');
$eq->at('2026-12-11 06:25');
check('Vendredi 6h25 : encore Eco', $mode->value === 'Eco', $eq->infos['reason']);
$eq->at('2026-12-11 06:30');
check('Vendredi 6h30 : Normal pour le préchauffage', $mode->value === 'Normal' && strpos($eq->infos['reason'], 'Préchauffage') !== false, $eq->infos['reason']);
check('Tuile : « secteur maintenu jusqu\'à 7h30 »', $eq->infos['start'] === 'secteur maintenu jusqu\'à 7h30', $eq->infos['start']);
$status->value = 161;
$eq->at('2026-12-11 06:50');
check('Débranchée pendant la fenêtre : retour Eco', $mode->value === 'Eco', $eq->infos['reason']);
$status->value = 181;
$eq->at('2026-12-11 07:31');
check('Rebranchée après 7h30 : Eco', $mode->value === 'Eco', $eq->infos['reason']);

echo "Arrêt des charges et maintien du secteur\n";
$eq->cache['hold_kind'] = 'boost'; $eq->cache['hold_until'] = -1;
$GLOBALS['CONFIG']['cut_from'] = strtotime('2026-12-12 00:00'); $GLOBALS['CONFIG']['cut_until'] = strtotime('2026-12-16 00:00');
$eq->at('2026-12-12 10:00');
check('Arrêt des charges : pas de maintien après boost', $mode->value === 'Eco', $eq->infos['reason']);
$eq->at('2026-12-18 06:40');                     // après l'arrêt, fenêtre vendredi
$GLOBALS['CONFIG']['cut_from'] = strtotime('2026-12-18 00:00'); $GLOBALS['CONFIG']['cut_until'] = strtotime('2026-12-19 00:00');
$eq->cache['hold_kind'] = ''; $eq->at('2026-12-18 06:45');
check('Arrêt des charges : la fenêtre de préchauffage reste autorisée', $mode->value === 'Normal' && strpos($eq->infos['reason'], 'Préchauffage') !== false, $eq->infos['reason']);
$GLOBALS['CONFIG']['cut_from'] = 0; $GLOBALS['CONFIG']['cut_until'] = 0;
$eq->conf['precond_hold'] = 0; $eq->at('2026-12-18 06:50');
check('Option désactivée : Eco', $mode->value === 'Eco', $eq->infos['reason']);

echo "\n" . ($failures === 0 ? 'Tous les tests passent.' : $failures . ' échec(s).') . "\n";
exit($failures === 0 ? 0 : 1);

