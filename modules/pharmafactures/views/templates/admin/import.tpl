<div class="panel">
  <h3>Importer un export Mollie ou PayPal</h3>
  <form method="post" action="{$self_url|escape:'html':'UTF-8'}" enctype="multipart/form-data">{hidden action='import'}
    <div class="form-group"><input type="file" name="fichier" accept=".csv,.txt" required aria-label="Fichier CSV"></div>
    <button class="btn btn-primary">Importer</button>
  </form>
  <p class="help-block">Le module reconnaît tout seul l'export CSV de Mollie, le rapport d'activité CSV de PayPal et ses propres exports. Chaque ligne va dans le mois de sa date. Tu peux réimporter le même fichier : une ligne déjà connue n'est pas ajoutée deux fois.</p>
  <p class="help-block">Les virements s'encodent dans l'onglet <a href="{$links.paiements|escape:'html':'UTF-8'}">Paiements</a>, ou avec le bouton « Encoder le paiement » à côté de la commande.</p>
</div>
