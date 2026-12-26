<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

class AdminPharmaFacturesController extends ModuleAdminController
{
    private $period;
    private $view;

    public function __construct()
    {
        $this->bootstrap = true;
        parent::__construct();
        $this->meta_title = 'Vérification des factures';
        $period = Tools::getValue('mois');
        $this->period = PfStore::isPeriod($period) ? $period : date('Y-m');
        $view = Tools::getValue('vue');
        $this->view = in_array($view, ['controle', 'paiements', 'commandes', 'import', 'reglages'], true) ? $view : 'controle';
    }

    public function setMedia($isNewTheme = false)
    {
        parent::setMedia($isNewTheme);
        $this->addCSS($this->module->getPathUri() . 'views/css/pharmafactures.css');
    }

    public function initToolbar()
    {
    }

    private function url($view = null, array $extra = [])
    {
        return $this->context->link->getAdminLink('AdminPharmaFactures') . '&'
            . http_build_query(['mois' => $this->period, 'vue' => $view ?: $this->view] + $extra, '', '&');
    }

    private function done($message, $view = null)
    {
        $this->context->cookie->pharmafact_msg = $message;
        $this->context->cookie->write();
        Tools::redirectAdmin($this->url($view));
    }

    // --- Actions ------------------------------------------------------------

    public function postProcess()
    {
        $action = Tools::getValue('pf_action');
        if (!$action) {
            return;
        }
        try {
            if ($action === 'csv' || $action === 'pdf') {
                $this->download($action);
            }
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                return;
            }
            if (!$this->access('edit')) {
                throw new Exception('Ton profil n\'a pas le droit de modifier cette page.');
            }
            $handlers = [
                'month' => 'saveMonth', 'close' => 'closeMonth', 'reopen' => 'reopenMonth', 'adjust' => 'addAdjust', 'adjust_delete' => 'deleteAdjust',
                'payment' => 'savePaymentForm', 'payment_delete' => 'deletePaymentForm', 'link' => 'linkPayment', 'import' => 'importFile',
                'mollie' => 'syncMollie', 'settings' => 'saveSettings',
            ];
            if (isset($handlers[$action])) {
                $this->{$handlers[$action]}();
            }
        } catch (Exception $e) {
            $this->errors[] = Tools::safeOutput($e->getMessage());
        }
    }

    private function mustBeOpen($period)
    {
        if (PfStore::isClosed($period)) {
            throw new Exception('Le mois de ' . PfEngine::monthName($period) . ' est clôturé. Rouvre-le pour le modifier.');
        }
    }

    private function amount($field, $optional = false)
    {
        $raw = trim((string) Tools::getValue($field));
        if ($raw === '' && $optional) {
            return null;
        }
        $v = PfImporter::parseAmount($raw);
        if ($v === null) {
            throw new Exception('Montant illisible : ' . $raw);
        }

        return $v;
    }

    private function saveMonth()
    {
        $this->mustBeOpen($this->period);
        PfStore::saveMonth($this->period, [
            'pharmacy_amount' => $this->amount('pharmacy_amount', true),
            'mollie_invoice' => $this->amount('mollie_invoice', true),
            'note' => trim((string) Tools::getValue('note')),
        ]);
        $this->done('Mois enregistré.');
    }

    private function closeMonth()
    {
        PfStore::saveMonth($this->period, ['closed' => 1]);
        $this->done('Le mois est clôturé. Un paiement qui arrive en retard sera compté dans le mois suivant.');
    }

    private function reopenMonth()
    {
        PfStore::saveMonth($this->period, ['closed' => 0]);
        $this->done('Le mois est rouvert.');
    }

    private function addAdjust()
    {
        $this->mustBeOpen($this->period);
        $label = trim((string) Tools::getValue('label'));
        $amount = $this->amount('amount');
        if ($label === '' || !PfEngine::cents($amount)) {
            throw new Exception('Il faut un libellé et un montant.');
        }
        $target = Tools::getValue('contrepartie');
        if ($target !== '' && $target !== false) {
            if (!PfStore::isPeriod($target) || $target === $this->period) {
                throw new Exception('Mois de contrepartie non valable.');
            }
            $this->mustBeOpen($target);
            // Le même montant dans les deux mois : aucun risque de faute de frappe entre les deux.
            PfStore::addAdjustment($target, $label . ' (de ' . PfEngine::monthName($this->period) . ')', -$amount);
            $label .= ' (vers ' . PfEngine::monthName($target) . ')';
        }
        PfStore::addAdjustment($this->period, $label, $amount);
        $this->done('Régularisation ajoutée.');
    }

    private function deleteAdjust()
    {
        $a = PfStore::getAdjustment((int) Tools::getValue('id'));
        if ($a) {
            $this->mustBeOpen($a['period']);
            PfStore::deleteAdjustment((int) $a['id_adjust']);
        }
        $this->done('Régularisation supprimée.');
    }

    private function savePaymentForm()
    {
        $id = (int) Tools::getValue('id_payment');
        $old = $id ? PfStore::getPayment($id) : null;
        if ($id && !$old) {
            throw new Exception('Ce mouvement n\'existe plus.');
        }
        $provider = Tools::getValue('provider');
        $kind = Tools::getValue('kind');
        $date = Tools::getValue('date_payment');
        $period = Tools::getValue('period') ?: Tools::substr($date, 0, 7);
        $parts = explode('-', (string) $date);
        if (!isset(PfStore::PROVIDERS[$provider]) || !isset(PfStore::KINDS[$kind]) || !PfStore::isPeriod($period)
            || count($parts) !== 3 || !checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
            throw new Exception('Mode, type, date ou mois non valable.');
        }
        if ($old) {
            $this->mustBeOpen($old['period']);
        }
        $this->mustBeOpen($period);
        $amount = $this->amount('amount');
        // À la création, le signe vient du type choisi. En modification, le montant affiché a déjà son signe.
        if (in_array($kind, ['remboursement', 'depense', 'retrait'], true) && (!$old || $old['kind'] !== $kind)) {
            $amount = -abs($amount);
        }
        $idOrder = (int) Tools::getValue('id_order');
        $label = trim((string) Tools::getValue('label'));
        if ($idOrder) {
            $orders = PfStore::getOrders([$idOrder]);
            if (!$orders) {
                throw new Exception('La commande ' . $idOrder . ' n\'existe pas sur le site.');
            }
            if ($label === '') {
                $label = ($kind === 'remboursement' ? 'Remb. ' : '') . $orders[$idOrder]['customer'];
            }
            if (!$old && $kind === 'paiement' && !Tools::getValue('confirmer_double')) {
                $moves = PfStore::getPaymentsByOrder([$idOrder]);
                foreach (isset($moves[$idOrder]) ? $moves[$idOrder] : [] as $m) {
                    if ($m['kind'] === 'paiement') {
                        throw new Exception('La commande ' . $idOrder . ' a déjà un paiement de ' . PfEngine::euro(PfEngine::cents($m['amount'])) . ' (' . PfStore::PROVIDERS[$m['provider']] . ', ' . PfEngine::monthName($m['period']) . '). Coche « Deuxième paiement » si le client a vraiment payé deux fois.');
                    }
                }
            }
        }
        $ok = PfStore::savePayment([
            'provider' => $provider, 'kind' => $kind, 'id_order' => $idOrder, 'label' => $label, 'date_payment' => $date, 'period' => $period,
            'amount' => $amount, 'fee' => (float) $this->amount('fee', true), 'external_ref' => $old ? $old['external_ref'] : '',
        ], $id);
        if (!$ok) {
            throw new Exception('L\'enregistrement a échoué.');
        }
        $this->done($id ? 'Mouvement modifié.' : 'Mouvement ajouté.', 'paiements');
    }

    private function deletePaymentForm()
    {
        $p = PfStore::getPayment((int) Tools::getValue('id_payment'));
        if ($p) {
            $this->mustBeOpen($p['period']);
            PfStore::deletePayment((int) $p['id_payment']);
        }
        $this->done('Mouvement supprimé.', 'paiements');
    }

    private function linkPayment()
    {
        $p = PfStore::getPayment((int) Tools::getValue('id_payment'));
        $idOrder = (int) Tools::getValue('id_order');
        if (!$p || !PfStore::getOrders([$idOrder])) {
            throw new Exception('Commande ' . $idOrder . ' introuvable sur le site.');
        }
        $this->mustBeOpen($p['period']);
        $p['id_order'] = $idOrder;
        PfStore::savePayment($p, (int) $p['id_payment']);
        $this->done('Paiement associé à la commande ' . $idOrder . '.');
    }

    private function importFile()
    {
        $f = isset($_FILES['fichier']) ? $_FILES['fichier'] : null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            throw new Exception('Aucun fichier reçu, ou fichier trop lourd.');
        }
        $importer = new PfImporter();
        $this->done($this->describe($importer->importFile($f['tmp_name'])), 'import');
    }

    private function syncMollie()
    {
        $token = Configuration::get('PHARMAFACT_MOLLIE_TOKEN');
        if (!$token) {
            throw new Exception('Encode d\'abord le jeton Mollie dans les réglages.');
        }
        $this->mustBeOpen($this->period);
        $mollie = new PfMollie($token);
        $this->done($this->describe($mollie->sync($this->period, new PfImporter())), 'import');
    }

    private function describe(array $r)
    {
        $s = 'Fichier ' . $r['format'] . ' : ' . $r['added'] . ' ligne(s) ajoutée(s), ' . $r['known'] . ' déjà connue(s), ' . $r['completed'] . ' ligne(s) encodée(s) à la main complétée(s).';
        if ($r['unmatched']) {
            $s .= ' ' . $r['unmatched'] . ' à associer à une commande dans l\'onglet Contrôle.';
        }
        if ($r['moved']) {
            $s .= ' ' . $r['moved'] . ' comptée(s) dans le mois suivant car leur mois est clôturé.';
        }
        if ($r['skipped']) {
            $s .= ' ' . count($r['skipped']) . ' non importée(s) : ' . implode(' ; ', array_slice($r['skipped'], 0, 8)) . '.';
        }

        // Le message passe par le cookie : on limite sa taille.
        return Tools::substr($s . ' ' . implode(' ', $r['warnings']), 0, 1200);
    }

    private function saveSettings()
    {
        foreach (PfStore::PROVIDERS as $key => $unused) {
            Configuration::updateValue('PHARMAFACT_OPEN_' . Tools::strtoupper($key), (float) $this->amount('open_' . $key, true));
        }
        Configuration::updateValue('PHARMAFACT_TOLERANCE', abs((float) $this->amount('tolerance', true)));
        $token = trim((string) Tools::getValue('mollie_token'));
        if (Tools::getValue('mollie_token_delete')) {
            Configuration::deleteByName('PHARMAFACT_MOLLIE_TOKEN');
        } elseif ($token !== '') {
            if (strncmp($token, 'access_', 7) !== 0) {
                throw new Exception('Le jeton doit commencer par « access_ ». Une clé API live_ ne donne pas accès aux frais.');
            }
            Configuration::updateValue('PHARMAFACT_MOLLIE_TOKEN', pSQL($token));
        }
        $this->done('Réglages enregistrés.');
    }

    private function download($format)
    {
        $r = PfEngine::compute($this->period);
        $out = $format === 'pdf' ? PfReport::pdf($r) : PfReport::csv($r);
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: ' . ($format === 'pdf' ? 'application/pdf' : 'text/csv; charset=utf-8'));
        header('Content-Disposition: attachment; filename="ventes-internet-' . $this->period . '.' . $format . '"');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . strlen($out));
        echo $out;
        exit;
    }

    // --- Affichage ----------------------------------------------------------

    public function initContent()
    {
        parent::initContent();
        if (!empty($this->context->cookie->pharmafact_msg)) {
            $this->confirmations[] = Tools::safeOutput($this->context->cookie->pharmafact_msg);
            unset($this->context->cookie->pharmafact_msg);
        }

        $r = PfEngine::compute($this->period);
        $balances = [];
        foreach (PfStore::PROVIDERS as $key => $unused) {
            $balances[$key] = PfEngine::cents(PfStore::getBalance($key, $this->period));
        }
        $edit = null;
        if ($this->view === 'paiements') {
            $edit = PfStore::getPayment((int) Tools::getValue('modifier')) ?: $this->prefill();
        }
        $links = [];
        foreach (['controle', 'paiements', 'commandes', 'import', 'reglages'] as $v) {
            $links[$v] = $this->url($v);
        }
        $months = [];
        for ($i = -12; $i <= 12; ++$i) {
            $p = PfStore::shiftPeriod($this->period, $i);
            $months[$p] = PfEngine::monthName($p);
        }
        $open = [];
        foreach (PfStore::PROVIDERS as $key => $unused) {
            $open[$key] = (float) Configuration::get('PHARMAFACT_OPEN_' . Tools::strtoupper($key));
        }
        $this->context->smarty->assign([
            'r' => $r,
            'view' => $this->view,
            'period' => $this->period,
            'month_name' => PfEngine::monthName($this->period),
            'months' => $months,
            'prev_url' => $this->monthUrl(-1),
            'next_url' => $this->monthUrl(1),
            'links' => $links,
            'self_url' => $this->url(),
            'base_url' => $this->context->link->getAdminLink('AdminPharmaFactures'),
            'csv_url' => $this->url(null, ['pf_action' => 'csv']),
            'pdf_url' => $this->url(null, ['pf_action' => 'pdf']),
            'order_url' => $this->context->link->getAdminLink('AdminOrders') . '&vieworder&id_order=',
            'provider_names' => PfStore::PROVIDERS,
            'kind_names' => PfStore::KINDS,
            'balances' => $balances,
            'edit' => $edit,
            'closed' => (bool) $r['month']['closed'],
            'can_edit' => $this->access('edit') && !$r['month']['closed'],
            'has_token' => (bool) Configuration::get('PHARMAFACT_MOLLIE_TOKEN'),
            'open_balances' => $open,
            'tolerance' => PfEngine::tolerance(),
        ]);
        $this->content .= $this->context->smarty->fetch(_PS_MODULE_DIR_ . 'pharmafactures/views/templates/admin/page.tpl');
        $this->context->smarty->assign('content', $this->content);
    }

    private function monthUrl($shift)
    {
        return $this->context->link->getAdminLink('AdminPharmaFactures') . '&mois=' . PfStore::shiftPeriod($this->period, $shift) . '&vue=' . $this->view;
    }

    /** Formulaire prérempli, depuis une commande sans paiement. */
    private function prefill()
    {
        $d = [
            'id_payment' => 0, 'provider' => 'mollie', 'kind' => 'paiement', 'id_order' => '', 'label' => '', 'fee' => '', 'amount' => '', 'external_ref' => '',
            'date_payment' => $this->period === date('Y-m') ? date('Y-m-d') : $this->period . '-01', 'period' => $this->period,
        ];
        $id = (int) Tools::getValue('commande');
        $orders = $id ? PfStore::getOrders([$id]) : [];
        if ($orders) {
            $o = $orders[$id];
            $module = Tools::strtolower($o['module'] . ' ' . $o['payment']);
            $d['provider'] = strpos($module, 'paypal') !== false ? 'paypal' : (strpos($module, 'wire') !== false || strpos($module, 'virement') !== false ? 'virement' : 'mollie');
            $d['id_order'] = $id;
            $d['label'] = $o['customer'];
            $d['amount'] = $o['total_order'];
            $d['date_payment'] = Tools::substr($o['date_add'], 0, 10);
        }

        return $d;
    }
}
