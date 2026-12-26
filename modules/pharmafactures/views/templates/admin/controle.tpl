<div class="pf-result {$r.status}">
  <div class="pf-figure"><span>Total du site</span><strong>{euro c=$r.total}</strong></div>
  <div class="pf-figure"><span>Facture de la pharmacie</span><strong>{if $r.pharmacy === null}à encoder{else}{euro c=$r.pharmacy}{/if}</strong></div>
  <div class="pf-figure"><span>Différence</span><strong>{if $r.diff === null}–{else}{euro c=$r.diff}{/if}</strong></div>
  <div class="pf-verdict">
    {if $r.status == 'ok'}Le site et la pharmacie correspondent.
    {elseif $r.status == 'ecart'}{if $r.diff > 0}Le site a encaissé plus que ce que la pharmacie a facturé.{else}La pharmacie a facturé plus que ce que le site a encaissé.{/if}
    {else}Encode le montant de la facture « ventes internet » pour faire le contrôle.{/if}
  </div>
</div>

{if $r.status == 'ecart'}
<div class="panel">
  <h3>Pistes pour expliquer l'écart</h3>
  {if $r.hints}<ul>{foreach $r.hints as $h}<li>{$h|escape:'html':'UTF-8'}</li>{/foreach}</ul>
  {else}<p>Aucune ligne du mois n'a exactement ce montant. Regarde les alertes ci-dessous, puis les commandes payées en fin de mois.</p>{/if}
</div>
{/if}

{if $r.unmatched}
<div class="panel">
  <h3>Paiements à associer à une commande <span class="badge">{$r.unmatched|count}</span></h3>
  <div class="table-responsive"><table class="table">
    <thead><tr><th>Date</th><th>Mode</th><th>Nom ou libellé</th><th class="num">Montant</th><th>Commande</th></tr></thead>
    {foreach $r.unmatched as $p}
    <tr>
      <td>{$p.date_payment|date_format:'%d/%m/%Y'}</td><td>{$provider_names[$p.provider]}</td><td>{$p.label|escape:'html':'UTF-8'}</td>
      <td class="num">{euro c=$p.amount*100}</td>
      <td>{if $can_edit}
        {foreach $p.suggestions as $s}
          <form method="post" action="{$self_url|escape:'html':'UTF-8'}" class="pf-mini">{hidden action='link'}<input type="hidden" name="id_payment" value="{$p.id_payment|intval}"><button class="btn btn-primary btn-sm" name="id_order" value="{$s.id_order|intval}">{$s.id_order|intval} {$s.customer|escape:'html':'UTF-8'}</button></form>
        {/foreach}
        <form method="post" action="{$self_url|escape:'html':'UTF-8'}" class="pf-mini pf-inline">{hidden action='link'}<input type="hidden" name="id_payment" value="{$p.id_payment|intval}"><input type="number" name="id_order" min="1" required aria-label="Numéro de commande" placeholder="N° commande"> <button class="btn btn-default btn-sm">Associer</button></form>
      {/if}</td>
    </tr>
    {/foreach}
  </table></div>
</div>
{/if}

<div class="panel">
  <h3>Alertes sur les commandes <span class="badge">{$r.alerts|count}</span></h3>
  {if $r.alerts}
  <div class="table-responsive"><table class="table">
    <thead><tr><th>Commande</th><th>Facture</th><th>Client</th><th class="num">Facturé</th><th class="num">Payé</th><th class="num">Remboursé</th><th>À vérifier</th><th></th></tr></thead>
    {foreach $r.alerts as $l}{include file="./ligne.tpl" l=$l}{/foreach}
  </table></div>
  {else}<p>Aucune double facture, aucun double paiement, et chaque facture du mois a son paiement.</p>{/if}
</div>

