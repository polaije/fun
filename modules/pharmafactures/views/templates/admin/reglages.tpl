<div class="panel">
  <h3>Réglages</h3>
  <form method="post" action="{$self_url|escape:'html':'UTF-8'}">{hidden action='settings'}
    <div class="form-group"><label for="pf-tk">Jeton d'accès Mollie {if $has_token}(enregistré){/if}</label>
      <input id="pf-tk" class="form-control" type="password" name="mollie_token" autocomplete="new-password" placeholder="{if $has_token}laisser vide pour garder le jeton actuel{else}access_…{/if}">
      <p class="help-block">Dans Mollie, crée un jeton d'accès avec la seule permission « balances.read ». Il permet de lire les mouvements, pas de faire un paiement ou un remboursement.</p>
      {if $has_token}<label><input type="checkbox" name="mollie_token_delete" value="1"> Supprimer le jeton</label>{/if}</div>
    <div class="form-group"><label for="pf-to">Différence acceptée entre le site et la pharmacie (€)</label><input id="pf-to" class="form-control" type="text" inputmode="decimal" name="tolerance" value="{($tolerance/100)|number_format:2:',':''}"></div>
    {foreach $open_balances as $k => $b}<div class="form-group"{if $k == 'virement'} style="display:none"{/if}><label for="pf-o-{$k}">Solde {$provider_names[$k]} avant le premier mouvement encodé (€)</label><input id="pf-o-{$k}" class="form-control" type="text" inputmode="decimal" name="open_{$k}" value="{$b|number_format:2:',':''}"></div>{/foreach}
    <button class="btn btn-primary">Enregistrer</button>
  </form>
</div>
