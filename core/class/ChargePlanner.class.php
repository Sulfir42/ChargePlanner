<?php
/* This file is part of Jeedom.
 *
 * Plugin Name: ChargePlanner
 *
 * Gestionnaire de recharge (plugin privé). Trois sortes d'équipements :
 *  - Pilotage (unique) : priorisation, surplus, budget, raison ; porte la
 *    régulation des deux bornes (transposition du scénario V4, voir
 *    ChargePlannerSite / ChargePlannerRegulator) ;
 *  - Borne (x2) : mode Normal / Eco, consigne, raison ;
 *  - Voiture : objectifs de batterie, boost, borne du jour. Toutes les
 *    5 minutes, le moteur d'objectifs décide si la borne de la voiture doit
 *    passer en Normal ou rester en Eco.
 *
 * Règles de cohabitation côté voitures :
 *  - le plugin ne remet en Eco que ce qu'il a lui-même passé en Normal ;
 *  - si quelqu'un change le mode à la main pendant une charge forcée,
 *    le plugin rend la main pour ce plan et ne le reforce pas ;
 *  - en fonctionnement « observation » (par défaut), tout est calculé et
 *    affiché mais aucune commande n'est envoyée.
 */

if (!class_exists('eqLogic')) {
    require_once __DIR__ . '/../../../../core/php/core.inc.php';
}
require_once __DIR__ . '/ChargePlannerCalendar.class.php';
require_once __DIR__ . '/ChargePlannerEngine.class.php';
require_once __DIR__ . '/ChargePlannerSolar.class.php';
require_once __DIR__ . '/ChargePlannerReport.class.php';
require_once __DIR__ . '/ChargePlannerSite.class.php';

class ChargePlanner extends eqLogic {

    const BORNES = array(1, 2);
    const OBJECTIVE_SLOTS = 4;
    const DONE_WAIT = 900;          // 15 min sans demande de la voiture = charge terminée
    const BOOST_MAX = 86400;        // sécurité : un boost ne dure jamais plus de 24 h
    const BORNE_RESET_AFTER = 1800; // borne du jour remise à l'habituelle 30 min après débranchement

    /* ------------------------------------------------------------------ */
    /* Configuration globale                                               */
    /* ------------------------------------------------------------------ */

    /** Horloge, isolée pour pouvoir être figée dans les tests. */
    protected function now() {
        return time();
    }

    public static function globalConfig($key, $default = '') {
        $value = config::byKey($key, 'ChargePlanner', $default);
        return ($value === '' || $value === null) ? $default : $value;
    }

    /** « actif » : le plugin pilote réellement ; sinon « observation ». */
    public static function isActive() {
        return self::globalConfig('fonctionnement', 'observation') === 'actif';
    }

    public static function isSimulation() {
        return !self::isActive();
    }

    public static function readCmdValue($ref) {
        $r = self::readCmd($ref);
        return $r === null ? '' : $r['value'];
    }

    /** Appelé par Jeedom après l'enregistrement de la clé « fonctionnement ». */
    public static function postConfig_fonctionnement($value) {
        // Jeedom rappelle cette méthode à chaque sauvegarde de la configuration :
        // on n'agit que si le fonctionnement a réellement changé.
        $applied = config::byKey('fonctionnement_applied', 'ChargePlanner', 'observation');
        $wanted = ($value === 'actif') ? 'actif' : 'observation';
        if ($applied === $wanted) {
            return;
        }
        config::save('fonctionnement_applied', $wanted, 'ChargePlanner');
        ChargePlannerSite::switchMode($wanted === 'actif');
    }

    /** Appelé par Jeedom après l'enregistrement de la commande de déclenchement. */
    public static function postConfig_trigger_cmd($value) {
        ChargePlannerSite::setupListener();
    }

    /** Écouteur : nouvelle mesure du tableau => cycle de régulation. */
    public static function onTrigger($_option = array()) {
        ChargePlannerSite::regulate();
    }

    public function getPlannerType() {
        return (string) $this->getConfiguration('type', 'vehicule');
    }

    public function cmdValue($logicalId, $default = '') {
        $cmd = $this->getCmd(null, $logicalId);
        if (!is_object($cmd)) {
            return $default;
        }
        $value = $cmd->execCmd();
        return ($value === '' || $value === null) ? $default : $value;
    }

    public static function buildCalendar() {
        $days = array();
        for ($d = 1; $d <= 7; $d++) {
            $default = in_array($d, array(3, 6, 7), true) ? 1 : 0;
            if ((int) self::globalConfig('offpeak_day_' . $d, $default) === 1) {
                $days[] = $d;
            }
        }
        return new ChargePlannerCalendar(
            $days,
            (int) self::globalConfig('offpeak_holidays', 1) === 1,
            (string) self::globalConfig('offpeak_extra', '')
        );
    }

    public static function borneName($index) {
        return (string) self::globalConfig('borne' . $index . '_name', 'Borne ' . $index);
    }

