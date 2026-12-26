<div class="row">
  <div class="col-lg-6"><div class="panel">
    <h3>Récupérer Mollie automatiquement</h3>
    {if $has_token}
      <p>Reprend les paiements, remboursements, frais et retraits de {$month_name|escape:'html':'UTF-8'}. Tu peux relancer sans risque : une ligne déjà connue n'est jamais ajoutée deux fois.</p>
      <form method="post" action="{$self_url|escape:'html':'UTF-8'}">{hidden action='mollie'}<button class="btn btn-primary"{if !$can_edit} disabled{/if}>Récupérer {$month_name|escape:'html':'UTF-8'}</button></form>
    {else}
      <p>Encode d'abord le jeton Mollie dans les <a href="{$links.reglages|escape:'html':'UTF-8'}">réglages</a>.</p>
    {/if}
  </div></div>
  <div class="col-lg-6"><div class="panel">
    <h3>Importer un fichier CSV</h3>
    <form method="post" action="{$self_url|escape:'html':'UTF-8'}" enctype="multipart/form-data">{hidden action='import'}
      <div class="form-group"><input type="file" name="fichier" accept=".csv,.txt" required aria-label="Fichier CSV"></div>
      <button class="btn btn-primary">Importer</button>
    </form>
    <p class="help-block">Le module reconnaît l'export d'activité PayPal, l'export Mollie et ses propres exports CSV. Chaque ligne va dans le mois de sa date.</p>
  </div></div>
</div>
