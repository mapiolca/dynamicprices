# Issue 35 — Lot A : gestion des prix de vente

État du 2026-11-28 : implémentation locale sur la base `b93992b7ffa8c8d5a088cf2e30df6ed3aac59e39` (3.0.3), non publiée et non déployée.

## Comportement implémenté

L'onglet natif **Prix de vente** affiche « Prix de vente géré par DynamicPrices ». Le contrôle utilise les pictogrammes natifs d'interrupteur dans un formulaire POST classique ; il fonctionne sans JavaScript. Le formulaire d'édition de prix natif affiche un état en lecture seule, sans formulaire imbriqué. Rien n'est ajouté à la fiche générale ni à l'onglet Prix d'achat.

La préférence est enregistrée dans `dynamicprices_sales_management` par `(entity, fk_product)` : absence de ligne = activé, `managed = 0` = désactivé. Le verrou calculé PriceList ne réécrit jamais cette préférence. Les auteurs de création et dernière modification et les dates sont conservés. Aucun nouvel objet partageable n'est créé : la préférence appartient strictement à l'entité qui exploite le produit, même si celui-ci est partagé.

Quand le produit est exclu, les deux points d'écriture de vente s'abstiennent, y compris la vente des kits depuis leurs composants. Les moteurs de calcul des coûts restent appelés par les parcours existants ; aucune écriture supplémentaire dans `product.cost_price` n'est introduite. Les API et la masse des coûts gardent leur contrat actuel, sans nouvelle publication implicite de ventes. Il n'y a pas de nouvel endpoint de préférence dans ce lot.

## PriceList

Le contrat examiné dans le cadrage ne possède ni statut d'activation ni période de validité. Tant que PriceList est actif, une ligne ayant un prix ou une remise non NULL verrouille le produit : les valeurs zéro, les anciens seuils de quantité nuls et les ciblages tiers/catégories sont inclus. Une ligne ne fournissant qu'un coût ne verrouille pas les ventes. Le périmètre est celui de `getEntity('productprice')`, séparé du partage des produits.

Une lecture échouée, une table absente, un schéma incomplet ou des colonnes étrangères au contrat examiné (notamment un nouveau cycle actif/statut/période) rendent la gestion indisponible. Le motif est visible, et le verrou de vente est conservateur. L'onglet Compatibilité affiche la disponibilité de ce contrat. Aucune classe/API de choix contextuel de prix PriceList n'est détournée pour conclure à l'absence de tarifs.

Au retrait du dernier tarif, ou à la désactivation de PriceList, le choix utilisateur précédent redevient effectif. Un affichage ne recalcule pas les prix. Toute réactivation explicite par POST est refusée tant que le verrou subsiste, y compris si l'interface a été chargée avant l'ajout du tarif.

## Droits, CSRF et réactivation

- Lecture du contrôle dans la page native : utilisateur interne, droit module `cost/read` ou `cost/write`, et accès métier au produit. La page core conserve son propre contrôle natif d'accès.
- Modification de préférence : appel direct à `hasRight('dynamicsprices', 'cost', 'write')`, droit natif `produit/creer` ou `service/creer`, accès métier et partage du produit. Aucun raccourci administrateur.
- Écriture automatique de vente : droit module `cost/write` ou `cost/massupdate`, droit natif correspondant et périmètre produit. Enrichissement omis avec retour neutre si ces droits manquent ; l'achat natif n'est pas refusé artificiellement.
- Cron : droit `cost/massupdate` pour son utilisateur d'exécution, y compris administrateur. Un retour négatif du moteur ou un échec de commit devient un échec visible du job.
- Mutation par l'interface : POST uniquement, valeur `0`/`1`, token Dolibarr obligatoire et comparaison avec le token de session ; `main.inc.php` conserve sa protection. Succès suivi d'une redirection vers l'onglet natif.

Un passage explicite de désactivé à activé recalcule le coût actuel puis les ventes selon les règles existantes : base fournisseur ou coût DynamicPrices, et choix de calcul des kits depuis les composants. Un POST répété vers un état déjà activé ne recalcule pas une seconde fois. Si le coût actuel est indisponible ou l'écriture échoue, la préférence précédente est restaurée par la transaction.

**La validation des prix par seuil n'est pas implémentée dans ce lot.** La réactivation applique le moteur automatique existant ; elle ne représente pas une approbation du futur lot C. Ce lot ne clôture pas l'issue 35.

## Transactions et limites de concurrence

Les mutations de préférence et les publications du module verrouillent la ligne produit puis relisent la préférence et les tarifs concernés dans leur transaction. Aucun cache d'état par produit ne permet de contourner un changement précédent dans la requête. Le contrôle historique des catalogues partagés est conservé et réévalué selon les scopes et l'entité courants.

Les tests SQL ci-dessous sont simulés. Ils ne démontrent ni le comportement réel des verrous InnoDB ni une sérialisation avec toutes les versions de PriceList et connecteurs tiers. Le parcours de publication natif `Product::updatePrice()` et sa migration complète restent au lot C ; les deux écritures historiques sont protégées dans ce lot, leurs erreurs de lecture/écriture sont contrôlées et les valeurs unitaires utilisent `price2num(..., 'MU')`.

Lors d'un appel déjà imbriqué dans une transaction Dolibarr, respecter le résultat final de l'appelant : un commit interne n'est pas une preuve de persistance globale. Les essais réels de concurrence et d'échec transactionnel avec les décorateurs de base restent à exécuter sur instance.

