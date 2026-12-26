<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/** Import des fichiers CSV : export Mollie, export PayPal, format du module. */
class PfImporter
{
    /** @var array compte rendu de l'import */
    public $result = ['added' => 0, 'known' => 0, 'completed' => 0, 'skipped' => [], 'unmatched' => 0, 'moved' => 0, 'format' => '', 'warnings' => []];

    private static $aliases = [
        'mollie' => [
            'date' => ['date', 'datum'],
            'method' => ['payment method', 'betaalmethode', 'moyen de paiement', 'methode de paiement', 'mode de paiement'],
            'currency' => ['currency', 'valuta', 'devise'],
            'amount' => ['amount', 'bedrag', 'montant'],
            'status' => ['status', 'statut', 'etat'],
            'id' => ['id', 'transactie referentie', 'transaction reference', 'reference de transaction', 'transaction id'],
            'description' => ['description', 'omschrijving'],
            'name' => ['consumer name', 'naam consument', 'nom du consommateur', 'nom du client', 'customer name', 'nom consommateur'],
            'settled' => ['settlement amount', 'uitbetalingsbedrag', 'payout amount', 'montant du reglement', 'montant regle', 'montant du versement', 'montant de paiement'],
            'type' => ['transaction type', 'transactietype', 'type de transaction'],
            'refunded' => ['amount refunded', 'refunded amount', 'terugbetaald bedrag', 'bedrag terugbetaald', 'montant rembourse'],
        ],
        'paypal' => [
            'date' => ['date', 'datum'],
            'name' => ['name', 'nom', 'naam'],
            'type' => ['type', 'description', 'omschrijving'],
            'status' => ['status', 'etat', 'statut'],
            'currency' => ['currency', 'devise', 'valuta'],
            'amount' => ['gross', 'brut', 'avant commission', 'bruto'],
            'fee' => ['fee', 'fees', 'frais', 'commission', 'kosten', 'tarief', 'vergoeding'],
            'id' => ['transaction id', 'numero de transaction', 'n de transaction', 'transactiereferentie', 'transactie-id', 'id de transaction', 'code de transaction'],
            'parent' => ['reference txn id', 'numero de transaction de reference', 'n de transaction de reference', 'id de transaction de reference', 'transactiereferentie van oorspronkelijke transactie', 'reference txn-id'],
            'invoice' => ['invoice number', 'numero de facture', 'n de facture', 'factuurnummer', 'invoice number text'],
            'custom' => ['custom number', 'numero de client', 'n de client', 'aangepast nummer', 'numero personnalise'],
            'subject' => ['subject', 'objet', 'onderwerp', 'item title', "titre de l'objet"],
            'impact' => ['balance impact', 'impact sur le solde', 'invloed op saldo', 'effet sur le solde'],
        ],
    ];

    public function importFile($path, $defaultPeriod = null)
    {
        $rows = self::readCsv($path);
        if (count($rows) < 2) {
            throw new Exception('Le fichier est vide ou n\'est pas un CSV.');
        }
        $header = array_map([__CLASS__, 'normalize'], array_shift($rows));
        if (in_array('mode', $header, true) && in_array('commande', $header, true) && in_array('montant', $header, true)) {
            $this->result['format'] = 'Pharmanovea';
            $this->importOwn($header, $rows);

            return $this->result;
        }
        $paypal = self::mapHeader('paypal', $header);
        $mollie = self::mapHeader('mollie', $header);
        if (isset($paypal['date'], $paypal['amount'], $paypal['fee'], $paypal['id'])) {
            $this->result['format'] = 'PayPal';
            $this->importPaypal($paypal, $rows);
        } elseif (isset($mollie['date'], $mollie['id']) && (isset($mollie['amount']) || isset($mollie['settled']))) {
            $this->result['format'] = 'Mollie';
            $this->importMollie($mollie, $rows);
        } else {
            throw new Exception('Format non reconnu. Colonnes trouvées : ' . implode(', ', array_filter($header)));
        }

        return $this->result;
    }

