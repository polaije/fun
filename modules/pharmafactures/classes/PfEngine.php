<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/** Calcul du contrôle mensuel. Tous les totaux sont faits en centimes entiers. */
class PfEngine
{
    public static function cents($v)
    {
        return (int) round(((float) $v) * 100);
    }

    /** Écart accepté avant alerte, en centimes. */
    public static function tolerance()
    {
        $t = Configuration::get('PHARMAFACT_TOLERANCE');

        return self::cents($t === false || $t === null || $t === '' ? 1 : $t);
    }

    public static function compute($period)
    {
        $month = PfStore::getMonth($period);
        $payments = PfStore::getPayments($period);
        $adjustments = PfStore::getAdjustments($period);

        $providers = [];
        foreach (PfStore::PROVIDERS as $key => $name) {
            $providers[$key] = ['name' => $name, 'paiement' => 0, 'remboursement' => 0, 'retrait' => 0, 'depense' => 0, 'frais' => 0, 'fees' => 0, 'count' => 0];
        }
        foreach ($payments as $p) {
            $providers[$p['provider']][$p['kind']] += self::cents($p['amount']);
            $providers[$p['provider']]['fees'] += self::cents($p['fee']);
            if ($p['kind'] === 'paiement') {
                ++$providers[$p['provider']]['count'];
            }
        }

        $site = 0;
        foreach ($providers as $key => $t) {
            $providers[$key]['sales'] = $t['paiement'] + $t['remboursement'];
            $site += $providers[$key]['sales'];
        }
        $adjust = 0;
        foreach ($adjustments as $a) {
            $adjust += self::cents($a['amount']);
        }
        $total = $site + $adjust;
        $pharmacy = $month['pharmacy_amount'] === null ? null : self::cents($month['pharmacy_amount']);
        $diff = $pharmacy === null ? null : $total - $pharmacy;
        $mollieInvoice = $month['mollie_invoice'] === null ? null : self::cents($month['mollie_invoice']);

        $orders = self::reviewOrders($period, $payments);

        $status = 'attente';
        if ($diff !== null) {
            $status = abs($diff) <= self::tolerance() ? 'ok' : 'ecart';
        }

        return [
            'period' => $period,
            'month' => $month,
            'payments' => $payments,
            'adjustments' => $adjustments,
            'providers' => $providers,
            'site' => $site,
            'adjust' => $adjust,
            'total' => $total,
            'pharmacy' => $pharmacy,
            'diff' => $diff,
            'status' => $status,
            'fees' => array_sum(array_column($providers, 'fees')),
            'mollie_invoice' => $mollieInvoice,
            'mollie_diff' => $mollieInvoice === null ? null : $providers['mollie']['fees'] - $mollieInvoice,
            'orders' => $orders['lines'],
            'alerts' => $orders['alerts'],
            'unmatched' => $orders['unmatched'],
            'invoiced' => $orders['invoiced'],
            'hints' => $status === 'ecart' ? self::hints($diff, $payments, $orders['lines'], $adjustments) : [],
        ];
    }

    /** Vérifie chaque commande facturée ou payée pendant le mois. */
    private static function reviewOrders($period, array $payments)
    {
        $invoiced = PfStore::getInvoicedOrders($period);
        $paidIds = [];
        $unmatched = [];
        foreach ($payments as $p) {
            if (!in_array($p['kind'], ['paiement', 'remboursement'], true)) {
                continue;
            }
            if ($p['id_order']) {
                $paidIds[(int) $p['id_order']] = true;
            } else {
                $p['suggestions'] = $p['kind'] === 'paiement' ? PfStore::suggestOrders($p['amount'], $p['date_payment']) : [];
                $unmatched[] = $p;
            }
        }
        $orders = $invoiced + PfStore::getOrders(array_keys(array_diff_key($paidIds, $invoiced)));
        $moves = PfStore::getPaymentsByOrder(array_unique(array_merge(array_keys($orders), array_keys($paidIds))));

        $lines = [];
        $invoicedTotal = 0;
        foreach ($orders as $id => $o) {
            $invoice = self::cents($o['invoice_total']);
            if (isset($invoiced[$id])) {
                $invoicedTotal += $invoice;
            }
            $lines[$id] = self::reviewOrder($period, $id, $o, $invoice, isset($moves[$id]) ? $moves[$id] : []);
        }
        // Paiements liés à un numéro de commande absent du site.
        foreach (array_diff_key($paidIds, $orders) as $id => $unused) {
            $first = $moves[$id][0];
            $lines[$id] = [
                'id_order' => $id, 'customer' => $first['label'], 'invoice_numbers' => '', 'invoice_date' => null, 'module' => '',
                'invoice' => 0, 'paid' => 0, 'refunded' => 0, 'id_customer' => 0,
                'flags' => [['level' => 'danger', 'text' => 'Numéro de commande inconnu sur le site']],
            ];
        }
        self::flagTwinOrders($lines);
        ksort($lines);

        $alerts = array_filter($lines, function ($l) {
            foreach ($l['flags'] as $f) {
                if ($f['level'] !== 'info') {
                    return true;
                }
            }

            return false;
        });

        return ['lines' => $lines, 'alerts' => $alerts, 'unmatched' => $unmatched, 'invoiced' => $invoicedTotal];
    }

