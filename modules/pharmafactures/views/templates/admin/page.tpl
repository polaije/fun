{function name=euro c=0}{if $c === null}{else}{($c/100)|number_format:2:',':' '} €{/if}{/function}
{function name=hidden action=''}<input type="hidden" name="pf_action" value="{$action|escape:'html':'UTF-8'}">{/function}
<div class="pf">
  <div class="pf-head">
    <a class="btn btn-default" href="{$prev_url|escape:'html':'UTF-8'}" title="Mois précédent"><i class="icon-chevron-left"></i></a>
    <h2>{$month_name|escape:'html':'UTF-8'|capitalize}</h2>
    <a class="btn btn-default" href="{$next_url|escape:'html':'UTF-8'}" title="Mois suivant"><i class="icon-chevron-right"></i></a>
    {if $closed}<span class="label label-success">Clôturé</span>{/if}
    <div class="pf-right">
      <a class="btn btn-default" href="{$pdf_url|escape:'html':'UTF-8'}"><i class="icon-file-text"></i> Rapport PDF</a>
      <a class="btn btn-default" href="{$csv_url|escape:'html':'UTF-8'}"><i class="icon-download"></i> Export Excel (CSV)</a>
    </div>
  </div>
  <ul class="nav nav-tabs" style="margin-bottom:15px">
    {foreach ['controle' => 'Contrôle', 'paiements' => 'Paiements', 'commandes' => 'Commandes', 'import' => 'Import', 'reglages' => 'Réglages'] as $key => $name}
      <li{if $view == $key} class="active"{/if}><a href="{$links[$key]|escape:'html':'UTF-8'}">{$name}</a></li>
    {/foreach}
  </ul>
  {include file="./$view.tpl"}
</div>
