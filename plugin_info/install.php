<?php
require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';
require_once dirname(__FILE__) . '/../core/class/ChargePlanner.class.php';

/**
 * Valeurs par défaut de la configuration globale, préremplies avec les
 * commandes de l'installation (plugin privé). Le plugin démarre en
 * fonctionnement « observation » : il calcule tout mais n'envoie rien aux
 * bornes, le scénario de référence reste aux commandes.
 */
function ChargePlanner_defaults() {
    $defaults = array(
        'fonctionnement' => 'observation',
        'ref_scenario' => 98,
        'reg_interval' => 10,
        'trigger_cmd' => '#[Maison][Mesure - Tableau Maison][Actuel]#',
        // Mesures
        'conso_maison' => '#[Maison][Shelly Pro 3 EM 01][Phase C : Puissance Active]#',
        'conso_edf' => '#[Maison][Shelly Pro 3 EM 01][Phase A : Puissance Active]#',
        'prod_solaire' => '#[Maison][Shelly Pro 3 EM 01][Phase B : Puissance Active]#',
        'soc_batterie' => '#[Maison][Solis][Batterie]#',
        'p_batterie' => '#[Maison][Mesure - Batterie][Actuel]#',
        'prod_pv' => '#[Maison][Mesure - Panneaux Solaire][Actuel]#',
        // Observation : recopie des anciens virtuels
        'obs_mode1_source' => '#[Maison][Wallbox 01 - Mode][Mode]#',
        'obs_mode2_source' => '#[Maison][Wallbox 02 - Mode][Mode]#',
        'obs_prio_source' => '#[Maison][VE - Priorisation][Mode]#',
        // Jours creux / boost
        'boost_time' => '00:05',
        'offpeak_holidays' => 1,
        'offpeak_extra' => '',
    );
    $pinces = array(1 => 'A', 2 => 'B');
    foreach (ChargePlanner::BORNES as $i) {
        $wb = 'Wallbox0' . $i;
        $defaults['borne' . $i . '_name'] = 'Wallbox 0' . $i;
        $defaults['borne' . $i . '_status'] = '#[Maison][' . $wb . '][Statut ID]#';
        $defaults['borne' . $i . '_slider'] = '#[Maison][' . $wb . '][Puissance maximum]#';
        $defaults['borne' . $i . '_toggle'] = '#[Maison][' . $wb . '][Contrôle de la charge]#';
        $defaults['borne' . $i . '_pince'] = '#[Maison][Shelly Pro 3 EM 02][Phase ' . $pinces[$i] . ' : Puissance Active]#';
        $defaults['borne' . $i . '_refresh'] = '#[Maison][' . $wb . '][Rafraîchir]#';
        $defaults['borne' . $i . '_energy'] = '#[Maison][' . $wb . '][Énergie consommée]#';
        $defaults['borne' . $i . '_pmax'] = 7400;
        $defaults['borne' . $i . '_lock'] = '#[Maison][' . $wb . '][Accès borne]#';
        $defaults['borne' . $i . '_lock_toggle'] = '#[Maison][' . $wb . '][Verrouillage Déverrouillage du chargeur]#';
    }
    // Départ anticipé en jour creux et alertes (0.4)
    $defaults['early_start'] = 1;
    $defaults['solar_margin_min'] = 60;
    $defaults['pv_min_w'] = 300;
    $defaults['notify_min_kwh'] = 2;
    $defaults['notify_cmd'] = '#[Maison][Telegram][Sulfir42 - 5544955489]#';
    // Messages et bilan (0.5)
    $defaults['notify_plug'] = 1;
    $defaults['notify_end'] = 1;
    $defaults['report_enabled'] = 1;
    $defaults['plug_time'] = '20:00';
    $defaults['report_day'] = 7;
    $defaults['report_time'] = '20:00';
    $defaults['price_offpeak'] = 0.17;
    $defaults['price_full'] = 0.21;
    $defaults['stale_min'] = 30;
    // Borne verrouillée avec une voiture branchée (0.5.4)
    $defaults['notify_lock'] = 1;
    $defaults['lock_min'] = 5;
    // Préchauffage sur secteur (0.6)
    $defaults['precond_before_min'] = 30;
    $defaults['precond_after_min'] = 30;
    for ($d = 1; $d <= 7; $d++) {
        $defaults['offpeak_day_' . $d] = in_array($d, array(3, 6, 7), true) ? 1 : 0;
    }
    foreach ($defaults as $key => $value) {
        if (config::byKey($key, 'ChargePlanner', '') === '') {
            config::save($key, $value, 'ChargePlanner');
        }
    }
    // Ancienne clé de la 0.1
    config::remove('simulation', 'ChargePlanner');
}

function ChargePlanner_setup() {
    ChargePlanner_defaults();
    ChargePlannerSite::ensureCoreEquipments();
    foreach (eqLogic::byType('ChargePlanner') as $eqLogic) {
        try {
            // Voitures existantes : préchauffage sur secteur activé par défaut (0.6).
            if ($eqLogic->getPlannerType() === 'vehicule' && $eqLogic->getConfiguration('precond_hold', '') === '') {
                $eqLogic->setConfiguration('precond_hold', 1);
                $eqLogic->save(true);
            }
            // 0.6.2 : « Actualiser » de l'équipement constructeur proposé par défaut.
            if ($eqLogic->getPlannerType() === 'vehicule' && $eqLogic->getConfiguration('refresh_cmd', '') === ''
                && $eqLogic->getConfiguration('soc_cmd', '') !== '') {
                try {
                    $socCmd = cmd::byString($eqLogic->getConfiguration('soc_cmd'));
                    $refresh = is_object($socCmd) ? cmd::byEqLogicIdAndLogicalId($socCmd->getEqLogic_id(), 'refresh') : null;
                    $src = is_object($socCmd) ? $socCmd->getEqLogic() : null;
                    // Pas un virtuel : son « Rafraîchir » ne réveille pas la voiture.
                    if (is_object($refresh) && is_object($src) && $src->getEqType_name() !== 'virtual') {
                        $eqLogic->setConfiguration('refresh_cmd', '#' . $refresh->getHumanName() . '#');
                        $eqLogic->save(true);
                    }
                } catch (Exception $e) {
                    // commande batterie introuvable : rien à proposer
                }
            }
            $eqLogic->checkAndCreateCommands();
        } catch (Exception $e) {
            log::add('ChargePlanner', 'warning', 'Mise à jour des commandes impossible pour ' . $eqLogic->getName() . ' : ' . $e->getMessage());
        }
    }
    ChargePlannerSite::setupListener();
}

function ChargePlanner_install() {
    ChargePlanner_setup();
}

function ChargePlanner_update() {
    ChargePlanner_setup();
}

function ChargePlanner_remove() {
    $listener = listener::byClassAndFunction('ChargePlanner', 'onTrigger');
    if (is_object($listener)) {
        $listener->remove();
    }
    // Si le plugin pilotait, on rend la main au scénario de référence.
    if (ChargePlanner::isActive()) {
        ChargePlannerSite::switchMode(false);
    }
}
