<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/** 1.1.0 : plus de connexion à Mollie ni de contrôle des soldes ; écart normal porté à 2 €. */
function upgrade_module_1_1_0($module)
{
    foreach (['PHARMAFACT_MOLLIE_TOKEN', 'PHARMAFACT_OPEN_MOLLIE', 'PHARMAFACT_OPEN_PAYPAL', 'PHARMAFACT_OPEN_VIREMENT'] as $key) {
        Configuration::deleteByName($key);
    }
    if ((float) Configuration::get('PHARMAFACT_TOLERANCE') === 1.0) {
        Configuration::updateValue('PHARMAFACT_TOLERANCE', 2);
    }

    return true;
}
