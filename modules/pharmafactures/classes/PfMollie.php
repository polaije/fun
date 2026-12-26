<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Récupère les mouvements du solde Mollie, frais compris (API « balance transactions », lecture seule).
 * Demande un jeton d'accès organisation avec la seule permission balances.read.
 */
class PfMollie
{
    const BASE = 'https://api.mollie.com/v2/';
    /** Une carte ou un virement peut arriver sur le solde quelques jours après la commande. */
    const DAYS_AFTER = 10;
    const MAX_PAGES = 60;

    private $token;
    private $base;

    public function __construct($token, $base = self::BASE)
    {
        $this->token = $token;
        $this->base = $base;
    }

    public function sync($period, PfImporter $importer)
    {
        $tz = new DateTimeZone('Europe/Brussels');
        $from = new DateTime($period . '-01 00:00:00', $tz);
        $to = new DateTime(PfStore::shiftPeriod($period, 1) . '-01 00:00:00', $tz);
        $to->modify('+' . self::DAYS_AFTER . ' days');

        $found = [];
        $url = $this->base . 'balances/primary/transactions?limit=250';
        $complete = false;
        for ($page = 0; $page < self::MAX_PAGES && $url; ++$page) {
            $data = $this->get($url);
            $list = isset($data['_embedded']['balance_transactions']) ? $data['_embedded']['balance_transactions'] : [];
            foreach ($list as $t) {
                $at = new DateTime($t['createdAt']);
                if ($at < $from) {
                    $complete = true;
                    break;
                }
                if ($at < $to) {
                    $found[] = [$t, $at->setTimezone($tz)->format('Y-m-d')];
                }
            }
            if ($complete) {
                break;
            }
            $url = isset($data['_links']['next']['href']) ? $data['_links']['next']['href'] : null;
        }
        if (!$complete && $url) {
            throw new Exception('Trop de mouvements Mollie depuis ce mois : rien n\'a été importé.');
        }

        // Du plus ancien au plus récent : un remboursement retrouve ainsi son paiement.
        foreach (array_reverse($found) as $f) {
            $this->storeTransaction($f[0], $f[1], $importer);
        }
        $importer->result['format'] = 'Mollie (automatique)';

        return $importer->result;
    }

    private function storeTransaction(array $t, $date, PfImporter $importer)
    {
        $value = function ($a) {
            return isset($a['value']) ? (float) $a['value'] : 0.0;
        };
        $type = $t['type'];
        $ctx = isset($t['context']) && is_array($t['context']) ? $t['context'] : [];
        // Mollie range parfois le contexte sous le nom du type.
        if (count($ctx) === 1 && is_array(reset($ctx))) {
            $ctx = reset($ctx);
        }
        $ctx += ['paymentId' => '', 'refundId' => '', 'paymentDescription' => '', 'refundDescription' => ''];
        $initial = $value($t['initialAmount']);
        $result = $value($t['resultAmount']);
        if (isset($t['resultAmount']['currency']) && $t['resultAmount']['currency'] !== 'EUR') {
            $importer->result['skipped'][] = $t['id'] . ' : montant en ' . $t['resultAmount']['currency'];

            return;
        }
        if (isset($t['deductionDetails']['fees'])) {
            $fee = -$value($t['deductionDetails']['fees']);
        } else {
            $fee = isset($t['deductions']) ? -$value($t['deductions']) : 0.0;
        }

        $d = ['provider' => 'mollie', 'date_payment' => $date, 'amount' => $initial, 'fee' => $fee, 'external_ref' => $t['id'], 'label' => $ctx['paymentDescription']];
        if (in_array($type, ['payment', 'capture', 'failed-payment'], true)) {
            $d['kind'] = 'paiement';
            $d['external_ref'] = $type === 'payment' && $ctx['paymentId'] ? $ctx['paymentId'] : $t['id'];
        } elseif (in_array($type, ['refund', 'returned-refund', 'chargeback', 'chargeback-reversal'], true)) {
            $d['kind'] = 'remboursement';
            $d['external_ref'] = $type === 'refund' && $ctx['refundId'] ? $ctx['refundId'] : $t['id'];
        } elseif (in_array($type, ['outgoing-transfer', 'outgoing-custom-amount-transfer', 'canceled-transfer', 'returned-transfer', 'incoming-transfer', 'topup', 'balance-topup'], true)) {
            $d['kind'] = 'retrait';
            $d['label'] = 'Retrait Mollie';
        } elseif (preg_match('/fee|invoice|repayment/', $type)) {
            $d = array_merge($d, ['kind' => 'frais', 'amount' => 0, 'fee' => -$result, 'label' => 'Frais Mollie (' . $type . ')']);
        } else {
            $importer->result['skipped'][] = $t['id'] . ' : mouvement « ' . $type . ' » de ' . number_format($result, 2, ',', ' ') . ' €, à vérifier dans Mollie';

            return;
        }

        if ($d['kind'] === 'paiement' || $d['kind'] === 'remboursement') {
            $id = $ctx['paymentId'] ? PfStore::findOrderByTransaction($ctx['paymentId']) : 0;
            if (!$id && $ctx['paymentId'] && ($known = PfStore::findByRef('mollie', $ctx['paymentId']))) {
                $id = (int) $known['id_order'];
            }
            $id = $id ?: PfStore::findOrderInText($ctx['paymentDescription'], $initial);
            $d['id_order'] = $id;
            $orders = $id ? PfStore::getOrders([$id]) : [];
            if ($orders) {
                $o = reset($orders);
                $d['label'] = ($d['kind'] === 'remboursement' ? 'Remb. ' : '') . trim($o['customer']);
                // Le client a payé le jour de la commande, même si Mollie crédite le solde plus tard.
                $ordered = Tools::substr($o['date_add'], 0, 10);
                $late = (strtotime($date) - strtotime($ordered)) / 86400;
                if ($d['kind'] === 'paiement' && $late > 0 && $late <= self::DAYS_AFTER) {
                    $d['date_payment'] = $ordered;
                }
            } elseif ($d['label'] === '') {
                $d['label'] = $ctx['paymentId'];
            }
        }
        $importer->store($d);
    }

    private function get($url)
    {
        // La pagination renvoie des adresses complètes : le jeton ne part que vers Mollie.
        if (strpos($url, $this->base) !== 0) {
            throw new Exception('Adresse Mollie inattendue.');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token, 'Accept: application/hal+json'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new Exception('Mollie ne répond pas : ' . $error);
        }
        $data = json_decode($body, true);
        if ($code === 401 || $code === 403) {
            throw new Exception('Mollie refuse le jeton. Il faut un jeton d\'accès organisation avec la permission « balances.read », pas une clé API live_.');
        }
        if ($code !== 200 || !is_array($data)) {
            throw new Exception('Erreur Mollie ' . $code . (isset($data['detail']) ? ' : ' . $data['detail'] : ''));
        }

        return $data;
    }
}