    /** Résout une commande saisie sous forme « #[Objet][Équipement][Commande]# » ou « #1234# ». */
    public static function resolveCmd($ref) {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return null;
        }
        if (preg_match('/^#?(\d+)#?$/', $ref, $m)) {
            $cmd = cmd::byId((int) $m[1]);
            return is_object($cmd) ? $cmd : null;
        }
        try {
            $cmd = cmd::byString($ref);
            return is_object($cmd) ? $cmd : null;
        } catch (Exception $e) {
            return null;
        }
    }

    private static function readCmd($ref) {
        $cmd = self::resolveCmd($ref);
        if (!is_object($cmd) || $cmd->getType() !== 'info') {
            return null;
        }
        // valueDate : date du dernier CHANGEMENT de valeur. Certains plugins (StellantisConnect)
        // réécrivent la même valeur à chaque synchro, ce qui rafraîchit seulement collectDate.
        $valueDate = method_exists($cmd, 'getValueDate') ? $cmd->getValueDate() : '';
        return array('value' => $cmd->execCmd(), 'date' => $valueDate !== '' && $valueDate !== null ? $valueDate : $cmd->getCollectDate());
    }

    /** Statuts Wallbox où une voiture est branchée (mêmes plages que la tuile). */
    public static function statusConnected($statusId) {
        if ($statusId === null || $statusId === '' || !is_numeric($statusId)) {
            return null;
        }
        $id = (int) $statusId;
        return ($id >= 177 && $id <= 189) || ($id >= 193 && $id <= 196) || $id === 210;
    }

    /* ------------------------------------------------------------------ */
    /* Cycle Jeedom                                                        */
    /* ------------------------------------------------------------------ */

    /** Chien de garde : relance la régulation si l'écouteur s'est tu. */
    public static function cron() {
        try {
            ChargePlannerSite::ensureCoreEquipments();
            $pilotage = ChargePlannerSite::pilotageEq();
            if (is_object($pilotage) && time() - (int) $pilotage->getCache('reg_last_end', 0) > 55) {
                ChargePlannerSite::regulate(true);
            }
            self::handleAnswers(time());
            ChargePlannerReport::minute(time());
            foreach (eqLogic::byType('ChargePlanner', true) as $eqLogic) {
                if ($eqLogic->getPlannerType() === 'vehicule') {
                    $eqLogic->wakeCheck(time());
                }
            }
            if (is_object($pilotage)) {
                $pilotage->checkAndUpdateCmd('coupure', self::cutText(time()));
            }
        } catch (Throwable $e) {
            log::add('ChargePlanner', 'error', 'Cron : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        }
    }

    public static function cron5() {
        foreach (eqLogic::byType('ChargePlanner', true) as $eqLogic) {
            try {
                $eqLogic->repairCommands();
            } catch (Throwable $e) {
                log::add('ChargePlanner', 'error', $eqLogic->getHumanName() . ' : réparation des commandes impossible : ' . $e->getMessage());
            }
            if ($eqLogic->getPlannerType() !== 'vehicule') {
                continue;
            }
            try {
                $eqLogic->evaluate();
            } catch (Throwable $e) {
                log::add('ChargePlanner', 'error', $eqLogic->getHumanName() . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            }
        }
    }

    public function postInsert() {
        if ($this->getPlannerType() !== 'vehicule') {
            return;
        }
        $defaults = array(
            'capacity_kwh' => 50, 'efficiency' => 90, 'power_w' => 7200, 'margin_min' => 30,
            'prefer_offpeak' => 1, 'default_borne' => 1, 'precond_hold' => 1,
            'obj1_enabled' => 0, 'obj1_day' => 5, 'obj1_time' => '00:00', 'obj1_target' => 50,
            'obj2_enabled' => 0, 'obj2_day' => 7, 'obj2_time' => '22:00', 'obj2_target' => 100,
        );
        foreach ($defaults as $key => $value) {
            if ($this->getConfiguration($key, '') === '') {
                $this->setConfiguration($key, $value);
            }
        }
        $this->save(true);
    }

    public function postSave() {
        $this->checkAndCreateCommands();
    }

    /** Remet type / sous-type des commandes s'ils ont été abîmés (bug de la page en 0.2.1 et avant). */
    public function repairCommands() {
        foreach ($this->getCmd() as $cmd) {
            if (!in_array($cmd->getType(), array('info', 'action'), true) || !is_string($cmd->getSubType()) || $cmd->getSubType() === '') {
                log::add('ChargePlanner', 'warning', $this->getHumanName() . ' : commandes réparées');
                $this->checkAndCreateCommands();
                return true;
            }
        }
        return false;
    }

    public function checkAndCreateCommands() {
        $order = 0;
        $type = $this->getPlannerType();
        $commands = ($type !== 'vehicule') ? ChargePlannerSite::commandsFor($type) : array(
            array('decision', __('Décision', __FILE__), 'info', 'string', '', 1, 1),
            array('reason', __('Raison', __FILE__), 'info', 'string', '', 1, 0),
            array('objective', __('Prochain objectif', __FILE__), 'info', 'string', '', 1, 0),
            array('start', __('Départ prévu', __FILE__), 'info', 'string', '', 1, 0),
            array('soc', __('Batterie estimée', __FILE__), 'info', 'numeric', '%', 1, 1),
            array('estimate', __('Estimation avant arrêt', __FILE__), 'info', 'string', '', 1, 0),
            array('need', __('Énergie à charger', __FILE__), 'info', 'numeric', 'kWh', 0, 0),
            array('boost', __('Boost', __FILE__), 'info', 'binary', '', 0, 1),
            array('boost_text', __('État boost', __FILE__), 'info', 'string', '', 1, 0),
            array('borne', __('Borne du jour', __FILE__), 'info', 'string', '', 1, 0),
            array('pilot', __('Pilotage auto', __FILE__), 'info', 'binary', '', 0, 1),
            array('boost_on', __('Boost (prochain jour creux)', __FILE__), 'action', 'other', '', 1, 0),
            array('boost_now', __('Boost immédiat', __FILE__), 'action', 'other', '', 1, 0),
            array('boost_off', __('Annuler boost', __FILE__), 'action', 'other', '', 1, 0),
            array('pilot_on', __('Pilotage ON', __FILE__), 'action', 'other', '', 0, 0),
            array('pilot_off', __('Pilotage OFF', __FILE__), 'action', 'other', '', 0, 0),
            array('set_borne', __('Choisir la borne', __FILE__), 'action', 'select', '', 1, 0),
            array('refresh', __('Recalculer', __FILE__), 'action', 'other', '', 1, 0),
        );
        foreach ($commands as $def) {
            list($logicalId, $name, $type, $subType, $unit, $visible, $historized) = $def;
            $cmd = $this->getCmd(null, $logicalId);
            $isNew = !is_object($cmd);
            if ($isNew) {
                $cmd = new ChargePlannerCmd();
                $cmd->setLogicalId($logicalId);
                $cmd->setEqLogic_id($this->getId());
                $cmd->setName($name);
                $cmd->setIsVisible($visible);
                $cmd->setIsHistorized($historized);
                $cmd->setOrder($order);
            }
            $cmd->setType($type);
            $cmd->setSubType($subType);
            if ($unit !== '') {
                $cmd->setUnite($unit);
            }
            if ($logicalId === 'set_borne') {
                $list = array();
                foreach (self::BORNES as $i) {
                    $list[] = $i . '|' . self::borneName($i);
                }
                $cmd->setConfiguration('listValue', implode(';', $list));
            }
            $cmd->save();
            $order++;
        }
        // Valeurs initiales pour que le widget ne soit pas vide avant le premier cycle.
        if ($type === 'borne' && $this->cmdValue('mode', '') === '') {
            $this->checkAndUpdateCmd('mode', 'Eco');
        }
        if ($type === 'pilotage' && $this->cmdValue('priorite', '') === '') {
            $this->checkAndUpdateCmd('priorite', 'Désactivée');
        }
        $pilot = $this->getCmd(null, 'pilot');
        if (is_object($pilot) && $pilot->execCmd() === '') {
            $this->checkAndUpdateCmd('pilot', 1);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Actions                                                             */
    /* ------------------------------------------------------------------ */

    public function execute($_options = array()) {
        $action = $_options['action'] ?? '';
        $now = $this->now();
        $type = $this->getPlannerType();
        if ($type === 'borne') {
            if ($action === 'mode_normal' || $action === 'mode_eco') {
                $this->checkAndUpdateCmd('mode', $action === 'mode_normal' ? 'Normal' : 'Eco');
                log::add('ChargePlanner', 'info', $this->getName() . ' : mode ' . ($action === 'mode_normal' ? 'Normal' : 'Eco'));
                ChargePlannerSite::regulate(true);
            }
            return;
        }
        if ($type === 'pilotage') {
            if ($action === 'cut_on' || $action === 'cut_off') {
                if ($action === 'cut_on') {
                    self::scheduleCut($now);
                } else {
                    self::cancelCut();
                }
                return;
            }
            $map = array('prio_wb1' => 'WB1', 'prio_wb2' => 'WB2', 'prio_off' => 'Désactivée');
            if (isset($map[$action])) {
                $this->checkAndUpdateCmd('priorite', $map[$action]);
                log::add('ChargePlanner', 'info', 'Priorisation : ' . $map[$action]);
                ChargePlannerSite::regulate(true);
            }
            return;
        }
        switch ($action) {
            case 'boost_on':
                $start = self::buildCalendar()->nextOffPeakStart($now, (string) self::globalConfig('boost_time', '00:05'));
                $this->armBoost($start === null ? $now : $start);
                break;
            case 'boost_now':
                $this->armBoost($now);
                break;
            case 'boost_off':
                $this->clearBoost(__('annulé', __FILE__));
                break;
            case 'pilot_on':
                $this->checkAndUpdateCmd('pilot', 1);
                break;
            case 'pilot_off':
                $this->checkAndUpdateCmd('pilot', 0);
                $this->releaseControl(true, __('pilotage désactivé', __FILE__));
                break;
            case 'refresh':
                // Recalcul manuel : nouvelle vérification complète, alerte comprise.
                $this->setCache('alert_period', 0);
                break;
            case 'set_borne':
                $index = (int) ($_options['select'] ?? 0);
                if (in_array($index, self::BORNES, true) && $index !== $this->currentBorne()) {
                    $this->releaseControl(true, __('changement de borne', __FILE__));
                    $this->setCache('borne_current', $index);
                    $this->setCache('borne_disconnected_since', 0);
                    log::add('ChargePlanner', 'info', $this->getHumanName() . ' : borne du jour = ' . self::borneName($index));
                }
                break;
        }
        $this->evaluate();
    }

    private function armBoost($start) {
        $this->setCache('boost_start', (int) $start);
        $this->setCache('boost_seen_connected', 0);
        $this->setCache('boost_waiting_since', 0);
        log::add('ChargePlanner', 'info', $this->getHumanName() . ' : boost programmé pour ' . date('d/m H:i', (int) $start));
    }

    private function clearBoost($why) {
        if ((int) $this->getCache('boost_start', 0) > 0) {
            log::add('ChargePlanner', 'info', $this->getHumanName() . ' : boost terminé (' . $why . ')');
        }
        $this->setCache('boost_start', 0);
        $this->setCache('boost_seen_connected', 0);
        $this->setCache('boost_waiting_since', 0);
    }

    /* ------------------------------------------------------------------ */
    /* Borne                                                               */
    /* ------------------------------------------------------------------ */

    public function currentBorne() {
        $index = (int) $this->getCache('borne_current', 0);
        if (!in_array($index, self::BORNES, true)) {
            $index = (int) $this->getConfiguration('default_borne', 1);
        }
        return in_array($index, self::BORNES, true) ? $index : 1;
    }

    /** Délai entre le début effectif d'une charge et la première actualisation de la voiture. */
    const WAKE_DELAY = 60;
    /** Intervalle minimal entre deux réveils de la voiture pendant une charge. */
    const WAKE_INTERVAL = 1800;

    /**
     * Pendant une charge en cours (borne « en charge », pas terminée) : exécute la commande
     * « Actualiser » de la voiture 1 minute après le début, puis toutes les 30 minutes,
     * seulement si le dernier réveil date de plus de 30 minutes (réveil par le plugin,
     * ou nouvelle valeur de batterie remontée par la voiture elle-même).
     */
    public function wakeCheck($now) {
        $ref = (string) $this->getConfiguration('refresh_cmd', '');
        if ($ref === '' || !self::isActive()) {
            return;
        }
        $status = self::readCmdValue($this->borneCmd('status'));
        $charging = is_numeric($status) && in_array((int) $status, array(193, 194, 195), true);
        if (!$charging) {
            $this->setCache('charge_seen', 0);
            return;
        }
        $seen = (int) $this->getCache('charge_seen', 0);
        if ($seen === 0) {
            $this->setCache('charge_seen', $now);
            return;
        }
        if ($now - $seen < self::WAKE_DELAY) {
            return;
        }
        $lastWake = (int) $this->getCache('car_woken_at', 0);
        $soc = self::readCmd($this->getConfiguration('soc_cmd'));
        if ($soc !== null && ($socTs = strtotime((string) $soc['date'])) !== false) {
            $lastWake = max($lastWake, $socTs);
        }
        if ($now - $lastWake < self::WAKE_INTERVAL) {
            return;
        }
        $this->setCache('car_woken_at', $now);
        $cmd = self::resolveCmd($ref);
        if (!is_object($cmd) || $cmd->getType() !== 'action') {
            log::add('ChargePlanner', 'warning', $this->getHumanName() . ' : commande « Actualiser la voiture » introuvable (' . $ref . ')');
            return;
        }
        try {
            $cmd->execCmd();
            log::add('ChargePlanner', 'info', $this->getHumanName() . ' : charge en cours, actualisation de la voiture');
        } catch (Throwable $e) {
            log::add('ChargePlanner', 'warning', $this->getHumanName() . ' : actualisation de la voiture impossible : ' . $e->getMessage());
        }
    }

    private function borneCmd($key) {
        return (string) self::globalConfig('borne' . $this->currentBorne() . '_' . $key, '');
    }

    private function readBorneMode() {
        $borne = ChargePlannerSite::borneEq($this->currentBorne());
        return is_object($borne) ? trim((string) $borne->cmdValue('mode', '')) : null;
    }

    private function setBorneMode($mode, $why) {
        $borne = ChargePlannerSite::borneEq($this->currentBorne());
        if (!is_object($borne)) {
            log::add('ChargePlanner', 'error', $this->getHumanName() . ' : équipement ' . self::borneName($this->currentBorne()) . ' introuvable');
            return false;
        }
        if (self::isSimulation()) {
            log::add('ChargePlanner', 'info', '[Observation] ' . $this->getHumanName() . ' : passerait ' . self::borneName($this->currentBorne()) . ' en ' . $mode . ' (' . $why . ')');
            return true;
        }
        $borne->execute(array('action' => $mode === 'Normal' ? 'mode_normal' : 'mode_eco'));
        log::add('ChargePlanner', 'info', $this->getHumanName() . ' : ' . self::borneName($this->currentBorne()) . ' → ' . $mode . ' (' . $why . ')');
        return true;
    }

    /**
     * Rend la main : si le plugin avait forcé Normal et que personne n'a
     * touché au mode depuis, remet le mode d'origine.
     */
    private function releaseControl($restore, $why) {
        if ((int) $this->getCache('owned', 0) !== 1) {
            return;
        }
        $current = $this->readBorneMode();
        $setMode = (string) $this->getCache('set_mode', '');
        $restoreMode = (string) $this->getCache('restore_mode', 'Eco');
        if ($restore && $current === $setMode && $restoreMode !== '' && $restoreMode !== $setMode) {
            $this->setBorneMode($restoreMode === 'Normal' ? 'Normal' : 'Eco', $why);
        }
        $this->setCache('owned', 0);
        $this->setCache('set_mode', '');
        $this->setCache('latched', 0);
    }

    /* ------------------------------------------------------------------ */
    /* Solaire, coupure et alertes                                         */
    /* ------------------------------------------------------------------ */

    /** Prochain moment où le solaire peut aider la charge (maintenant s'il aide déjà). */
    private function nextSolar($now) {
        $lat = (float) self::globalConfig('latitude', config::byKey('info::latitude', 'core', 49.2));
        $lon = (float) self::globalConfig('longitude', config::byKey('info::longitude', 'core', -0.24));
        $margin = max(0, (int) self::globalConfig('solar_margin_min', 60));
        $pvMin = (float) self::globalConfig('pv_min_w', 300);
        $weak = false;
        if ($pvMin > 0) {
            $pv = self::readCmdValue(self::globalConfig('prod_pv', ''));
            if (is_numeric($pv) && (float) $pv < $pvMin) {
                $since = (int) $this->getCache('pv_weak_since', 0);
                if ($since === 0) {
                    $since = $now;
                    $this->setCache('pv_weak_since', $now);
                }
                $weak = ($now - $since) >= 1800;
            } else {
                $this->setCache('pv_weak_since', 0);
            }
        }
        return ChargePlannerSolar::nextUseful($now, $lat, $lon, $margin, $weak);
    }

    /** Fin de la coupure demandée depuis Telegram (0 si aucune coupure en cours). */
    public static function cutUntil($now) {
        $from = (int) self::globalConfig('cut_from', 0);
        $until = (int) self::globalConfig('cut_until', 0);
        return ($from > 0 && $now >= $from && $now < $until) ? $until : 0;
    }

    /**
     * Charge forcée pour un objectif : si, au rythme mesuré, elle ne sera pas
     * finie à la fin du jour creux, prévient (une fois par période creuse) et
     * propose des choix (Telegram).
     */
    private function checkShortfall(array $decision, $now, $calendar, $engine) {
        if (trim((string) self::globalConfig('notify_cmd', '')) === '' || !$calendar->isOffPeakDay($now)) {
            return;
        }
        $runEnd = $engine->offPeakRunEnd($now);
        if (empty($decision['deadline']) || (int) $decision['deadline'] <= $runEnd) {
            return; // l'échéance tombe dans le jour creux : pas de surcoût possible
        }
        if ($now - (int) $this->getCache('normal_since', $now) < 600) {
            return; // laisser la charge (et le partage) se stabiliser
        }
        if ((int) $this->getCache('alert_period', 0) === $runEnd) {
            return; // déjà prévenu pour cette période creuse
        }
        $power = self::readCmdValue($this->borneCmd('pince'));
        $kw = is_numeric($power) ? max(0, (float) $power) / 1000 : 0;
        $possible = $kw * ($runEnd - $now) / 3600;
        $missing = round((float) $decision['need_kwh'] - $possible, 1);
        if ($missing < (float) self::globalConfig('notify_min_kwh', 2)) {
            return;
        }
        $this->setCache('alert_period', $runEnd);

        $end = $kw > 0.3 ? $now + (int) ((float) $decision['need_kwh'] / $kw * 3600) : null;
        $midnight = ChargePlannerFormat::when($runEnd, $now, true);
        $deadlineText = !empty($decision['deadline']) ? ChargePlannerFormat::when((int) $decision['deadline'], $now, true) : '';
        // % attendu à la fin du jour creux, plus parlant que des kWh.
        $socNow = $this->cmdValue('soc', '');
        $capacity = max(1.0, (float) $this->getConfiguration('capacity_kwh', 50));
        $efficiency = max(0.5, min(1.0, (float) $this->getConfiguration('efficiency', 90) / 100));
        $target = isset($decision['target']) ? (float) $decision['target'] : 100;
        $line = '⚡ ' . $this->getName() . ' : ' . ($kw > 0.3 ? 'charge à ' . str_replace('.', ',', (string) round($kw, 1)) . ' kW' : 'ne charge pas') . '.';
        if (is_numeric($socNow)) {
            $socEnd = min($target, (float) $socNow + $possible * $efficiency / $capacity * 100);
            $line .= ' À ce rythme, elle sera à environ ' . round($socEnd) . ' % à ' . $midnight . ' (fin du jour creux), au lieu des '
                . round($target) . ' % visés pour ' . $deadlineText . '.';
        } else {
            $line .= ' À ce rythme, il manquera environ ' . str_replace('.', ',', (string) $missing) . ' kWh à ' . $midnight . ' (fin du jour creux).';
        }
        $line .= ($end !== null ? ' Charge complète vers ' . ChargePlannerFormat::when($end, $now, true) . ' (heures pleines).' : '');
        $message = $line . "\n\nArrêter les charges = à " . $midnight . ', les 2 bornes passent en mode Eco (solaire uniquement) jusqu\'au prochain jour creux, puis les objectifs reprennent.';

        // Choix proposés : couper à la fin du jour creux, ou laisser faire.
        $answers = array();
        $map = array();
        $cutLabel = 'Arrêter les charges à ' . $midnight;
        $answers[] = $cutLabel;
        $map[$cutLabel] = 'cut';
        $answers[] = 'Laisser faire';
        $map['Laisser faire'] = 'none';
        config::save('ask_map', json_encode(array('map' => $map, 'run_end' => $runEnd)), 'ChargePlanner');
        log::add('ChargePlanner', 'info', $this->getHumanName() . ' : alerte envoyée — ' . $message);
        self::notify($message, $answers, $runEnd, $now);
    }

    /**
     * Arrêt des charges programmé : % attendu au moment de l'arrêt, au rythme
     * mesuré par la pince (ex. « ~85 % lun. 0h00 »). « — » sinon.
     */
    private function estimateBeforeCut($soc, array $decision, $now) {
        $from = (int) self::globalConfig('cut_from', 0);
        if ($from <= $now || $soc === null || !is_numeric($soc)) {
            return '—';
        }
        $power = self::readCmdValue($this->borneCmd('pince'));
        $kw = is_numeric($power) ? max(0, (float) $power) / 1000 : 0;
        $capacity = max(1.0, (float) $this->getConfiguration('capacity_kwh', 50));
        $efficiency = max(0.5, min(1.0, (float) $this->getConfiguration('efficiency', 90) / 100));
        $target = isset($decision['target']) ? (float) $decision['target'] : 100;
        $socEnd = min($target, (float) $soc + $kw * ($from - $now) / 3600 * $efficiency / $capacity * 100);
        if ($socEnd >= $target - 0.5) {
            return '—'; // l'objectif sera atteint avant l'arrêt
        }
        return '~' . (int) round($socEnd) . ' % ' . ChargePlannerFormat::when($from, $now);
    }

    /** Notification de fin de charge (boost ou objectif atteint). */
    /* ------------------------------------------------------------------ */
    /* Préchauffage : secteur maintenu                                     */
    /* ------------------------------------------------------------------ */

    private function precondEnabled() {
        return (int) $this->getConfiguration('precond_hold', 1) === 1;
    }

    private function precondBefore() {
        return max(0, (int) self::globalConfig('precond_before_min', 30)) * 60;
    }

    private function precondAfter() {
        return max(0, (int) self::globalConfig('precond_after_min', 30)) * 60;
    }

    /** $kind : 'full' (objectif 100 % atteint, jusqu'à $until), 'boost' (jusqu'au débranchement), '' (aucun). */
    private function setHold($kind, $until) {
        $this->setCache('hold_kind', $kind);
        $this->setCache('hold_until', (int) $until);
        if ($kind !== '') {
            log::add('ChargePlanner', 'info', $this->getHumanName() . ' : secteur maintenu pour le préchauffage '
                . ($kind === 'boost' ? 'jusqu\'au débranchement' : 'jusqu\'à ' . date('d/m H:i', (int) $until)));
        }
    }

    /**
     * Faut-il garder la borne en Normal pour que le préchauffage se fasse sur le secteur ?
     *  - autour de l'heure d'un objectif (30 min avant / 30 min après), toujours ;
     *  - après un objectif à 100 % atteint, jusqu'à 30 min après son heure ;
     *  - après un boost terminé, jusqu'au débranchement.
     * Un arrêt des charges (Telegram) n'autorise que la fenêtre autour de l'objectif.
     * Retourne [raison, texte court] ou null.
     */
    private function precondHold($connected, $now, $cutUntil) {
        if (!$connected || !$this->precondEnabled()) {
            return null;
        }
        $before = $this->precondBefore();
        $after = $this->precondAfter();
        foreach ($this->objectives() as $o) {
            if (empty($o['enabled']) || empty($o['day']) || !isset($o['target']) || $o['target'] === '') {
                continue;
            }
            $deadline = ChargePlannerEngine::nextDeadline($now - $after, (int) $o['day'], (string) $o['time']);
            if ($now >= $deadline - $before && $now <= $deadline + $after) {
                $end = ChargePlannerFormat::when($deadline + $after, $now);
                return array(sprintf(__('Préchauffage : secteur disponible jusqu\'à %s', __FILE__), $end),
                    sprintf(__('secteur maintenu jusqu\'à %s', __FILE__), $end));
            }
        }
        if ($cutUntil > 0) {
            return null;
        }
        $kind = (string) $this->getCache('hold_kind', '');
        $until = (int) $this->getCache('hold_until', 0);
        if ($kind === 'boost') {
            return array(__('Boost terminé : secteur maintenu jusqu\'au débranchement (préchauffage)', __FILE__),
                __('secteur maintenu jusqu\'au débranchement', __FILE__));
        }
        if ($kind === 'full') {
            if ($now <= $until) {
                $end = ChargePlannerFormat::when($until, $now);
                return array(sprintf(__('Voiture pleine : secteur maintenu jusqu\'à %s (préchauffage)', __FILE__), $end),
                    sprintf(__('secteur maintenu jusqu\'à %s', __FILE__), $end));
            }
            $this->setHold('', 0);
        }
        return null;
    }

    private function notifyEnd($soc, $now, $kind, array $decision = array(), $extra = '') {
        if ((int) self::globalConfig('notify_end', 1) !== 1 || self::isSimulation()
            || trim((string) self::globalConfig('notify_cmd', '')) === '') {
            return;
        }
        $msg = '🔋 ' . $this->getName() . ' : charge terminée à ' . ChargePlannerFormat::when($now, $now);
        if ($soc !== null) {
            $msg .= ' (' . round((float) $soc) . ' %)';
        }
        if ($kind === 'objective' && !empty($decision['deadline'])) {
            $msg .= ', objectif ' . ChargePlannerFormat::when((int) $decision['deadline'], $now, true) . ' atteint.';
        } else {
            $msg .= ($kind === 'boost' ? ', fin du boost.' : '.');
        }
        if ($extra !== '') {
            $msg .= ' ' . $extra;
        }
        log::add('ChargePlanner', 'info', $this->getHumanName() . ' : ' . $msg);
        self::notify($msg);
    }

    /**
     * Rappel de branchement :
     *  - jour creux en cours : dès que la charge prévue devrait démarrer ;
     *  - veille d'un jour creux : à l'heure du rappel (20h par défaut), si la
     *    charge est prévue dans ce jour creux.
     * Une fois par voiture et par période creuse.
     */
    private function checkPlugReminder(array $decision, $connected, $now, $calendar, $engine) {
        if ((int) self::globalConfig('notify_plug', 1) !== 1 || trim((string) self::globalConfig('notify_cmd', '')) === '') {
            return;
        }
        if ((float) $decision['need_kwh'] <= 0 || empty($decision['deadline']) || $decision['source'] === 'boost') {
            return;
        }
        // Le capteur de la voiture, s'il dit « débranchée », prime sur la borne
        // (la borne peut accueillir l'autre voiture).
        $plugged = self::readCmd($this->getConfiguration('plugged_cmd'));
        if ($connected && !($plugged !== null && is_numeric($plugged['value']) && (int) $plugged['value'] === 0)) {
            return;
        }
        $start = isset($decision['start']) && $decision['start'] !== null ? (int) $decision['start'] : null;
        $need = str_replace('.', ',', (string) round((float) $decision['need_kwh']));
        $goal = 'objectif ' . ChargePlannerFormat::when((int) $decision['deadline'], $now, true) . ' à ' . round((float) ($decision['target'] ?? 100)) . ' %';
        $message = null;
        $key = '';
        if ($calendar->isOffPeakDay($now)) {
            $runEnd = $engine->offPeakRunEnd($now);
            if ($start !== null && $start <= $now + 300 && $start < $runEnd) {
                $key = 'maintenant@' . $runEnd;
                $message = '🔌 ' . $this->getName() . ' n\'est pas branchée. ' . ucfirst($goal) . ' : environ ' . $need
                    . ' kWh à charger, la charge devrait démarrer maintenant pour profiter du jour creux (jusqu\'à '
                    . ChargePlannerFormat::when($runEnd, $now, true) . ').';
            }
        } else {
            $tomorrow = mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now) + 1, (int) date('Y', $now));
            list($h, $m) = ChargePlannerCalendar::parseTime((string) self::globalConfig('plug_time', '20:00'));
            $at = mktime($h, $m, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
            if ($now >= $at && $calendar->isOffPeakDay($tomorrow)) {
                $runEnd = $engine->offPeakRunEnd($tomorrow);
                if ($start !== null && $start < $runEnd) {
                    $key = 'veille@' . $runEnd;
                    $message = '🔌 Demain est un jour creux : pense à brancher la ' . $this->getName() . '. ' . ucfirst($goal)
                        . ' : environ ' . $need . ' kWh à charger, départ prévu ' . ChargePlannerFormat::when(max($start, $tomorrow), $now, true) . '.';
                }
            }
        }
        if ($message === null || (string) $this->getCache('plug_alert', '') === $key) {
            return;
        }
        $this->setCache('plug_alert', $key);
        log::add('ChargePlanner', 'info', $this->getHumanName() . ' : ' . $message);
        self::notify($message);
    }

    const ASK_KEY = 'chargeplanner_reponse';

    /** Envoie un message (avec réponses proposées si $answers, sur le principe du « ask » des scénarios). */
    public static function notify($message, array $answers = array(), $until = 0, $now = null) {
        $cmd = self::resolveCmd(self::globalConfig('notify_cmd', ''));
        if (!is_object($cmd) || $cmd->getType() !== 'action') {
            log::add('ChargePlanner', 'warning', 'Notification impossible : commande de message introuvable');
            return false;
        }
        $options = array('title' => 'ChargePlanner', 'message' => $message);
        if (count($answers) > 0 && $until > ($now === null ? time() : (int) $now)) {
            scenario::removeData(self::ASK_KEY);
            $cmd->setCache('ask::variable', self::ASK_KEY);
            $cmd->setCache('ask::endtime', (int) $until);
            // Indispensable : le noyau n'accepte une réponse que si elle fait
            // partie de cette liste (cmd::askResponse).
            $cmd->setCache('ask::answer', array_values($answers));
            $options['answer'] = $answers;
            $options['timeout'] = (int) $until - time();
            $options['variable'] = self::ASK_KEY;
        }
        $cmd->execCmd($options);
        if (isset($options['answer'])) {
            self::startAnswerWatch((int) $until);
        }
        return true;
    }

    /** Surveille la réponse en arrière-plan (toutes les 2 s, 2 h au plus ; le cron prend le relais ensuite). */
    private static function startAnswerWatch($until) {
        if (!class_exists('system')) {
            return;
        }
        $token = bin2hex(random_bytes(8));
        config::save('ask_token', $token, 'ChargePlanner');
        $until = min((int) $until, time() + 7200);
        system::php(escapeshellarg(__DIR__ . '/../php/askWait.php') . ' token=' . $token . ' until=' . $until . ' >> /dev/null 2>&1 &');
    }

    /**
     * Coupe les charges à la fin du jour creux en cours (ou tout de suite un jour
     * plein) jusqu'au prochain jour creux.
     */
    public static function scheduleCut($now) {
        $calendar = self::buildCalendar();
        $engine = new ChargePlannerEngine($calendar);
        $from = $calendar->isOffPeakDay($now) ? $engine->offPeakRunEnd($now) : $now;
        $until = (int) $calendar->nextOffPeakStart($from + 60, '00:00');
        config::save('cut_from', $from, 'ChargePlanner');
        config::save('cut_until', $until, 'ChargePlanner');
        config::save('cut_applied', 0, 'ChargePlanner');
        log::add('ChargePlanner', 'info', 'Coupure programmée : ' . date('d/m H:i', $from) . ' → ' . date('d/m H:i', $until));
        self::publishCut($now);
        return array($from, $until);
    }

    public static function cancelCut() {
        config::save('cut_from', 0, 'ChargePlanner');
        config::save('cut_until', 0, 'ChargePlanner');
        log::add('ChargePlanner', 'info', 'Coupure annulée');
        self::publishCut(time());
    }

    /** Met à jour tout de suite l'info « Coupure des charges » et les voitures. */
    private static function publishCut($now) {
        $pilotage = ChargePlannerSite::pilotageEq();
        if (is_object($pilotage)) {
            $pilotage->checkAndUpdateCmd('coupure', self::cutText($now));
        }
        foreach (eqLogic::byType('ChargePlanner', true) as $eq) {
            if ($eq->getPlannerType() === 'vehicule') {
                try {
                    $eq->evaluate();
                } catch (Throwable $e) {
                    log::add('ChargePlanner', 'warning', $eq->getHumanName() . ' : ' . $e->getMessage());
                }
            }
        }
    }

    /** Texte de l'état de coupure pour la commande info. */
    public static function cutText($now) {
        $from = (int) self::globalConfig('cut_from', 0);
        $until = (int) self::globalConfig('cut_until', 0);
        if ($from === 0 || $now >= $until) {
            return __('Aucune', __FILE__);
        }
        if ($now < $from) {
            return __('Arrêt des charges à', __FILE__) . ' ' . ChargePlannerFormat::when($from, $now) . ' (Eco ensuite)';
        }
        return __('Charges arrêtées (Eco) jusqu\'à', __FILE__) . ' ' . ChargePlannerFormat::when($until, $now);
    }

    /** Traite une réponse reçue (appelé chaque minute) et les échéances qui en découlent. */
    public static function handleAnswers($now) {
        // Fin de la priorité donnée depuis Telegram : retour au partage.
        $prioReset = (int) self::globalConfig('prio_reset_at', 0);
        if ($prioReset > 0 && $now >= $prioReset) {
            config::save('prio_reset_at', 0, 'ChargePlanner');
            $pilotage = ChargePlannerSite::pilotageEq();
            if (is_object($pilotage)) {
                $pilotage->execute(array('action' => 'prio_off'));
            }
        }
        // Coupure : bornes passées en Eco au début de la coupure.
        if (self::cutUntil($now) > 0 && (int) self::globalConfig('cut_applied', 0) !== (int) self::globalConfig('cut_from', 0)) {
            config::save('cut_applied', (int) self::globalConfig('cut_from', 0), 'ChargePlanner');
            foreach (self::BORNES as $i) {
                $borne = ChargePlannerSite::borneEq($i);
                if (is_object($borne) && (string) $borne->cmdValue('mode', '') !== 'Eco') {
                    $borne->execute(array('action' => 'mode_eco'));
                }
            }
            log::add('ChargePlanner', 'info', 'Charges coupées jusqu\'au prochain jour creux (choix Telegram)');
        }

        $answer = trim((string) scenario::getData(self::ASK_KEY));
        if ($answer === '') {
            return;
        }
        scenario::removeData(self::ASK_KEY);
        // Jeedom décode lui-même le JSON stocké en configuration : tableau ou texte.
        $ask = self::globalConfig('ask_map', '');
        if (!is_array($ask)) {
            $ask = json_decode((string) $ask, true);
        }
        $action = is_array($ask) ? ($ask['map'][$answer] ?? null) : null;
        if ($action === null) {
            // Filet de sécurité : reconnaître la réponse à son texte.
            if (stripos($answer, 'Couper') === 0 || stripos($answer, 'Arrêter') === 0 || stripos($answer, 'Arreter') === 0) {
                $action = 'cut';
            } elseif (stripos($answer, 'Déverrouiller') === 0 || stripos($answer, 'Deverrouiller') === 0) {
                foreach (self::BORNES as $i) {
                    if (stripos($answer, self::borneName($i)) !== false) {
                        $action = 'unlock' . $i;
                    }
                }
            } elseif (stripos($answer, 'Laisser') === 0) {
                $action = 'none';
            } elseif (preg_match('/^Priorit\S*\s+(.+)$/u', $answer, $m)) {
                foreach (eqLogic::byType('ChargePlanner', true) as $eq) {
                    if ($eq->getPlannerType() === 'vehicule' && $eq->getName() === trim($m[1])) {
                        $action = 'prio_wb' . $eq->currentBorne();
                    }
                }
            }
        }
        log::add('ChargePlanner', 'info', 'Réponse reçue : ' . $answer . ($action === null ? ' (inconnue)' : ''));
        if ($action === null || $action === 'none') {
            return;
        }
        if (preg_match('/^unlock(\d+)$/', $action, $m)) {
            self::unlockBorne((int) $m[1]);
            return;
        }
        $runEnd = (int) (is_array($ask) ? ($ask['run_end'] ?? 0) : 0);
        if ($runEnd <= $now) {
            $runEnd = (new ChargePlannerEngine(self::buildCalendar()))->offPeakRunEnd($now);
        }
        if (strpos($action, 'prio_wb') === 0) {
            $pilotage = ChargePlannerSite::pilotageEq();
            if (is_object($pilotage)) {
                $pilotage->execute(array('action' => $action));
                config::save('prio_reset_at', $runEnd, 'ChargePlanner');
                self::notify('✅ ' . $answer . ' jusqu\'à ' . ChargePlannerFormat::when($runEnd, $now) . ', puis retour au partage.');
            }
        } elseif ($action === 'cut') {
            list($from, $next) = self::scheduleCut($now);
            self::notify('✅ C\'est noté : ' . ChargePlannerFormat::when($from, $now, true) . ', les 2 bornes passeront en mode Eco et la charge s\'arrêtera'
                . ' (solaire uniquement). Les objectifs reprendront ' . ChargePlannerFormat::when((int) $next, $now, true) . ' (prochain jour creux).');
        }
    }

    /**
     * Déverrouille une borne (réponse Telegram). La commande Wallbox est une
     * bascule : on ne l'envoie que si la borne est bien verrouillée.
     */
    /** Attente (s) entre la commande, le rafraîchissement et la relecture. */
    public static $unlockWait = 4;

    public static function unlockBorne($i) {
        $wait = self::$unlockWait;
        $name = self::borneName($i);
        $lockRef = self::globalConfig('borne' . $i . '_lock', '');
        $toggle = self::resolveCmd(self::globalConfig('borne' . $i . '_lock_toggle', ''));
        $locked = self::readCmdValue($lockRef);
        if (!is_object($toggle) || $toggle->getType() !== 'action') {
            self::notify('⚠️ ' . $name . ' : commande de verrouillage non configurée dans le plugin, déverrouille-la depuis l\'appli Wallbox.');
            return false;
        }
        if (is_numeric($locked) && (int) $locked === 0) {
            self::notify('🔓 ' . $name . ' est déjà déverrouillée.');
            return true;
        }
        log::add('ChargePlanner', 'info', $name . ' : déverrouillage (choix Telegram)');
        $toggle->execCmd();
        $refresh = self::resolveCmd(self::globalConfig('borne' . $i . '_refresh', ''));
        if ($wait > 0) {
            sleep($wait);
        }
        if (is_object($refresh)) {
            $refresh->execCmd();
            if ($wait > 0) {
                sleep($wait);
            }
        }
        $after = self::readCmdValue($lockRef);
        if (is_numeric($after) && (int) $after === 1) {
            self::notify('⚠️ ' . $name . ' : déverrouillage envoyé, mais la borne indique encore « verrouillée ». À vérifier dans l\'appli Wallbox.');
            return false;
        }
        self::notify('🔓 ' . $name . ' déverrouillée, la charge peut démarrer.');
        return true;
    }

    /* ------------------------------------------------------------------ */
    /* Batterie                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Niveau de batterie estimé. La valeur du constructeur arrive par à-coups
     * (cloud) : entre deux mises à jour, on ajoute l'énergie comptée par la
     * borne depuis la dernière valeur connue.
     */
    private function estimateSoc($connected) {
        $soc = self::readCmd($this->getConfiguration('soc_cmd'));
        if ($soc === null || !is_numeric($soc['value'])) {
            return null;
        }
        $value = (float) $soc['value'];
        $energy = self::readCmd($this->borneCmd('energy'));
        $energyNow = ($energy !== null && is_numeric($energy['value'])) ? (float) $energy['value'] : null;

        $refKey = $value . '@' . $soc['date'];
        if ($this->getCache('soc_ref_key', '') !== $refKey || $energyNow === null) {
            $this->setCache('soc_ref_key', $refKey);
            $this->setCache('soc_ref_energy', $energyNow);
            return $value;
        }
        $refEnergy = $this->getCache('soc_ref_energy', null);
        if (!$connected || $refEnergy === null || $energyNow < (float) $refEnergy) {
            // Nouvelle session sur la borne : on repart de cette valeur.
            $this->setCache('soc_ref_energy', $energyNow);
            return $value;
        }
        $capacity = max(1.0, (float) $this->getConfiguration('capacity_kwh', 50));
        $efficiency = max(0.5, min(1.0, (float) $this->getConfiguration('efficiency', 90) / 100));
        $added = ($energyNow - (float) $refEnergy) * $efficiency / $capacity * 100;
        return max(0, min(100, round($value + $added, 1)));
    }

    private function objectives() {
        $list = array();
        for ($i = 1; $i <= self::OBJECTIVE_SLOTS; $i++) {
            $list[] = array(
                'enabled' => (int) $this->getConfiguration('obj' . $i . '_enabled', 0),
                'day' => (int) $this->getConfiguration('obj' . $i . '_day', 0),
                'time' => (string) $this->getConfiguration('obj' . $i . '_time', '00:00'),
                'target' => $this->getConfiguration('obj' . $i . '_target', ''),
            );
        }
        return $list;
    }

    /* ------------------------------------------------------------------ */
    /* Évaluation                                                          */
    /* ------------------------------------------------------------------ */

    public function evaluate() {
        $now = $this->now();
        $simulation = self::isSimulation();
        $calendar = self::buildCalendar();
        $borne = $this->currentBorne();

        // État de la borne.
        $status = self::readCmd($this->borneCmd('status'));
        $connected = self::statusConnected($status === null ? null : $status['value']);
        if ($connected === null) {
            $plugged = self::readCmd($this->getConfiguration('plugged_cmd'));
            $connected = ($plugged !== null) ? ((int) $plugged['value'] === 1) : false;
        }
        $statusId = ($status !== null && is_numeric($status['value'])) ? (int) $status['value'] : null;

        // Borne du jour : retour à l'habituelle après un débranchement prolongé.
        $default = (int) $this->getConfiguration('default_borne', 1);
        if ($borne !== $default) {
            if ($connected) {
                $this->setCache('borne_disconnected_since', 0);
            } else {
                $since = (int) $this->getCache('borne_disconnected_since', 0);
                if ($since === 0) {
                    $this->setCache('borne_disconnected_since', $now);
                } elseif ($now - $since > self::BORNE_RESET_AFTER) {
                    $this->releaseControl(false, 'retour borne habituelle');
                    $this->setCache('borne_current', 0);
                    $this->setCache('borne_disconnected_since', 0);
                    log::add('ChargePlanner', 'info', $this->getHumanName() . ' : retour sur ' . self::borneName($default));
                    return $this->evaluate();
                }
            }
        }

        $soc = $this->estimateSoc($connected);

        // Fin du boost : voiture débranchée, charge terminée, ou sécurité 24 h.
        $boostStart = (int) $this->getCache('boost_start', 0);
        if ($boostStart > 0 && $now >= $boostStart) {
            if ($connected) {
                $this->setCache('boost_seen_connected', 1);
            }
            $waiting = ($statusId === 181) || ($soc !== null && $soc >= 100);
            $waitingSince = (int) $this->getCache('boost_waiting_since', 0);
            if ($waiting && $waitingSince === 0) {
                $this->setCache('boost_waiting_since', $now);
            } elseif (!$waiting) {
                $this->setCache('boost_waiting_since', 0);
            }
            if ((int) $this->getCache('boost_seen_connected', 0) === 1 && !$connected) {
                $this->clearBoost('voiture débranchée');
            } elseif ($waiting && $waitingSince > 0 && $now - $waitingSince >= self::DONE_WAIT) {
                $this->clearBoost('charge terminée');
                $extra = '';
                if ($this->precondEnabled() && $connected) {
                    $this->setHold('boost', -1);
                    $extra = __('La borne reste en Normal jusqu\'au débranchement : le préchauffage se fera sur le secteur.', __FILE__);
                }
                $this->notifyEnd($soc, $now, 'boost', array(), $extra);
            } elseif ($now - $boostStart > self::BOOST_MAX) {
                $this->clearBoost('durée maximale atteinte');
            }
            $boostStart = (int) $this->getCache('boost_start', 0);
        }

        $engine = new ChargePlannerEngine($calendar);
        $decision = $engine->decide(array(
            'now' => $now,
            'soc' => $soc,
            'capacity_kwh' => (float) $this->getConfiguration('capacity_kwh', 50),
            'efficiency' => (float) $this->getConfiguration('efficiency', 90) / 100,
            'power_w' => (float) $this->getConfiguration('power_w', 7200),
            'margin_min' => (int) $this->getConfiguration('margin_min', 30),
            'prefer_offpeak' => (int) $this->getConfiguration('prefer_offpeak', 1) === 1,
            'latched' => (int) $this->getCache('latched', 0),
            'objectives' => $this->objectives(),
            'boost_start' => $boostStart > 0 ? $boostStart : null,
            'early_start' => (int) self::globalConfig('early_start', 1) === 1,
            'next_solar' => $this->nextSolar($now),
        ));

        // Charges coupées jusqu'au prochain jour creux (choix fait depuis Telegram).
        $cutUntil = self::cutUntil($now);
        if ($cutUntil > 0) {
            $decision['mode'] = 'Eco';
            $decision['source'] = 'none';
            $decision['reason'] = __('Charge coupée jusqu\'à', __FILE__) . ' ' . ChargePlannerFormat::when($cutUntil, $now)
                . ' (' . __('choix Telegram', __FILE__) . ') — ' . $decision['reason'];
            // Un départ prévu pendant la coupure est repoussé à sa fin ; un départ
            // plus tardif (ex. dimanche soir pour lundi 7h) reste affiché tel quel.
            if ($decision['start'] === null || (int) $decision['start'] < $cutUntil) {
                $decision['start_text'] = ChargePlannerFormat::when($cutUntil, $now);
            }
        }

        // Débranchée : plus de maintien du secteur.
        if (!$connected && (string) $this->getCache('hold_kind', '') !== '') {
            $this->setHold('', 0);
        }

        // Fin d'une charge pour objectif (décision du moteur, avant maintien).
        $engineMode = $decision['mode'];
        $endExtra = null;
        if ($engineMode === 'Normal' && $connected && $decision['source'] === 'objective') {
            $this->setCache('charging_deadline', (int) $decision['deadline']);
            $this->setCache('charging_target', (float) $decision['target']);
        } elseif ((int) $this->getCache('charging_deadline', 0) > 0 && $engineMode !== 'Normal') {
            $doneDeadline = (int) $this->getCache('charging_deadline', 0);
            $doneTarget = (float) $this->getCache('charging_target', 0);
            $this->setCache('charging_deadline', 0);
            $after = $this->precondAfter();
            if ($this->precondEnabled() && $connected && $soc !== null && (float) $soc >= $doneTarget - 1
                && $now < $doneDeadline + $after) {
                if ($doneTarget >= 100) {
                    $this->setHold('full', $doneDeadline + $after);
                    $endExtra = sprintf(__('La borne reste en Normal jusqu\'à %s : le préchauffage se fera sur le secteur.', __FILE__),
                        ChargePlannerFormat::when($doneDeadline + $after, $now, true));
                } else {
                    $endExtra = sprintf(__('La borne repasse en Eco, puis en Normal de %s à %s pour le préchauffage.', __FILE__),
                        ChargePlannerFormat::when($doneDeadline - $this->precondBefore(), $now, true),
                        date('G\hi', $doneDeadline + $after));
                }
            }
        }

        // Maintien du secteur pour le préchauffage.
        if ($decision['mode'] !== 'Normal') {
            $hold = $this->precondHold($connected, $now, $cutUntil);
            if ($hold !== null) {
                $decision['mode'] = 'Normal';
                $decision['source'] = 'hold';
                $decision['reason'] = $hold[0] . ' — ' . $decision['reason'];
                $decision['start_text'] = $hold[1];
            }
        }

        $pilot = $this->getCmd(null, 'pilot');
        $pilotOn = !is_object($pilot) || (int) $pilot->execCmd() !== 0;
        $reason = $decision['reason'];
        $wanted = $decision['mode'];

        // Plan à ne pas reforcer après une reprise en main manuelle.
        $planKey = $decision['source'] . '@' . ($decision['source'] === 'boost' ? $boostStart : $decision['objective_text']);
        $override = (string) $this->getCache('override', '');
        if ($wanted !== 'Normal') {
            $this->setCache('override', '');
            $override = '';
        }

        $current = $this->readBorneMode();
        if (!$pilotOn) {
            $reason = __('Pilotage automatique désactivé', __FILE__) . ' — ' . $reason;
        } elseif (!$connected) {
            $this->releaseControl(true, 'voiture débranchée');
            $reason = __('Voiture non branchée', __FILE__) . ($reason !== '' ? ' — ' . $reason : '');
            $wanted = 'Eco';
        } elseif ($wanted === 'Normal') {
            if ((int) $this->getCache('owned', 0) === 1 && $current !== null && $current !== (string) $this->getCache('set_mode', '')) {
                // Quelqu'un a changé le mode pendant notre charge : on s'efface.
                $this->setCache('owned', 0);
                $this->setCache('latched', 0);
                $this->setCache('override', $planKey);
                $override = $planKey;
                log::add('ChargePlanner', 'info', $this->getHumanName() . ' : mode changé à la main, le plugin rend la main');
            }
            if ($override === $planKey) {
                $reason = __('Mode choisi à la main, plan suspendu', __FILE__) . ' — ' . $reason;
                $wanted = $current ?? 'Eco';
            } elseif ($current === 'Normal' && (int) $this->getCache('owned', 0) !== 1) {
                // Déjà en Normal par choix de l'utilisateur : on ne s'approprie rien.
            } else {
                if ((int) $this->getCache('owned', 0) !== 1) {
                    $this->setCache('restore_mode', $current ?? 'Eco');
                }
                if ($current !== 'Normal' && $this->setBorneMode('Normal', $reason) && !$simulation) {
                    $this->setCache('owned', 1);
                    $this->setCache('set_mode', 'Normal');
                }
            }
            $this->setCache('latched', $decision['source'] === 'objective' ? (int) $decision['deadline'] : 0);
        } else {
            $this->releaseControl(true, $reason);
            $this->setCache('latched', 0);
        }

        if ($simulation) {
            $reason = '[Observation] ' . $reason;
        }

        // Mise à jour des infos.
        $this->checkAndUpdateCmd('decision', $wanted);
        $this->checkAndUpdateCmd('reason', $reason);
        $this->checkAndUpdateCmd('objective', $decision['objective_text'] !== '' ? $decision['objective_text'] : '—');
        $this->checkAndUpdateCmd('start', $decision['start_text'] !== '' ? $decision['start_text'] : '—');
        $this->checkAndUpdateCmd('need', $decision['need_kwh']);
        $this->checkAndUpdateCmd('estimate', ($wanted === 'Normal' && $connected) ? $this->estimateBeforeCut($soc, $decision, $now) : '—');
        if ($soc !== null) {
            $this->checkAndUpdateCmd('soc', $soc);
        }
        $boostStart = (int) $this->getCache('boost_start', 0);
        $this->checkAndUpdateCmd('boost', $boostStart > 0 ? 1 : 0);
        if ($boostStart === 0) {
            $boostText = __('Aucun', __FILE__);
        } elseif ($now >= $boostStart) {
            $boostText = __('En cours', __FILE__);
        } else {
            $boostText = __('Programmé', __FILE__) . ' ' . ChargePlannerFormat::when($boostStart, $now);
        }
        $this->checkAndUpdateCmd('boost_text', $boostText);
        $this->checkAndUpdateCmd('borne', self::borneName($borne));

        // Suivi de la charge forcée : alerte si elle ne finira pas en jour creux.
        if ($wanted === 'Normal' && $connected && !$simulation && $decision['source'] === 'objective') {
            if ((int) $this->getCache('normal_since', 0) === 0) {
                $this->setCache('normal_since', $now);
            }
            try {
                $this->checkShortfall($decision, $now, $calendar, $engine);
            } catch (Throwable $e) {
                log::add('ChargePlanner', 'warning', $this->getHumanName() . ' : alerte impossible : ' . $e->getMessage());
            }
        } else {
            $this->setCache('normal_since', 0);
        }

        // Fin de charge pour un objectif : prévenir une fois l'objectif atteint.
        if ($wanted === 'Normal' && $connected && $decision['source'] === 'objective') {
            $this->setCache('obj_charging', 1);
        } elseif ((int) $this->getCache('obj_charging', 0) === 1 && $engineMode !== 'Normal') {
            $this->setCache('obj_charging', 0);
            if ($connected && in_array($decision['source'], array('none', 'hold'), true) && (float) $decision['need_kwh'] <= 0 && !empty($decision['deadline'])) {
                $this->notifyEnd($soc, $now, 'objective', $decision, (string) $endExtra);
            }
        }

        // Rappel : voiture pas branchée alors qu'une charge en jour creux est prévue.
        if (!$simulation && $pilotOn) {
            try {
                $this->checkPlugReminder($decision, $connected, $now, $calendar, $engine);
            } catch (Throwable $e) {
                log::add('ChargePlanner', 'warning', $this->getHumanName() . ' : rappel impossible : ' . $e->getMessage());
            }
        }

        log::add('ChargePlanner', 'debug', $this->getHumanName() . ' : borne=' . $borne . ' branchée=' . ($connected ? 1 : 0)
            . ' statut=' . var_export($statusId, true) . ' soc=' . var_export($soc, true) . ' mode=' . var_export($current, true)
            . ' décision=' . $wanted . ' (' . $decision['source'] . ') ' . $reason);
        return $decision;
    }
}

class ChargePlannerCmd extends cmd {
    public function execute($_options = array()) {
        if ($this->getType() !== 'action') {
            return;
        }
        $eqLogic = $this->getEqLogic();
        if (!is_object($eqLogic)) {
            throw new Exception(__('Équipement ChargePlanner introuvable', __FILE__));
        }
        $options = is_array($_options) ? $_options : array();
        $options['action'] = $this->getLogicalId();
        return $eqLogic->execute($options);
    }
}