## Installation / mise à jour à recetter

La déclaration du contexte `productpricecard` a été ajoutée au descripteur. Aucun menu ni droit supplémentaire n'est ajouté, aucun ID n'est renuméroté. L'ID existant `450002` et la famille `Les Métiers du Bâtiment` restent inchangés ; aucun nouvel ID n'a été attribué. Les nouvelles tables/index sont chargés par le mécanisme `_load_tables()` existant ; les méthodes de désactivation ne suppriment pas la table de préférence.

Sur une instance de recette, actualiser le module par le mécanisme natif pour installer la nouvelle table et enregistrer le contexte hook, puis vérifier désactivation/réactivation sans perte des réglages et préférences. Le seul remplacement des fichiers d'un module déjà actif ne suffit pas à prouver que le hook est enregistré ni la table créée. Aucun état d'instance n'a été modifié pendant ce travail.

## Vérifications automatisées

```bash
php test/sales_management_test.php
php test/sales_management_test.php /chemin/dolibarr/htdocs
python3 test/sales_management_native_matrix.py /chemin/depot/dolibarr --refs 20.0.0 21.0.0 22.0.0 23.0.0 24.0.0
php test/dynamicpricescostservice_test.php
php test/commercial_line_cost_test.php
php test/commercial_line_cost_endpoint_test.php
```

La matrice utilise sans modification les classes `CommonHookActions` et `HookManager` des révisions Git indiquées, avec objets métier/SQL simulés. Son mode par défaut demande v20 à v25 et retourne un statut non réussi si une révision manque ; une version absente ne devient pas un test vert.

Sous PHP CLI 8.5.7 : 109 assertions réussies avec les gestionnaires natifs de chaque tag v20, v21, v22, v23 et v24 documenté dans le cadrage. La simulation a détecté l'absence de déclaration des propriétés d'erreur attendues par le gestionnaire v20 ; ces propriétés sont maintenant déclarées dans la classe de hooks. Les appels successifs, la consommation des résultats et leur remise à NULL sont testés avec le vrai gestionnaire.

Scénarios couverts : état initial, exclusion, réactivation, POST répété, zéro et remise zéro PriceList, tarif ciblé/coût seul, entités propres/partagées, restitution des préférences, erreurs SQL et schéma inconnu, droits manquants sur utilisateur standard ou administrateur, externe, accès métier refusé, service, API des coûts unitaire/en masse, moteurs de masse et cron, deux modes de kits, token absent/invalide/valide, GET refusé et rendu de formulaire sans imbrication. Les erreurs de début/commit/écriture et un appel imbriqué sont simulés.

Reproduction ciblée avec la fonction de vente extraite de la base `b93992b` : une préférence désactivée n'empêche pas l'ancienne fonction d'écrire une ligne ; la fonction corrigée écrit zéro ligne avec le même cas simulé.

Les tests préexistants de calcul, ligne commerciale et AJAX/triggers passent également (53 scénarios isolés pour le dernier script). Contrôle syntaxique des sept fichiers PHP modifiés ou ajoutés, traductions fr_FR/en_US, noms SQL avec préfixe long, liens documentaires et `git diff --check` : réussis sur l'état local du patch.

## Contrôles non exécutés

- PHPStan : exécutable et configuration spécifiques absents du module ; aucune installation ou suppression d'erreur n'est ajoutée.
- Instance Dolibarr réelle, MySQL/MariaDB, installation/réactivation et partages Multicompany : non exécutés.
- Navigateur : aucun rendu d'instance déployée validé. Les tests du nouveau contrôle exécutent les hooks et vérifient le HTML ; ils ne prouvent pas l'apparence dans le thème actif.
- PHP 8.0 et Dolibarr v25 : non exécutés ; v25 reste une cible non vérifiée. Les tests de gestionnaires natifs sous PHP 8.5.7 ne prouvent pas une compatibilité d'instance avec chaque couple core/PHP.
- À recetter avant déploiement : clavier et lecture seule, native page Prix de vente en français/anglais, modification manuelle fournisseur, cron réel, deux entités avec catalogue partagé, ajout/retrait concurrent de tarif PriceList, et conservation des choix après réactivation du module.

## Fichiers du lot

- `class/dynamicpricessalesmanagement.class.php` : résolution unique de l’état effectif et mutation transactionnelle de la préférence.
- `sql/llx_dynamicprices_sales_management.sql` et `.key.sql` : table et index de préférence.
- `class/actions_dynamicsprices.class.php` : rendu natif, action POST, droits et CSRF ; propriétés de hooks déclarées pour v20.
- `core/modules/modDynamicsPrices.class.php` : déclaration du contexte Prix de vente.
- `lib/dynamicsprices.lib.php` : gardes des deux écritures de vente, partage réévalué, retours d’erreur contrôlés.
- `class/cron_dynamicsprices.class.php` : permission d’exécution, connexion injectée et résultat transactionnel vérifié.
- `admin/compatibility.php` : état du contrat PriceList.
- `langs/fr_FR/dynamicsprices.lang` et `langs/en_US/dynamicsprices.lang` : libellés, états et erreurs.
- `test/sales_management_test.php` et `test/sales_management_native_matrix.py` : scénarios et matrice reproductible.
- `README.md`, `docs/TEST_PLAN_DYNAMIC_COST.md`, `docs/ISSUE_35_PRICE_MONITORING.md` et ce document : avancement, recette et limites. Le cadrage antérieur reste conservé ; aucun historique publié n’est réécrit.