<div class="row">
  <div class="col-lg-7">
    <div class="panel">
      <h3>Calcul du mois</h3>
      <div class="table-responsive"><table class="table">
        <thead><tr><th></th><th class="num">Ventes</th><th class="num">Remboursé</th><th class="num">Net</th><th class="num">Frais</th><th class="num">Retraits</th><th class="num">Dépenses</th></tr></thead>
        {foreach $r.providers as $p}
        <tr><td>{$p.name} ({$p.count})</td><td class="num">{euro c=$p.paiement}</td><td class="num">{euro c=$p.remboursement}</td><td class="num">{euro c=$p.sales}</td><td class="num">{euro c=$p.fees}</td><td class="num">{euro c=$p.retrait}</td><td class="num">{euro c=$p.depense}</td></tr>
        {/foreach}
        <tr class="pf-total"><td colspan="3">Ventes nettes</td><td class="num">{euro c=$r.site}</td><td class="num">{euro c=$r.fees}</td><td colspan="2"></td></tr>
        {foreach $r.adjustments as $a}
        <tr><td colspan="3">{$a.label|escape:'html':'UTF-8'}</td><td class="num">{euro c=$a.amount*100}</td><td colspan="3">{if $can_edit}<form method="post" action="{$self_url|escape:'html':'UTF-8'}" class="pf-mini">{hidden action='adjust_delete'}<input type="hidden" name="id" value="{$a.id_adjust|intval}"><button class="btn btn-link btn-sm">Supprimer</button></form>{/if}</td></tr>
        {/foreach}
        <tr class="pf-total"><td colspan="3">Total du site</td><td class="num">{euro c=$r.total}</td><td colspan="3"></td></tr>
      </table></div>
      <p class="help-block">Les retraits et les dépenses payées avec PayPal ou Mollie ne comptent pas dans les ventes. Factures émises par le site ce mois-ci, avant remboursements : {euro c=$r.invoiced}.</p>
      {if $can_edit}
      <hr><h4>Ajouter une régularisation</h4>
      <form method="post" action="{$self_url|escape:'html':'UTF-8'}" class="pf-inline">{hidden action='adjust'}
        <div class="pf-wide"><label for="pf-al">Libellé</label><input id="pf-al" type="text" name="label" maxlength="150" required></div>
        <div><label for="pf-aa">Montant (- pour retirer)</label><input id="pf-aa" type="text" name="amount" inputmode="decimal" required></div>
        <div><label for="pf-ac">Contrepartie dans</label><select id="pf-ac" name="contrepartie"><option value="">aucun autre mois</option>{foreach $months as $k => $m}{if $k != $period}<option value="{$k}">{$m|escape:'html':'UTF-8'}</option>{/if}{/foreach}</select></div>
        <button class="btn btn-default">Ajouter</button>
      </form>
      {/if}
    </div>
  </div>
  <div class="col-lg-5">
    <div class="panel">
      <h3>Factures du mois</h3>
      <form method="post" action="{$self_url|escape:'html':'UTF-8'}">{hidden action='month'}
        <div class="form-group"><label for="pf-ph">Facture « ventes internet » de la pharmacie, TVAC</label><input id="pf-ph" class="form-control" type="text" inputmode="decimal" name="pharmacy_amount" value="{if $r.pharmacy !== null}{($r.pharmacy/100)|number_format:2:',':''}{/if}"{if !$can_edit} disabled{/if}></div>
        <div class="form-group"><label for="pf-mi">Facture de frais Mollie</label><input id="pf-mi" class="form-control" type="text" inputmode="decimal" name="mollie_invoice" value="{if $r.mollie_invoice !== null}{($r.mollie_invoice/100)|number_format:2:',':''}{/if}"{if !$can_edit} disabled{/if}>
        {if $r.mollie_diff !== null}<p class="help-block">Frais Mollie encodés : {euro c=$r.providers.mollie.fees}. Différence : {euro c=$r.mollie_diff}.</p>{/if}</div>
        <div class="form-group"><label for="pf-no">Note (reprise dans le rapport)</label><textarea id="pf-no" class="form-control" name="note" rows="3"{if !$can_edit} disabled{/if}>{$r.month.note|escape:'html':'UTF-8'}</textarea></div>
        {if $can_edit}<button class="btn btn-primary">Enregistrer</button>{/if}
      </form>
      <hr>
      <form method="post" action="{$self_url|escape:'html':'UTF-8'}">
        {if $closed}{hidden action='reopen'}<button class="btn btn-default">Rouvrir le mois</button>
        {else}{hidden action='close'}<button class="btn btn-default"{if $r.pharmacy === null} disabled title="Encode d'abord la facture de la pharmacie"{/if}><i class="icon-lock"></i> Clôturer le mois</button>{/if}
      </form>
    </div>
    <div class="panel">
      <h3>Soldes en fin de mois</h3>
      <table class="table">{foreach $balances as $k => $b}{if $k != 'virement'}<tr><td>{$provider_names[$k]}</td><td class="num">{euro c=$b}</td></tr>{/if}{/foreach}</table>
      <p class="help-block">Calculés avec les mouvements encodés et le solde de départ des réglages. Compare-les avec Mollie et PayPal.</p>
    </div>
  </div>
</div>
