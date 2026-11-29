<?php
/* This file is part of Jeedom.
 *
 * Plugin Name: ChargePlanner
 *
 * Attente d'une réponse Telegram en arrière-plan : lancé à l'envoi d'une
 * question, il surveille la réponse toutes les 2 s pour l'appliquer tout de
 * suite (sinon le cron du plugin ne la verrait qu'à la minute suivante).
 * Il s'arrête dès la réponse traitée, à l'échéance, ou si une nouvelle
 * question le remplace.
 */
require_once __DIR__ . '/../../../../core/php/console.php';
require_once __DIR__ . '/../../../../core/php/core.inc.php';
require_once __DIR__ . '/../class/ChargePlanner.class.php';

$token = (string) init('token');
$until = (int) init('until');
set_time_limit(max(60, $until - time() + 60));
while (time() < $until) {
    if ((string) config::byKey('ask_token', 'ChargePlanner', '') !== $token) {
        exit(0); // une nouvelle question a pris le relais
    }
    if (trim((string) scenario::getData(ChargePlanner::ASK_KEY)) !== '') {
        try {
            ChargePlanner::handleAnswers(time());
        } catch (Throwable $e) {
            log::add('ChargePlanner', 'error', 'Réponse Telegram : ' . $e->getMessage());
        }
        exit(0);
    }
    sleep(2);
}
