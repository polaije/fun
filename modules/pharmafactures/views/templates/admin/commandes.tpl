<div class="panel">
  <h3>Commandes facturées ou payées en {$month_name|escape:'html':'UTF-8'} <span class="badge">{$r.orders|count}</span></h3>
  <div class="table-responsive"><table class="table">
    <thead><tr><th>Commande</th><th>Facture</th><th>Client</th><th class="num">Facturé</th><th class="num">Payé</th><th class="num">Remboursé</th><th>Remarques</th><th></th></tr></thead>
    {foreach $r.orders as $l}{include file="./ligne.tpl" l=$l}{foreachelse}<tr><td colspan="8">Aucune commande ce mois-ci.</td></tr>{/foreach}
  </table></div>
</div>
