# Correction des H1 – pharmanovea.com (thème Etrend Vitamin 1.0.4)

Fichiers à copier dans `themes/etrend-vitamin/` sur le serveur, en gardant les chemins, puis vider le cache (Paramètres avancés > Performances).

- `templates/index.tpl` : H1 unique de l'accueil, en FR et NL selon la langue
- `templates/_partials/header.tpl` : le logo n'est plus un H1
- `templates/catalog/_partials/miniatures/product.tpl` : noms des produits en H3 (au lieu de H1)
- `templates/catalog/_partials/miniatures/category.tpl` : sous-catégories en H2
- `modules/ps_supplierlist/views/templates/hook/ps_supplierlist.tpl` : titre « Fournisseurs » en paragraphe
- `assets/css/custom.css` : style du nouveau H1 (vos réglages existants sont conservés)

`etrend-vitamin-h1.patch` montre les différences avec le thème d'origine.
