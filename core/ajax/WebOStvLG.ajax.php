<?php
require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');

if (!isConnect('admin')) {
    throw new Exception(__('401 - Accès non autorisé', __FILE__));
}
try {

    ajax::init();

    // Bienvenue
    if (init('action') == 'set_version_WebOStvLG') {
        config::save('version_WebOStvLG', init('version_WebOStvLG'), 'WebOStvLG');
        ajax::success();
    }

    // --- Appairage de la TV (code PIN a 8 chiffres affiche par la TV) ---
    if (in_array(init('action'), array('pairStart', 'pairPin', 'pairStatus', 'pairFinish'))) {
        $eqLogic = eqLogic::byId(init('id'));
        if (!is_object($eqLogic) || $eqLogic->getEqType_name() != 'WebOStvLG') {
            throw new Exception(__('Equipement introuvable, enregistrez-le d\'abord', __FILE__));
        }

        if (init('action') == 'pairStart') {
            ajax::success($eqLogic->startPairing());
        }

        if (init('action') == 'pairPin') {
            $eqLogic->submitPin(init('pin'));
            ajax::success();
        }

        if (init('action') == 'pairStatus') {
            ajax::success($eqLogic->pairingStatus());
        }

        // Une fois appairee : recupere modele, version et adresse MAC
        if (init('action') == 'pairFinish') {
            ajax::success(array('refreshed' => $eqLogic->refreshTvInfo()));
        }
    }

    throw new Exception(__('Aucune méthode correspondante à : ', __FILE__) . init('action'));

} catch (Exception $e) {
    ajax::error(displayException($e), $e->getCode());
}
?>