    private static function reviewOrder($period, $id, array $o, $invoice, array $moves)
    {
        $paid = $refunded = $count = 0;
        $otherMonths = [];
        foreach ($moves as $m) {
            if ($m['kind'] === 'paiement') {
                $paid += self::cents($m['amount']);
                ++$count;
                if ($m['period'] !== $period) {
                    $otherMonths[$m['period']] = true;
                }
            } elseif ($m['kind'] === 'remboursement') {
                $refunded += self::cents($m['amount']);
            }
        }
        $flags = [];
        $add = function ($level, $text) use (&$flags) {
            $flags[] = ['level' => $level, 'text' => $text];
        };

        if ((int) $o['invoice_count'] > 1) {
            $add('danger', 'Facturée ' . (int) $o['invoice_count'] . ' fois sur le site');
        }
        if (!$o['invoice_count']) {
            $add('danger', 'Payée mais sans facture sur le site');
        }
        if ($count > 1) {
            $add('danger', 'Payée ' . $count . ' fois');
        }
        if (!$count && $o['invoice_count']) {
            $add('danger', 'Facture sans paiement encodé');
        } elseif ($count === 1 && $o['invoice_count'] && $paid !== $invoice) {
            $add('warning', 'Payé ' . self::euro($paid) . ' pour ' . self::euro($invoice) . ' facturés');
        }
        if (-$refunded > $paid && $count) {
            $add('danger', 'Remboursé plus que payé');
        }
        if ($refunded < 0 && !(int) $o['slips']) {
            $add('info', 'Remboursée sans avoir sur le site');
        }
        foreach (array_keys($otherMonths) as $m) {
            $add('info', 'Paiement compté en ' . self::monthName($m));
        }
        if ($o['invoice_date'] && Tools::substr($o['invoice_date'], 0, 7) !== $period) {
            $add('info', 'Facture de ' . self::monthName(Tools::substr($o['invoice_date'], 0, 7)));
        }

        return [
            'id_order' => $id, 'customer' => trim((string) $o['customer']), 'invoice_numbers' => (string) $o['invoice_numbers'],
            'invoice_date' => $o['invoice_date'], 'module' => $o['module'], 'invoice' => $invoice, 'paid' => $paid, 'refunded' => $refunded,
            'id_customer' => (int) $o['id_customer'], 'flags' => $flags,
        ];
    }

    /** Même client, même montant, à 3 jours près et aucune des deux remboursée : commande peut-être passée deux fois. */
    private static function flagTwinOrders(array &$lines)
    {
        $groups = [];
        foreach ($lines as $id => $l) {
            if ($l['id_customer'] && $l['invoice'] > 0 && $l['refunded'] === 0) {
                $groups[$l['id_customer'] . '-' . $l['invoice']][] = $id;
            }
        }
        foreach ($groups as $ids) {
            foreach ($ids as $a) {
                foreach ($ids as $b) {
                    if ($a !== $b && abs(strtotime($lines[$a]['invoice_date']) - strtotime($lines[$b]['invoice_date'])) <= 3 * 86400) {
                        $lines[$a]['flags'][] = ['level' => 'warning', 'text' => 'Même client et même montant que la commande ' . $b];
                    }
                }
            }
        }
    }

    /**
     * Cherche ce qui explique l'écart : une ligne du mois dont le montant est exactement l'écart.
     * $diff > 0 : le site a plus que la pharmacie ; $diff < 0 : la pharmacie a plus que le site.
     */
    private static function hints($diff, array $payments, array $lines, array $adjustments)
    {
        $abs = abs($diff);
        $near = function ($cents) use ($abs) {
            return abs(abs($cents) - $abs) <= 2;
        };
        $hints = [];
        foreach ($payments as $p) {
            $who = trim(($p['id_order'] ? $p['id_order'] . ' ' : '') . $p['label']);
            $c = self::cents($p['amount']);
            if (!$near($c)) {
                continue;
            }
            if ($p['kind'] === 'paiement') {
                $hints[] = $who . ' (' . self::euro($c) . ') : ' . ($diff > 0 ? 'peut-être pas encodée en pharmacie' : 'peut-être encodée deux fois en pharmacie');
            } elseif ($p['kind'] === 'remboursement') {
                $hints[] = 'Remboursement ' . $who . ' (' . self::euro($c) . ') : ' . ($diff < 0 ? 'peut-être pas encodé en pharmacie' : 'peut-être encodé deux fois en pharmacie');
            } else {
                $hints[] = $who . ' (' . self::euro($c) . ') : dépense ou retrait du même montant, à vérifier';
            }
        }
        foreach ($lines as $l) {
            if ($l['invoice'] && $l['paid'] && $near($l['paid'] - $l['invoice'])) {
                $hints[] = 'Commande ' . $l['id_order'] . ' : payé ' . self::euro($l['paid']) . ' pour ' . self::euro($l['invoice']) . ' facturés, la différence correspond à l\'écart';
            } elseif ($l['invoice'] && !$l['paid'] && $diff < 0 && $near($l['invoice'])) {
                $hints[] = 'Commande ' . $l['id_order'] . ' ' . $l['customer'] . ' : facturée sans paiement encodé, du montant de l\'écart';
            }
        }
        foreach ($adjustments as $a) {
            if ($near(self::cents($a['amount']))) {
                $hints[] = 'Régularisation « ' . $a['label'] . ' » (' . self::euro(self::cents($a['amount'])) . ') : du montant de l\'écart';
            }
        }

        return $hints;
    }

    public static function euro($cents)
    {
        return number_format($cents / 100, 2, ',', ' ') . ' €';
    }

    public static function monthName($period)
    {
        $names = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

        return $names[(int) Tools::substr($period, 5, 2) - 1] . ' ' . Tools::substr($period, 0, 4);
    }
}
