{if $can_edit}
<div class="panel">
  <h3>{if $edit.id_payment}Modifier le mouvement{else}Encoder un mouvement{/if}</h3>
  <form method="post" action="{$self_url|escape:'html':'UTF-8'}" class="pf-inline">{hidden action='payment'}
    <input type="hidden" name="id_payment" value="{$edit.id_payment|intval}">
    <div><label for="pf-pr">Mode</label><select id="pf-pr" name="provider">{foreach $provider_names as $k => $n}<option value="{$k}"{if $edit.provider == $k} selected{/if}>{$n}</option>{/foreach}</select></div>
    <div><label for="pf-ki">Type</label><select id="pf-ki" name="kind">{foreach $kind_names as $k => $n}<option value="{$k}"{if $edit.kind == $k} selected{/if}>{$n}</option>{/foreach}</select></div>
    <div><label for="pf-or">N° commande</label><input id="pf-or" type="number" min="1" name="id_order" value="{if $edit.id_order}{$edit.id_order|intval}{/if}"></div>
    <div><label for="pf-da">Date</label><input id="pf-da" type="date" name="date_payment" value="{$edit.date_payment|escape:'html':'UTF-8'}" required></div>
    <div><label for="pf-la">Nom</label><input id="pf-la" type="text" name="label" maxlength="190" value="{$edit.label|escape:'html':'UTF-8'}" placeholder="repris de la commande"></div>
    <div><label for="pf-am">Montant</label><input id="pf-am" type="text" inputmode="decimal" name="amount" value="{if $edit.amount !== ''}{$edit.amount|number_format:2:',':''}{/if}" required></div>
    <div><label for="pf-fe">Frais</label><input id="pf-fe" type="text" inputmode="decimal" name="fee" value="{if $edit.fee !== ''}{$edit.fee|number_format:2:',':''}{/if}"></div>
    <div><label for="pf-pe">Compté dans</label><select id="pf-pe" name="period"><option value=""{if !$edit.id_payment} selected{/if}>le mois de la date</option>{foreach $months as $k => $m}<option value="{$k}"{if $edit.id_payment && $edit.period == $k} selected{/if}>{$m|escape:'html':'UTF-8'}</option>{/foreach}</select></div>
    {if !$edit.id_payment}<div><label><input type="checkbox" name="confirmer_double" value="1"> Deuxième paiement</label></div>{/if}
    <button class="btn btn-primary">Enregistrer</button>
    {if $edit.id_payment}<a class="btn btn-default" href="{$links.paiements|escape:'html':'UTF-8'}">Annuler</a>{/if}
  </form>
  <p class="help-block">{if $edit.id_payment}Garde le signe du montant : négatif pour ce qui sort du compte.{else}Encode un montant positif, aussi pour un remboursement, un retrait ou une dépense : le signe est mis tout seul.{/if}</p>
</div>
{/if}
<div class="panel">
  <h3>Mouvements comptés en {$month_name|escape:'html':'UTF-8'} <span class="badge">{$r.payments|count}</span></h3>
  <div class="table-responsive"><table class="table">
    <thead><tr><th>Date</th><th>Mode</th><th>Type</th><th>Commande</th><th>Nom</th><th class="num">Montant</th><th class="num">Frais</th><th></th></tr></thead>
    {foreach $r.payments as $p}
    <tr>
      <td>{$p.date_payment|date_format:'%d/%m/%Y'}</td><td>{$provider_names[$p.provider]}</td><td>{$kind_names[$p.kind]}</td>
      <td>{if $p.id_order}<a href="{$order_url|escape:'html':'UTF-8'}{$p.id_order|intval}">{$p.id_order|intval}</a>{/if}</td>
      <td>{$p.label|escape:'html':'UTF-8'}</td><td class="num">{euro c=$p.amount*100}</td><td class="num">{euro c=$p.fee*100}</td>
      <td class="num">{if $can_edit}<a class="btn btn-link btn-sm" href="{$links.paiements|escape:'html':'UTF-8'}&amp;modifier={$p.id_payment|intval}">Modifier</a><form method="post" action="{$self_url|escape:'html':'UTF-8'}" class="pf-mini">{hidden action='payment_delete'}<input type="hidden" name="id_payment" value="{$p.id_payment|intval}"><button class="btn btn-link btn-sm" onclick="return confirm('Supprimer ce mouvement ?')">Supprimer</button></form>{/if}</td>
    </tr>
    {foreachelse}<tr><td colspan="8">Aucun mouvement ce mois-ci. Encode-les ici ou passe par l'onglet Import.</td></tr>{/foreach}
  </table></div>
</div>