    // --- Lecture ------------------------------------------------------------

    public static function readCsv($path)
    {
        $data = (string) Tools::file_get_contents($path);
        if (Tools::substr($data, 0, 2) === 'PK') {
            throw new Exception('C\'est un fichier Excel. Enregistre-le au format CSV avant de l\'importer.');
        }
        if (strncmp($data, "\xFF\xFE", 2) === 0) {
            $data = mb_convert_encoding(substr($data, 2), 'UTF-8', 'UTF-16LE');
        }
        $data = preg_replace('/^\xEF\xBB\xBF/', '', $data);
        if (!mb_check_encoding($data, 'UTF-8')) {
            $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
        }
        $first = strtok($data, "\r\n");
        $sep = ',';
        foreach ([';', "\t"] as $s) {
            if (substr_count((string) $first, $s) > substr_count((string) $first, $sep)) {
                $sep = $s;
            }
        }
        $h = fopen('php://temp', 'r+');
        fwrite($h, $data);
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, 0, $sep, '"', '\\')) !== false) {
            if (count(array_filter($r, 'strlen'))) {
                $rows[] = $r;
            }
        }
        fclose($h);

        return $rows;
    }

    public static function normalize($s)
    {
        $s = Tools::strtolower(trim(str_replace("\xC2\xA0", ' ', (string) $s)));
        $s = strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'ç' => 'c', 'ô' => 'o', 'î' => 'i', 'û' => 'u', '’' => "'", 'n°' => 'n', '°' => '']);

        return preg_replace('/\s+/', ' ', $s);
    }

    private static function mapHeader($format, array $header)
    {
        $map = [];
        foreach (self::$aliases[$format] as $field => $names) {
            foreach ($names as $n) {
                $i = array_search($n, $header, true);
                if ($i !== false) {
                    $map[$field] = $i;
                    break;
                }
            }
        }

        return $map;
    }

    /** « 1 234,56 », « 1.234,56 », « 1,234.56 » ou « -12.5 » ; null si illisible. */
    public static function parseAmount($s)
    {
        $s = str_replace(['−', "\xC2\xA0", "\xE2\x80\xAF", ' ', '€', 'EUR', "'", '+'], ['-', '', '', '', '', '', '', ''], trim((string) $s));
        if ($s === '') {
            return null;
        }
        $c = strrpos($s, ',');
        $d = strrpos($s, '.');
        if ($c !== false && ($d === false || $c > $d)) {
            $s = str_replace(',', '.', str_replace('.', '', $s));
        } else {
            $s = str_replace(',', '', $s);
        }

        return is_numeric($s) ? (float) $s : null;
    }

    /** Devine l'ordre jour/mois sur toute la colonne. */
    private function dateParser(array $rows, $col)
    {
        $dmy = $mdy = false;
        foreach ($rows as $r) {
            if (isset($r[$col]) && preg_match('#^\s*(\d{1,2})[/.-](\d{1,2})[/.-]\d{4}#', $r[$col], $m)) {
                $dmy = $dmy || (int) $m[1] > 12;
                $mdy = $mdy || (int) $m[2] > 12;
            }
        }
        $american = $mdy && !$dmy;

        return function ($s) use ($american) {
            $s = trim((string) $s);
            if (preg_match('/^(\d{4})-(\d\d)-(\d\d)/', $s, $m)) {
                $y = $m[1];
                $mo = $m[2];
                $d = $m[3];
            } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})#', $s, $m)) {
                $y = $m[3];
                $mo = $american ? $m[1] : $m[2];
                $d = $american ? $m[2] : $m[1];
            } else {
                return null;
            }

            return checkdate((int) $mo, (int) $d, (int) $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
        };
    }

    private static function cell(array $row, array $map, $field)
    {
        return isset($map[$field], $row[$map[$field]]) ? trim($row[$map[$field]]) : '';
    }

    // --- Mollie -------------------------------------------------------------

    private function importMollie(array $map, array $rows)
    {
        $date = $this->dateParser($rows, $map['date']);
        $refundRows = false;
        $refunds = [];
        foreach ($rows as $i => $r) {
            $line = $i + 2;
            $status = self::normalize(self::cell($r, $map, 'status'));
            if (in_array($status, ['open', 'expired', 'canceled', 'cancelled', 'failed', 'pending', 'authorized', 'verlopen', 'geannuleerd', 'mislukt', 'expire', 'annule', 'echoue', 'ouvert', 'en attente'], true)) {
                continue;
            }
            $d = $date(self::cell($r, $map, 'date'));
            $currency = Tools::strtoupper(self::cell($r, $map, 'currency'));
            $amount = self::parseAmount(self::cell($r, $map, 'amount'));
            if ($amount === null || ($currency !== '' && $currency !== 'EUR')) {
                $amount = self::parseAmount(self::cell($r, $map, 'settled'));
            }
            if (!$d || $amount === null) {
                $this->result['skipped'][] = "ligne $line : date ou montant illisible";
                continue;
            }
            $ref = self::cell($r, $map, 'id');
            $desc = self::cell($r, $map, 'description');
            $method = self::normalize(self::cell($r, $map, 'method') . ' ' . self::cell($r, $map, 'type'));
            $payment = [
                'provider' => 'mollie', 'date_payment' => $d, 'amount' => $amount, 'fee' => 0, 'external_ref' => $ref,
                'label' => self::cell($r, $map, 'name') ?: $desc,
            ];
            if (strpos($method, 'transfer') !== false || strpos($method, 'uitbetaling') !== false || strpos($method, 'virement') !== false || strncmp($ref, 'stl_', 4) === 0) {
                // Un client peut payer par « bank transfer » : sa référence commence par tr_.
                $payment['kind'] = strncmp($ref, 'tr_', 3) === 0 ? 'paiement' : 'retrait';
            } elseif (preg_match('/refund|terugbetaling|rembours|chargeback/', $method)) {
                $payment['kind'] = 'remboursement';
            } elseif (strncmp($ref, 'tr_', 3) === 0 || $amount > 0) {
                $payment['kind'] = 'paiement';
            } elseif (preg_match('/invoice|factu|fee|kosten|frais|withheld|ingehouden/', $method . ' ' . self::normalize($desc))) {
                $payment = array_merge($payment, ['kind' => 'frais', 'amount' => 0, 'fee' => -$amount, 'label' => $desc ?: 'Frais Mollie']);
            } else {
                $payment['kind'] = 'remboursement';
            }
            if (in_array($payment['kind'], ['paiement', 'remboursement'], true)) {
                $payment['id_order'] = PfStore::findOrderByTransaction($ref) ?: PfStore::findOrderInText($desc, $amount);
            }
            if ($payment['kind'] === 'remboursement') {
                $refundRows = true;
            }
            $refunded = self::parseAmount(self::cell($r, $map, 'refunded'));
            if ($payment['kind'] === 'paiement' && $refunded) {
                $refunds[] = array_merge($payment, ['kind' => 'remboursement', 'amount' => -abs($refunded), 'external_ref' => '', 'label' => 'Remb. ' . $payment['label']]);
            }
            $this->store($payment);
        }
        if ($refundRows) {
            return;
        }
        // Export sans lignes de remboursement : seul le montant remboursé est donné, sur la ligne du paiement.
        $dated = 0;
        foreach ($refunds as $refund) {
            $known = $refund['id_order'] ? PfStore::hasRefund($refund['id_order'], $refund['amount']) : PfStore::findIdentical($refund);
            if ($known) {
                ++$this->result['known'];
                continue;
            }
            $this->store($refund);
            ++$dated;
        }
        if ($dated) {
            $this->result['warnings'][] = $dated . ' remboursement(s) sans date dans ce fichier : ils sont mis au jour du paiement. Change leur mois dans l\'onglet Paiements si besoin.';
        }
    }

    // --- PayPal -------------------------------------------------------------

    private function importPaypal(array $map, array $rows)
    {
        $date = $this->dateParser($rows, $map['date']);
        // Les paiements d'abord, pour que les remboursements retrouvent leur commande.
        $later = [];
        foreach ([$rows, null] as $pass) {
            foreach ($pass === null ? $later : $pass as $i => $r) {
                $line = $i + 2;
                $type = self::normalize(self::cell($r, $map, 'type'));
                $status = self::normalize(self::cell($r, $map, 'status'));
                $impact = self::normalize(self::cell($r, $map, 'impact'));
                if (preg_match('/^memo/', $impact) || preg_match('/autoris|authori|blocage|suspension|\bhold\b|reserve|commande$|^order$/', $type)
                    || preg_match('/pending|en attente|attente|denied|refuse|annule|cancel|expire|in behandeling/', $status)) {
                    continue;
                }
                $amount = self::parseAmount(self::cell($r, $map, 'amount'));
                $fee = self::parseAmount(self::cell($r, $map, 'fee'));
                $d = $date(self::cell($r, $map, 'date'));
                if (!$d || $amount === null) {
                    $this->result['skipped'][] = "ligne $line : date ou montant illisible";
                    continue;
                }
                $currency = Tools::strtoupper(self::cell($r, $map, 'currency'));
                if ($currency !== '' && $currency !== 'EUR') {
                    $this->result['skipped'][] = "ligne $line : montant en $currency, à encoder à la main en euros";
                    continue;
                }
                if (preg_match('/rembours|refund|terugbetaling|reversal|annulation|chargeback|retrofactur/', $type)) {
                    if ($pass !== null) {
                        $later[$i] = $r;
                        continue;
                    }
                    $kind = 'remboursement';
                } elseif (preg_match('/virement|withdraw|transfer|retrait|overschrijving|opname|deposit|depot|storting/', $type)) {
                    $kind = 'retrait';
                } elseif (preg_match('/conversion|omrekening/', $type)) {
                    $this->result['skipped'][] = "ligne $line : conversion de devise, à encoder à la main";
                    continue;
                } else {
                    $kind = $amount > 0 ? 'paiement' : 'depense';
                }
                $ref = self::cell($r, $map, 'id');
                $text = implode(' ', [self::cell($r, $map, 'invoice'), self::cell($r, $map, 'custom'), self::cell($r, $map, 'subject')]);
                $payment = [
                    'provider' => 'paypal', 'kind' => $kind, 'date_payment' => $d, 'amount' => $amount, 'fee' => $fee === null ? 0 : -$fee,
                    'external_ref' => $ref, 'label' => self::cell($r, $map, 'name') ?: self::cell($r, $map, 'type'),
                ];
                if ($kind === 'paiement') {
                    $payment['id_order'] = PfStore::findOrderByTransaction($ref) ?: PfStore::findOrderInText($text, $amount);
                } elseif ($kind === 'remboursement') {
                    $parent = self::cell($r, $map, 'parent');
                    $known = $parent ? PfStore::findByRef('paypal', $parent) : false;
                    $payment['id_order'] = $known ? (int) $known['id_order'] : ($parent ? PfStore::findOrderByTransaction($parent) : 0);
                }
                $this->store($payment);
            }
        }
    }

    // --- Format du module ---------------------------------------------------

    private function importOwn(array $header, array $rows)
    {
        $col = array_flip($header);
        $date = $this->dateParser($rows, isset($col['date']) ? $col['date'] : -1);
        foreach ($rows as $i => $r) {
            $line = $i + 2;
            $get = function ($name) use ($r, $col) {
                return isset($col[$name], $r[$col[$name]]) ? trim($r[$col[$name]]) : '';
            };
            $type = self::normalize($get('type'));
            $amount = self::parseAmount($get('montant'));
            $period = $get('mois');
            $d = $date($get('date'));
            if ($period === '' && $d) {
                $period = Tools::substr($d, 0, 7);
            }
            if ($amount === null || !PfStore::isPeriod($period)) {
                $this->result['skipped'][] = "ligne $line : montant ou mois illisible";
                continue;
            }
            if (in_array($type, ['pharmacie', 'regularisation'], true)) {
                if (PfStore::isClosed($period)) {
                    $this->result['skipped'][] = "ligne $line : le mois $period est clôturé";
                    continue;
                }
                $month = PfStore::getMonth($period);
                if ($type === 'pharmacie' && $month['pharmacy_amount'] !== null && PfEngine::cents($month['pharmacy_amount']) === PfEngine::cents($amount)) {
                    ++$this->result['known'];
                    continue;
                }
                if ($type === 'pharmacie') {
                    PfStore::saveMonth($period, ['pharmacy_amount' => $amount]);
                } else {
                    $same = array_filter(PfStore::getAdjustments($period), function ($a) use ($get, $amount) {
                        return $a['label'] === $get('nom') && PfEngine::cents($a['amount']) === PfEngine::cents($amount);
                    });
                    if ($same) {
                        ++$this->result['known'];
                        continue;
                    }
                    PfStore::addAdjustment($period, $get('nom'), $amount);
                }
                ++$this->result['added'];
                continue;
            }
            $provider = self::normalize($get('mode'));
            if (!$d || !isset(PfStore::PROVIDERS[$provider]) || !isset(PfStore::KINDS[$type])) {
                $this->result['skipped'][] = "ligne $line : mode, type ou date inconnu";
                continue;
            }
            $payment = [
                'provider' => $provider, 'kind' => $type, 'id_order' => (int) $get('commande'), 'label' => $get('nom'), 'date_payment' => $d,
                'amount' => $amount, 'fee' => (float) self::parseAmount($get('frais')), 'external_ref' => $get('reference'),
            ];
            if ($payment['external_ref'] === '' && PfStore::findIdentical($payment)) {
                ++$this->result['known'];
                continue;
            }
            $this->store($payment, $period);
        }
    }

    // --- Enregistrement -----------------------------------------------------

    /** Ajoute un mouvement, ou reconnaît celui qui existe déjà. */
    public function store(array $d, $period = null)
    {
        $d += ['id_order' => 0, 'external_ref' => ''];
        if ($d['external_ref'] !== '') {
            if (PfStore::findByRef($d['provider'], $d['external_ref'])) {
                ++$this->result['known'];

                return;
            }
            $twin = PfStore::findManualTwin($d);
            if ($twin) {
                // Ligne encodée à la main : on la complète sans changer son mois ni son montant.
                if (!PfStore::isClosed($twin['period'])) {
                    $twin['external_ref'] = $d['external_ref'];
                    $twin['id_order'] = $twin['id_order'] ?: $d['id_order'];
                    if (!PfEngine::cents($twin['fee'])) {
                        $twin['fee'] = $d['fee'];
                    }
                    PfStore::savePayment($twin, (int) $twin['id_payment']);
                    ++$this->result['completed'];
                } else {
                    ++$this->result['known'];
                }

                return;
            }
        }
        $wanted = $period ?: Tools::substr($d['date_payment'], 0, 7);
        $d['period'] = PfStore::firstOpenPeriod($wanted);
        if ($d['period'] !== $wanted) {
            ++$this->result['moved'];
        }
        if (!PfStore::savePayment($d)) {
            $this->result['skipped'][] = 'Enregistrement refusé pour ' . $d['label'];

            return;
        }
        ++$this->result['added'];
        if (!$d['id_order'] && in_array($d['kind'], ['paiement', 'remboursement'], true)) {
            ++$this->result['unmatched'];
        }
    }
}
