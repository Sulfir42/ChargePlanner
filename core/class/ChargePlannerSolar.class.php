<?php
/* This file is part of Jeedom.
 *
 * Plugin Name: ChargePlanner
 *
 * Fenêtre « solaire utile » : quand le soleil peut encore aider la charge Eco.
 * Sert au départ anticipé en jour creux : le prix y est le même toute la
 * journée, attendre ne se justifie que si le solaire peut encore faire une
 * partie du travail.
 */

class ChargePlannerSolar {

    /**
     * Fenêtre utile d'un jour : [lever + marge, coucher - marge], ou null si
     * elle est vide (jours très courts avec une grande marge).
     */
    public static function window($dayTs, $lat, $lon, $marginMin) {
        $noon = mktime(12, 0, 0, (int) date('n', $dayTs), (int) date('j', $dayTs), (int) date('Y', $dayTs));
        $info = date_sun_info($noon, (float) $lat, (float) $lon);
        if (!is_array($info) || !is_int($info['sunrise'] ?? null) || !is_int($info['sunset'] ?? null)) {
            return null; // nuit ou jour polaires : pas de cas en France
        }
        $from = $info['sunrise'] + $marginMin * 60;
        $to = $info['sunset'] - $marginMin * 60;
        if ($to <= $from) {
            return null;
        }
        return array('from' => $from, 'to' => $to, 'noon' => (int) $info['transit']);
    }

    /**
     * Prochain moment où le solaire peut aider (maintenant s'il aide déjà).
     *
     * @param int        $now
     * @param float      $lat, $lon
     * @param int        $marginMin  marge après le lever / avant le coucher
     * @param bool       $weakAfternoon vrai si la production est restée sous le
     *                   seuil depuis 30 min, après le midi solaire : la journée
     *                   est perdue pour le solaire (temps gris d'hiver)
     */
    public static function nextUseful($now, $lat, $lon, $marginMin, $weakAfternoon = false) {
        for ($i = 0; $i <= 3; $i++) {
            $day = mktime(12, 0, 0, (int) date('n', $now), (int) date('j', $now) + $i, (int) date('Y', $now));
            $w = self::window($day, $lat, $lon, $marginMin);
            if ($w === null) {
                continue;
            }
            if ($i === 0) {
                if ($now < $w['from']) {
                    return $w['from'];
                }
                if ($now < $w['to'] && !($weakAfternoon && $now >= $w['noon'])) {
                    return $now;
                }
                continue; // fenêtre du jour passée ou journée perdue
            }
            return $w['from'];
        }
        return $now + 86400;
    }
}
