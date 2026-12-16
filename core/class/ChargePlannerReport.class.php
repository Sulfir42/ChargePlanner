<?php
/* This file is part of Jeedom.
 *
 * Plugin Name: ChargePlanner
 *
 * Suivi « site », appelé chaque minute par le cron du plugin :
 *  - comptage de l'énergie des bornes par voiture (jour creux, heures pleines,
 *    solaire) et bilan hebdomadaire sur Telegram avec le coût ;
 *  - alerte quand une Wallbox ne donne plus de nouvelles ;
 *  - info « soleil » (jour / nuit) pour la tuile.
 */

class ChargePlannerReport {

    const CACHE = 'energy_report';

    /* ------------------------------------------------------------------ */
    /* Comptage                                                            */
    /* ------------------------------------------------------------------ */

    /** Voiture sur la borne $i (fiche dont la borne du jour est $i), ou « Borne $i ». */
    public static function vehicleOnBorne($i) {
        foreach (eqLogic::byType('ChargePlanner', true) as $eq) {
            if ($eq->getPlannerType() === 'vehicule' && $eq->currentBorne() === (int) $i) {
                return $eq->getName();
            }
        }
        return ChargePlanner::borneName($i);
    }

    /**
     * Ajoute l'énergie depuis le dernier passage. Le solaire est attribué
     * d'abord à la maison : la part solaire des voitures est ce qu'elles tirent
     * au-delà de ce qui vient du réseau.
     */
    public static function account($pilotage, $now, $calendar) {
        $data = $pilotage->getCache(self::CACHE, array());
        if (!is_array($data) || !isset($data['since'])) {
            $data = array('since' => $now, 'last' => $now, 'cars' => array());
        }
        $dt = $now - (int) $data['last'];
        $data['last'] = $now;
        if ($dt <= 0 || $dt > 600) {
            $pilotage->setCache(self::CACHE, $data); // trou (redémarrage…) : on ne compte pas
            return $data;
        }
        $powers = array();
        $total = 0.0;
        foreach (ChargePlanner::BORNES as $i) {
            $w = ChargePlanner::readCmdValue(ChargePlanner::globalConfig('borne' . $i . '_pince', ''));
            $w = is_numeric($w) ? max(0.0, (float) $w) : 0.0;
            if ($w < 100) {
                $w = 0.0; // veille de la borne
            }
            $powers[$i] = $w;
            $total += $w;
        }
        if ($total <= 0) {
            $pilotage->setCache(self::CACHE, $data);
            return $data;
        }
        $grid = ChargePlanner::readCmdValue(ChargePlanner::globalConfig('conso_edf', ''));
        $grid = is_numeric($grid) ? max(0.0, (float) $grid) : $total;
        $solarShare = max(0.0, $total - $grid) / $total;
        $offpeak = $calendar->isOffPeakDay($now);
        foreach ($powers as $i => $w) {
            if ($w <= 0) {
                continue;
            }
            $kwh = $w * $dt / 3600000;
            $name = self::vehicleOnBorne($i);
            if (!isset($data['cars'][$name])) {
                $data['cars'][$name] = array('offpeak' => 0.0, 'full' => 0.0, 'solar' => 0.0);
            }
            $data['cars'][$name]['solar'] += $kwh * $solarShare;
            $data['cars'][$name][$offpeak ? 'offpeak' : 'full'] += $kwh * (1 - $solarShare);
        }
        $pilotage->setCache(self::CACHE, $data);
        return $data;
    }

    /* ------------------------------------------------------------------ */
    /* Bilan                                                               */
    /* ------------------------------------------------------------------ */

    public static function fmt($v, $dec = 1) {
        return str_replace('.', ',', (string) round((float) $v, $dec));
    }

    public static function money($v) {
        return number_format((float) $v, 2, ',', ' ') . ' €';
    }

