<tr>
  <td><a href="{$order_url|escape:'html':'UTF-8'}{$l.id_order|intval}">{$l.id_order|intval}</a></td>
  <td>{$l.invoice_numbers|escape:'html':'UTF-8'}</td>
  <td>{$l.customer|escape:'html':'UTF-8'}</td>
  <td class="num">{euro c=$l.invoice}</td><td class="num">{euro c=$l.paid}</td><td class="num">{if $l.refunded}{euro c=$l.refunded}{/if}</td>
  <td>{foreach $l.flags as $f}<span class="pf-flag {$f.level}">{$f.text|escape:'html':'UTF-8'}</span>{/foreach}</td>
  <td>{if $can_edit && $l.invoice && !$l.paid}<a class="btn btn-default btn-sm" href="{$links.paiements|escape:'html':'UTF-8'}&amp;commande={$l.id_order|intval}">Encoder le paiement</a>{/if}</td>
</tr>
