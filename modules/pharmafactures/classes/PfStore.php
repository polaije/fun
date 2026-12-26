<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/** Accès aux données : tables du module, et lecture seule des commandes et factures. */
class PfStore
{
    const PROVIDERS = ['mollie' => 'Mollie', 'paypal' => 'PayPal', 'virement' => 'Virement'];
    const KINDS = [
        'paiement' => 'Paiement client',
        'remboursement' => 'Remboursement',
        'retrait' => 'Retrait vers la banque',
        'depense' => 'Dépense (hors ventes)',
        'frais' => 'Frais seuls',
    ];

    public static function createTables()
    {
        $p = _DB_PREFIX_;
        $e = _MYSQL_ENGINE_;
        $queries = [
            "CREATE TABLE IF NOT EXISTS `{$p}pharmafact_payment` (
                `id_payment` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `provider` VARCHAR(16) NOT NULL,
                `kind` VARCHAR(16) NOT NULL,
                `id_order` INT UNSIGNED NULL,
                `label` VARCHAR(190) NOT NULL DEFAULT '',
                `date_payment` DATE NOT NULL,
                `period` CHAR(7) NOT NULL,
                `amount` DECIMAL(12,2) NOT NULL,
                `fee` DECIMAL(12,2) NOT NULL DEFAULT 0,
                `external_ref` VARCHAR(80) NULL,
                PRIMARY KEY (`id_payment`),
                UNIQUE KEY `uniq_ref` (`provider`, `external_ref`),
                KEY `period` (`period`),
                KEY `id_order` (`id_order`)
            ) ENGINE={$e} DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}pharmafact_adjust` (
                `id_adjust` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `period` CHAR(7) NOT NULL,
                `label` VARCHAR(190) NOT NULL,
                `amount` DECIMAL(12,2) NOT NULL,
                PRIMARY KEY (`id_adjust`),
                KEY `period` (`period`)
            ) ENGINE={$e} DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}pharmafact_month` (
                `period` CHAR(7) NOT NULL,
                `pharmacy_amount` DECIMAL(12,2) NULL,
                `mollie_invoice` DECIMAL(12,2) NULL,
                `note` TEXT NULL,
                `closed` TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (`period`)
            ) ENGINE={$e} DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($queries as $sql) {
            if (!Db::getInstance()->execute($sql)) {
                return false;
            }
        }