    /** Texte du bilan pour les données accumulées. */
    public static function text(array $data, $now) {
        $pOff = (float) ChargePlanner::globalConfig('price_offpeak', 0.17);
        $pFull = (float) ChargePlanner::globalConfig('price_full', 0.21);
        $lines = array('📊 Recharges du ' . date('d/m', (int) $data['since']) . ' au ' . date('d/m', $now));
        $totalKwh = 0.0;
        $totalCost = 0.0;
        $totalRef = 0.0;
        foreach ((array) $data['cars'] as $name => $c) {
            $kwh = $c['offpeak'] + $c['full'] + $c['solar'];
            if ($kwh < 0.1) {
                continue;
            }
            $cost = $c['offpeak'] * $pOff + $c['full'] * $pFull;
            $totalKwh += $kwh;
            $totalCost += $cost;
            $totalRef += $kwh * $pFull;
            $lines[] = '• ' . $name . ' : ' . self::fmt($kwh) . ' kWh — ' . self::money($cost)
                . ' (jour creux ' . self::fmt($c['offpeak']) . ', heures pleines ' . self::fmt($c['full'])
                . ', solaire ' . self::fmt($c['solar']) . ')';
        }
        if ($totalKwh < 0.1) {
            $lines[] = 'Aucune recharge cette semaine.';
            return implode("\n", $lines);
        }
        $lines[] = 'Total : ' . self::fmt($totalKwh) . ' kWh — ' . self::money($totalCost)
            . ', soit ' . self::money(max(0, $totalRef - $totalCost)) . ' d\'économie par rapport au tout en heures pleines.';
        return implode("\n", $lines);
    }

