<?php
/**
 * Vérification des factures Pharmanovea
 *
 * Rapproche les factures PrestaShop, les paiements Mollie / PayPal / virement
 * et le total « ventes internet » facturé par la pharmacie.
 *
 * Le module ne modifie jamais les commandes ni les factures : il les lit et
 * écrit uniquement dans ses propres tables (préfixe pharmafact_).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/PfStore.php';
require_once __DIR__ . '/classes/PfEngine.php';
require_once __DIR__ . '/classes/PfImporter.php';
require_once __DIR__ . '/classes/PfMollie.php';
require_once __DIR__ . '/classes/PfReport.php';

class PharmaFactures extends Module
{
    const TAB_CLASS = 'AdminPharmaFactures';

    public function __construct()
    {
        $this->name = 'pharmafactures';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'Pharmanovea';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => '8.99.99'];
        parent::__construct();
        $this->displayName = 'Vérification des factures Pharmanovea';
        $this->description = 'Contrôle mensuel : factures du site, paiements Mollie, PayPal et virement, facture « ventes internet » de la pharmacie, rapport pour le comptable.';
        $this->confirmUninstall = 'Désinstaller le module ? Les paiements et contrôles encodés restent dans la base de données et reviennent si tu le réinstalles.';
    }

    public function install()
    {
        return parent::install() && PfStore::createTables() && $this->installTab();
    }

    /** Les tables sont gardées volontairement : ce sont des données comptables. */
    public function uninstall()
    {
        $id = (int) Tab::getIdFromClassName(self::TAB_CLASS);
        if ($id) {
            $tab = new Tab($id);
            $tab->delete();
        }
        Configuration::deleteByName('PHARMAFACT_MOLLIE_TOKEN');

        return parent::uninstall();
    }

    private function installTab()
    {
        if (Tab::getIdFromClassName(self::TAB_CLASS)) {
            return true;
        }
        $tab = new Tab();
        $tab->active = 1;
        $tab->class_name = self::TAB_CLASS;
        $tab->module = $this->name;
        $tab->id_parent = (int) Tab::getIdFromClassName('AdminParentOrders');
        foreach (Language::getLanguages(false) as $lang) {
            $tab->name[$lang['id_lang']] = 'Vérification factures';
        }

        return $tab->add();
    }

    public function getContent()
    {
        Tools::redirectAdmin($this->context->link->getAdminLink(self::TAB_CLASS));
    }
}
