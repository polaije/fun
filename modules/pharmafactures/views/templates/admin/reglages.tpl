<div class="panel">
  <h3>Réglages</h3>
  <form method="post" action="{$self_url|escape:'html':'UTF-8'}">{hidden action='settings'}
    <div class="form-group"><label for="pf-to">Différence normale entre le site et la pharmacie (€)</label><input id="pf-to" class="form-control" type="text" inputmode="decimal" name="tolerance" value="{($tolerance/100)|number_format:2:',':''}"></div>
    <button class="btn btn-primary">Enregistrer</button>
  </form>
</div>