    /** Envoie le bilan au jour et à l'heure configurés, une fois par semaine. */
    public static function weekly($pilotage, $now) {
        if ((int) ChargePlanner::globalConfig('report_enabled', 1) !== 1) {
            return;
        }
        $day = (int) ChargePlanner::globalConfig('report_day', 7);
        list($h, $m) = ChargePlannerCalendar::parseTime((string) ChargePlanner::globalConfig('report_time', '20:00'));
        $at = mktime($h, $m, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        if ((int) date('N', $now) !== $day || $now < $at || $now > $at + 3600) {
            return;
        }
        $week = date('o-W', $now);
        if ((string) $pilotage->getCache('report_week', '') === $week) {
            return;
        }
        $pilotage->setCache('report_week', $week);
        $data = $pilotage->getCache(self::CACHE, array());
        if (!is_array($data) || !isset($data['since'])) {
            return;
        }
        ChargePlanner::notify(self::text($data, $now));
        $pilotage->setCache(self::CACHE, array('since' => $now, 'last' => $now, 'cars' => array()));
        log::add('ChargePlanner', 'info', 'Bilan hebdomadaire envoyé');
    }

    /* ------------------------------------------------------------------ */
    /* Wallbox muette                                                      */
    /* ------------------------------------------------------------------ */

    public static function staleCheck($pilotage, $now) {
        if (!ChargePlanner::isActive()) {
            return; // en observation, le plugin ne rafraîchit pas les bornes
        }
        $limit = max(5, (int) ChargePlanner::globalConfig('stale_min', 30)) * 60;
        foreach (ChargePlanner::BORNES as $i) {
            $cmd = ChargePlanner::resolveCmd(ChargePlanner::globalConfig('borne' . $i . '_status', ''));
            if (!is_object($cmd)) {
                continue;
            }
            $date = strtotime((string) $cmd->getCollectDate());
            if ($date === false || $date <= 0) {
                continue;
            }
            $key = 'stale_alert_' . $i;
            $alerted = (int) $pilotage->getCache($key, 0) === 1;
            if ($now - $date > $limit) {
                if (!$alerted) {
                    $pilotage->setCache($key, 1);
                    $msg = '⚠️ ' . ChargePlanner::borneName($i) . ' ne donne plus de nouvelles depuis '
                        . round(($now - $date) / 60) . ' min (dernière mise à jour ' . ChargePlannerFormat::when($date, $now, true)
                        . '). Le pilotage ne voit plus son état : vérifier la borne ou le plugin myWallBox.';
                    log::add('ChargePlanner', 'warning', $msg);
                    ChargePlanner::notify($msg);
                }
            } elseif ($alerted) {
                $pilotage->setCache($key, 0);
                log::add('ChargePlanner', 'info', ChargePlanner::borneName($i) . ' répond de nouveau');
                ChargePlanner::notify('✅ ' . ChargePlanner::borneName($i) . ' répond de nouveau.');
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* Borne verrouillée avec une voiture branchée                          */
    /* ------------------------------------------------------------------ */

    /** Statut Wallbox « verrouillée, voiture branchée » : la voiture ne peut pas charger. */
    const STATUS_LOCKED_CAR = 210;

    /** Statuts Wallbox « en charge ». */
    const STATUS_CHARGING = array(193, 194, 195);
    /** Voiture branchée mais pas en charge (programmée, en pause, en attente). */
    const STATUS_CAR_IDLE = array(177, 178, 179, 180, 181, 182, 183, 184, 185, 186, 187, 188, 189);

    /** Borne verrouillée avec une voiture branchée qui ne charge pas. */
    public static function lockedNotCharging($i) {
        $status = ChargePlanner::readCmdValue(ChargePlanner::globalConfig('borne' . $i . '_status', ''));
        if (!is_numeric($status)) {
            return false;
        }
        if ((int) $status === self::STATUS_LOCKED_CAR) {
            return true;
        }
        if (!in_array((int) $status, self::STATUS_CAR_IDLE, true)) {
            return false;
        }
        $lock = ChargePlanner::readCmdValue(ChargePlanner::globalConfig('borne' . $i . '_lock', ''));
        return is_numeric($lock) && (int) $lock === 1;
    }

    /** La borne est en mode Normal (le plugin veut charger). */
    private static function borneWantsCharge($i) {
        $borne = ChargePlannerSite::borneEq($i);
        return is_object($borne) && trim((string) $borne->cmdValue('mode', '')) === 'Normal';
    }

    /**
     * Voiture branchée sur une borne verrouillée depuis quelques minutes :
     * propose de la déverrouiller (une fois par branchement).
     */
    public static function lockCheck($pilotage, $now) {
        if (!ChargePlanner::isActive() || (int) ChargePlanner::globalConfig('notify_lock', 1) !== 1) {
            return;
        }
        $delay = max(1, (int) ChargePlanner::globalConfig('lock_min', 5)) * 60;
        foreach (ChargePlanner::BORNES as $i) {
            $status = ChargePlanner::readCmdValue(ChargePlanner::globalConfig('borne' . $i . '_status', ''));
            $sinceKey = 'lock_car_since_' . $i;
            $askedKey = 'lock_car_asked_' . $i;
            // 210 : branchée sur une borne verrouillée. Session en pause / en attente
            // sur une borne verrouillée : bloquant seulement si le plugin veut charger.
            $blocked = is_numeric($status) && ((int) $status === self::STATUS_LOCKED_CAR
                || (self::lockedNotCharging($i) && self::borneWantsCharge($i)));
            if (!$blocked) {
                if ((int) $pilotage->getCache($sinceKey, 0) !== 0) {
                    $pilotage->setCache($sinceKey, 0);
                    $pilotage->setCache($askedKey, 0);
                }
                continue;
            }
            $since = (int) $pilotage->getCache($sinceKey, 0);
            if ($since === 0) {
                $pilotage->setCache($sinceKey, $now);
                continue;
            }
            if ($now - $since < $delay || (int) $pilotage->getCache($askedKey, 0) === 1) {
                continue;
            }
            $pilotage->setCache($askedKey, 1);
            $name = ChargePlanner::borneName($i);
            $unlock = 'Déverrouiller ' . $name;
            $keep = 'Laisser verrouillée';
            config::save('ask_map', json_encode(array('map' => array($unlock => 'unlock' . $i, $keep => 'none'), 'run_end' => 0)), 'ChargePlanner');
            $msg = (int) $status === self::STATUS_LOCKED_CAR
                ? '🔒 ' . $name . ' est verrouillée alors qu\'une voiture est branchée depuis ' . round(($now - $since) / 60)
                    . ' min : elle ne peut pas charger. Déverrouiller la borne ?'
                : '🔒 ' . $name . ' est verrouillée : la charge en pause ne peut pas reprendre (depuis ' . round(($now - $since) / 60)
                    . ' min). Déverrouiller la borne ?';
            log::add('ChargePlanner', 'info', $msg);
            ChargePlanner::notify($msg, array($unlock, $keep), $now + 7200, $now);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Jour / nuit                                                         */
    /* ------------------------------------------------------------------ */

    public static function isDaylight($now) {
        $lat = (float) ChargePlanner::globalConfig('latitude', config::byKey('info::latitude', 'core', 49.2));
        $lon = (float) ChargePlanner::globalConfig('longitude', config::byKey('info::longitude', 'core', -0.24));
        $w = ChargePlannerSolar::window($now, $lat, $lon, 0);
        return $w !== null && $now >= $w['from'] && $now < $w['to'];
    }

    /** Tout le suivi de la minute. */
    public static function minute($now) {
        $pilotage = ChargePlannerSite::pilotageEq();
        if (!is_object($pilotage)) {
            return;
        }
        $calendar = ChargePlanner::buildCalendar();
        self::account($pilotage, $now, $calendar);
        self::weekly($pilotage, $now);
        self::staleCheck($pilotage, $now);
        self::lockCheck($pilotage, $now);
        $pilotage->checkAndUpdateCmd('soleil', self::isDaylight($now) ? 1 : 0);
    }
}