        return true;
    }

    private static function rows($sql)
    {
        $rows = Db::getInstance()->executeS($sql);

        return is_array($rows) ? $rows : [];
    }

    public static function isPeriod($period)
    {
        return (bool) preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', (string) $period);
    }

    public static function shiftPeriod($period, $months)
    {
        return date('Y-m', strtotime($period . '-01 ' . ($months >= 0 ? '+' : '') . (int) $months . ' month'));
    }

    // --- Mois ---------------------------------------------------------------

    public static function getMonth($period)
    {
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'pharmafact_month` WHERE `period` = "' . pSQL($period) . '"'
        );

        return $row ?: ['period' => $period, 'pharmacy_amount' => null, 'mollie_invoice' => null, 'note' => '', 'closed' => 0];
    }

    public static function saveMonth($period, array $data)
    {
        $m = array_merge(self::getMonth($period), $data);
        $num = function ($v) {
            return $v === null || $v === '' ? 'NULL' : number_format((float) $v, 2, '.', '');
        };

        return Db::getInstance()->execute(
            'REPLACE INTO `' . _DB_PREFIX_ . 'pharmafact_month` (`period`, `pharmacy_amount`, `mollie_invoice`, `note`, `closed`) VALUES ("'
            . pSQL($period) . '", ' . $num($m['pharmacy_amount']) . ', ' . $num($m['mollie_invoice']) . ', "'
            . pSQL((string) $m['note'], true) . '", ' . (int) $m['closed'] . ')'
        );
    }

    public static function isClosed($period)
    {
        $m = self::getMonth($period);

        return (bool) $m['closed'];
    }

    /** Premier mois non clôturé à partir de $period (un paiement tardif passe au mois suivant). */
    public static function firstOpenPeriod($period)
    {
        while (self::isClosed($period)) {
            $period = self::shiftPeriod($period, 1);
        }

        return $period;
    }

    // --- Régularisations ----------------------------------------------------

    public static function getAdjustments($period)
    {
        return self::rows('SELECT * FROM `' . _DB_PREFIX_ . 'pharmafact_adjust` WHERE `period` = "' . pSQL($period) . '" ORDER BY `id_adjust`');
    }

    public static function getAdjustment($id)
    {
        return Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'pharmafact_adjust` WHERE `id_adjust` = ' . (int) $id);
    }

    public static function addAdjustment($period, $label, $amount)
    {
        return Db::getInstance()->insert('pharmafact_adjust', [
            'period' => pSQL($period),
            'label' => pSQL(Tools::substr($label, 0, 190)),
            'amount' => number_format((float) $amount, 2, '.', ''),
        ]);
    }

    public static function deleteAdjustment($id)
    {
        return Db::getInstance()->delete('pharmafact_adjust', '`id_adjust` = ' . (int) $id);
    }

    // --- Paiements ----------------------------------------------------------

    public static function getPayments($period)
    {
        return self::rows('SELECT * FROM `' . _DB_PREFIX_ . 'pharmafact_payment` WHERE `period` = "' . pSQL($period) . '" ORDER BY `date_payment`, `id_payment`');
    }

    public static function getPayment($id)
    {
        return Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'pharmafact_payment` WHERE `id_payment` = ' . (int) $id);
    }

    /** Tous les mouvements des commandes données, quel que soit le mois : [id_order => lignes]. */
    public static function getPaymentsByOrder(array $orderIds)
    {
        $out = [];
        if (!$orderIds) {
            return $out;
        }
        foreach (self::rows('SELECT * FROM `' . _DB_PREFIX_ . 'pharmafact_payment` WHERE `id_order` IN (' . implode(',', array_map('intval', $orderIds)) . ') ORDER BY `date_payment`') as $r) {
            $out[(int) $r['id_order']][] = $r;
        }

        return $out;
    }

    public static function savePayment(array $d, $id = 0)
    {
        // Db::insert transforme une chaîne vide en NULL, refusé par la colonne.
        if (trim((string) $d['label']) === '') {
            $d['label'] = '(sans nom)';
        }
        $row = [
            'provider' => pSQL($d['provider']),
            'kind' => pSQL($d['kind']),
            'id_order' => empty($d['id_order']) ? null : (int) $d['id_order'],
            'label' => pSQL(Tools::substr(trim((string) $d['label']), 0, 190)),
            'date_payment' => pSQL($d['date_payment']),
            'period' => pSQL($d['period']),
            'amount' => number_format((float) $d['amount'], 2, '.', ''),
            'fee' => number_format((float) $d['fee'], 2, '.', ''),
            'external_ref' => empty($d['external_ref']) ? null : pSQL(Tools::substr($d['external_ref'], 0, 80)),
        ];
        if ($id) {
            return Db::getInstance()->update('pharmafact_payment', $row, '`id_payment` = ' . (int) $id, 0, true);
        }

        return Db::getInstance()->insert('pharmafact_payment', $row, true);
    }

    public static function deletePayment($id)
    {
        return Db::getInstance()->delete('pharmafact_payment', '`id_payment` = ' . (int) $id);
    }

    public static function findByRef($provider, $ref)
    {
        return Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'pharmafact_payment` WHERE `provider` = "' . pSQL($provider) . '" AND `external_ref` = "' . pSQL($ref) . '"'
        );
    }

    /**
     * Ligne déjà encodée à la main (sans référence) qui correspond à ce mouvement.
     * Évite de compter deux fois un paiement encodé puis importé.
     */
    public static function findManualTwin(array $d)
    {
        $where = '`external_ref` IS NULL AND `provider` = "' . pSQL($d['provider']) . '" AND `kind` = "' . pSQL($d['kind']) . '"'
            . ' AND `amount` = ' . number_format((float) $d['amount'], 2, '.', '');
        $base = 'SELECT * FROM `' . _DB_PREFIX_ . 'pharmafact_payment` WHERE ' . $where;
        if (!empty($d['id_order'])) {
            return Db::getInstance()->getRow($base . ' AND `id_order` = ' . (int) $d['id_order']);
        }
        $days = $d['kind'] === 'retrait' ? 4 : 1;
        // Sans commande connue, il faut une seule candidate : sinon on ne devine pas.
        $rows = self::rows($base . ' AND ABS(DATEDIFF(`date_payment`, "' . pSQL($d['date_payment']) . '")) <= ' . (int) $days);

        return count($rows) === 1 ? $rows[0] : false;
    }

    /** Ligne strictement identique (réimport du même fichier du module). */
    public static function findIdentical(array $d)
    {
        return Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'pharmafact_payment` WHERE `provider` = "' . pSQL($d['provider']) . '" AND `kind` = "' . pSQL($d['kind'])
            . '" AND `id_order` ' . (empty($d['id_order']) ? 'IS NULL' : '= ' . (int) $d['id_order'])
            . ' AND `label` = "' . pSQL(Tools::substr(trim((string) $d['label']), 0, 190)) . '" AND `date_payment` = "' . pSQL($d['date_payment'])
            . '" AND `amount` = ' . number_format((float) $d['amount'], 2, '.', '')
        );
    }

    /** Mouvements cumulés d'un compte jusqu'à la fin du mois, frais déduits. */
    public static function getBalance($provider, $period)
    {
        return (float) Db::getInstance()->getValue(
            'SELECT SUM(`amount` - `fee`) FROM `' . _DB_PREFIX_ . 'pharmafact_payment` WHERE `provider` = "' . pSQL($provider)
            . '" AND `date_payment` <= "' . pSQL(date('Y-m-t', strtotime($period . '-01'))) . '"'
        ) + (float) Configuration::get('PHARMAFACT_OPEN_' . Tools::strtoupper($provider));
    }

    // --- Commandes et factures PrestaShop (lecture seule) --------------------

    private static function orderSelect()
    {
        $p = _DB_PREFIX_;

        return "SELECT o.`id_order`, o.`reference`, o.`id_customer`, o.`payment`, o.`module`, o.`date_add`, o.`total_paid_tax_incl` AS total_order,
            CONCAT(c.`firstname`, ' ', c.`lastname`) AS customer,
            GROUP_CONCAT(DISTINCT NULLIF(i.`number`, 0) ORDER BY i.`number` SEPARATOR ', ') AS invoice_numbers,
            COUNT(DISTINCT NULLIF(i.`number`, 0)) AS invoice_count,
            MIN(IF(i.`number` > 0, i.`date_add`, NULL)) AS invoice_date,
            (SELECT SUM(i2.`total_paid_tax_incl`) FROM `{$p}order_invoice` i2 WHERE i2.`id_order` = o.`id_order` AND i2.`number` > 0) AS invoice_total,
            (SELECT COUNT(*) FROM `{$p}order_slip` s WHERE s.`id_order` = o.`id_order`) AS slips
            FROM `{$p}orders` o
            LEFT JOIN `{$p}customer` c ON c.`id_customer` = o.`id_customer`
            LEFT JOIN `{$p}order_invoice` i ON i.`id_order` = o.`id_order` ";
    }

    /** Commandes dont la facture a été émise dans le mois. */
    public static function getInvoicedOrders($period)
    {
        $from = $period . '-01 00:00:00';
        $to = self::shiftPeriod($period, 1) . '-01 00:00:00';
        $p = _DB_PREFIX_;

        return self::index(self::rows(self::orderSelect()
            . "WHERE o.`id_order` IN (SELECT i3.`id_order` FROM `{$p}order_invoice` i3 WHERE i3.`number` > 0 AND i3.`date_add` >= '{$from}' AND i3.`date_add` < '{$to}')"
            . Shop::addSqlRestriction(false, 'o')
            . ' GROUP BY o.`id_order` ORDER BY o.`id_order`'));
    }

    public static function getOrders(array $ids)
    {
        if (!$ids) {
            return [];
        }

        return self::index(self::rows(self::orderSelect() . 'WHERE o.`id_order` IN (' . implode(',', array_map('intval', $ids)) . ') GROUP BY o.`id_order`'));
    }

    private static function index(array $rows)
    {
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id_order']] = $r;
        }

        return $out;
    }

    /** Retrouve la commande d'un mouvement par sa référence de transaction. */
    public static function findOrderByTransaction($transactionId)
    {
        $ids = self::rows(
            'SELECT DISTINCT o.`id_order` FROM `' . _DB_PREFIX_ . 'order_payment` op INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`reference` = op.`order_reference`
             WHERE op.`transaction_id` = "' . pSQL($transactionId) . '" LIMIT 2'
        );

        return count($ids) === 1 ? (int) $ids[0]['id_order'] : 0;
    }

    /**
     * Retrouve la commande citée dans un libellé : référence (9 lettres) ou numéro.
     * Un simple numéro peut être un numéro de panier : il n'est accepté que si le montant
     * de la commande correspond.
     */
    public static function findOrderInText($text, $amount)
    {
        $text = (string) $text;
        if (preg_match_all('/\b[A-Z]{9}\b/', $text, $m)) {
            foreach (array_unique($m[0]) as $ref) {
                $ids = self::rows('SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `reference` = "' . pSQL($ref) . '" LIMIT 2');
                if (count($ids) === 1) {
                    return (int) $ids[0]['id_order'];
                }
            }
        }
        if (preg_match_all('/(?<![\d.,])\d{1,8}(?![\d.,]*\d)/', $text, $m)) {
            foreach (array_unique($m[0]) as $n) {
                $id = (int) Db::getInstance()->getValue(
                    'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int) $n
                    . ' AND ABS(`total_paid_tax_incl` - ' . number_format(abs((float) $amount), 2, '.', '') . ') < 0.02'
                );
                if ($id) {
                    return $id;
                }
            }
        }

        return 0;
    }

    /** Commandes sans paiement encodé, du même montant et à 5 jours près. */
    public static function suggestOrders($amount, $date)
    {
        return self::rows(
            'SELECT o.`id_order`, CONCAT(c.`firstname`, " ", c.`lastname`) AS customer FROM `' . _DB_PREFIX_ . 'orders` o
             LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON c.`id_customer` = o.`id_customer`
             LEFT JOIN `' . _DB_PREFIX_ . 'pharmafact_payment` pp ON pp.`id_order` = o.`id_order` AND pp.`kind` = "paiement"
             WHERE pp.`id_payment` IS NULL AND ABS(o.`total_paid_tax_incl` - ' . number_format((float) $amount, 2, '.', '') . ') < 0.02
             AND ABS(DATEDIFF(o.`date_add`, "' . pSQL($date) . '")) <= 5 ORDER BY ABS(DATEDIFF(o.`date_add`, "' . pSQL($date) . '")) LIMIT 3'
        );
    }
}
