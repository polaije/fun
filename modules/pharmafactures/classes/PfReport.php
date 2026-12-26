<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/** Rapport du mois pour le comptable, en PDF et en CSV (Excel). */
class PfReport
{
    private static function h($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    private static function num($cents)
    {
        return number_format($cents / 100, 2, ',', '');
    }

    /** Neutralise les formules qu'un nom de client pourrait contenir à l'ouverture dans Excel. */
    private static function safe($s)
    {
        $s = (string) $s;

        return $s !== '' && strpos("=+-@\t\r", $s[0]) !== false ? "'" . $s : $s;
    }

    /** Même format que l'import : le fichier sert aussi de sauvegarde. */
    public static function csv(array $r)
    {
        $h = fopen('php://temp', 'r+');
        $put = function (array $row) use ($h) {
            fputcsv($h, $row, ';', '"', '\\');
        };
        $put(['Mode', 'Type', 'Commande', 'Facture', 'Date', 'Nom', 'Montant', 'Frais', 'Net', 'Mois', 'Reference']);
        foreach ($r['payments'] as $p) {
            $amount = PfEngine::cents($p['amount']);
            $fee = PfEngine::cents($p['fee']);
            $line = $p['id_order'] && isset($r['orders'][(int) $p['id_order']]) ? $r['orders'][(int) $p['id_order']] : null;
            $put([
                $p['provider'], $p['kind'], $p['id_order'], $line ? $line['invoice_numbers'] : '', date('d/m/Y', strtotime($p['date_payment'])),
                self::safe($p['label']), self::num($amount), self::num($fee), self::num($amount - $fee), $p['period'], $p['external_ref'],
            ]);
        }
        foreach ($r['adjustments'] as $a) {
            $put(['', 'regularisation', '', '', '', self::safe($a['label']), self::num(PfEngine::cents($a['amount'])), '', '', $a['period'], '']);
        }
        if ($r['pharmacy'] !== null) {
            $put(['', 'pharmacie', '', '', '', 'Facture ventes internet', self::num($r['pharmacy']), '', '', $r['period'], '']);
        }
        rewind($h);
        $out = stream_get_contents($h);
        fclose($h);

        return "\xEF\xBB\xBF" . $out;
    }

    public static function pdf(array $r)
    {
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8');
        $title = 'Ventes internet, ' . PfEngine::monthName($r['period']);
        $pdf->SetTitle($title);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(14, 14, 14);
        $pdf->SetAutoPageBreak(true, 14);
        $pdf->SetFont('dejavusans', '', 8);
        $pdf->AddPage();
        $pdf->writeHTML(self::html($r, $title));

        return $pdf->Output('rapport.pdf', 'S');
    }

    private static function html(array $r, $title)
    {
        $e = function ($c) {
            return self::h(PfEngine::euro($c));
        };
        $th = 'style="background-color:#e9f1ee;font-weight:bold;border-bottom:1px solid #7a8a85"';
        $td = 'style="border-bottom:1px solid #dddddd"';
        $right = 'align="right"';

        $html = '<h1 style="font-size:15pt">' . self::h($title) . '</h1><p>' . self::h(Configuration::get('PS_SHOP_NAME')) . ', rapport établi le ' . date('d/m/Y') . '</p>';
        $html .= '<table cellpadding="4"><tr><td width="25%" ' . $th . '>Mode</td>';
        foreach (['Ventes', 'Remboursé', 'Net ventes', 'Frais', 'Retraits'] as $c) {
            $html .= '<td width="15%" ' . $right . ' ' . $th . '>' . $c . '</td>';
        }
        $html .= '</tr>';
        foreach ($r['providers'] as $p) {
            $html .= "<tr><td width=\"25%\" $td>" . self::h($p['name']) . '</td>';
            // L'export Mollie ne donne pas les frais : un tiret, pas un zéro trompeur.
            foreach ([$e($p['paiement']), $e($p['remboursement']), $e($p['sales']), $p['fees'] ? $e($p['fees']) : '–', $e($p['retrait'])] as $c) {
                $html .= "<td width=\"15%\" $right $td>" . $c . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</table><br><br><table cellpadding="4">';
        $line = function ($label, $value, $bold = false) use (&$html, $td, $right) {
            $o = $bold ? '<b>' : '';
            $c = $bold ? '</b>' : '';
            $html .= "<tr><td width=\"75%\" $td>$o" . self::h($label) . "$c</td><td width=\"25%\" $right $td>$o" . self::h($value) . "$c</td></tr>";
        };
        $line('Ventes nettes du site', PfEngine::euro($r['site']));
        foreach ($r['adjustments'] as $a) {
            $line('Régularisation : ' . $a['label'], PfEngine::euro(PfEngine::cents($a['amount'])));
        }
        $line('Total du site', PfEngine::euro($r['total']), true);
        $line('Facture « ventes internet » de la pharmacie', $r['pharmacy'] === null ? 'non encodée' : PfEngine::euro($r['pharmacy']));
        $line('Différence', $r['diff'] === null ? '' : PfEngine::euro($r['diff']), true);
        $html .= '</table>';
        if ($r['month']['note']) {
            $html .= '<p>' . nl2br(self::h($r['month']['note'])) . '</p>';
        }

        foreach (PfStore::PROVIDERS as $key => $name) {
            $rows = array_filter($r['payments'], function ($p) use ($key) {
                return $p['provider'] === $key;
            });
            if (!$rows) {
                continue;
            }
            $html .= '<h2 style="font-size:11pt">Mouvements ' . self::h($name) . '</h2><table cellpadding="3"><thead><tr>';
            $withFees = $r['providers'][$key]['fees'] !== 0;
            $cols = $withFees
                ? [['Date', 11], ['Commande', 11], ['Facture', 11], ['Nom', 31], ['Montant', 12], ['Frais', 11], ['Net', 13]]
                : [['Date', 11], ['Commande', 11], ['Facture', 11], ['Nom', 51], ['Montant', 16]];
            foreach ($cols as $i => $c) {
                $html .= '<td width="' . $c[1] . '%" ' . ($i > 3 ? $right : '') . " $th>" . $c[0] . '</td>';
            }
            $html .= '</tr></thead>';
            $sum = [0, 0];
            foreach ($rows as $p) {
                $amount = PfEngine::cents($p['amount']);
                $fee = PfEngine::cents($p['fee']);
                $sum[0] += $amount;
                $sum[1] += $fee;
                $o = isset($r['orders'][(int) $p['id_order']]) ? $r['orders'][(int) $p['id_order']] : null;
                $cells = [date('d/m/Y', strtotime($p['date_payment'])), $p['id_order'], $o ? $o['invoice_numbers'] : '', $p['label'], PfEngine::euro($amount), PfEngine::euro($fee), PfEngine::euro($amount - $fee)];
                $html .= '<tr nobr="true">';
                foreach (array_slice($cells, 0, count($cols)) as $i => $v) {
                    $html .= '<td width="' . $cols[$i][1] . '%" ' . ($i > 3 ? $right : '') . " $td>" . self::h($v) . '</td>';
                }
                $html .= '</tr>';
            }
            $totals = $withFees ? [[12, $sum[0]], [11, $sum[1]], [13, $sum[0] - $sum[1]]] : [[16, $sum[0]]];
            $html .= '<tr><td width="' . ($withFees ? 64 : 84) . '%"><b>Mouvement du mois</b></td>';
            foreach ($totals as $t) {
                $html .= '<td width="' . $t[0] . '%" ' . $right . '><b>' . $e($t[1]) . '</b></td>';
            }
            $html .= '</tr></table>';
        }

        return $html;
    }
}
