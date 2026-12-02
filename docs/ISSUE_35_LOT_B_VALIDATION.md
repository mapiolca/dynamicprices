# Issue 35 · Lot B · Journal des tarifs fournisseurs

## Installation et utilisation

1. Actualiser le module via l’activation native Dolibarr pour installer la table, le droit, le menu et la tâche planifiée. L’installation de la table conserve les lignes déjà présentes. Le droit ajouté est `45000207`.
2. Attribuer **Consulter le journal des tarifs fournisseurs** aux utilisateurs internes concernés. La liste **Produits/Services → Journal des tarifs fournisseurs** demande aussi les droits natifs Fournisseurs et Produits ou Services. Les tiers sont soumis au périmètre commercial natif et les objets liés aux entités accessibles.
3. Dans chaque entité concernée, activer **Rattrapage du journal des tarifs fournisseurs** dans **Travaux planifiés** et lancer un premier balayage. La tâche est déclarée inactive, avec une fréquence initiale de cinq minutes. Elle inspecte jusqu’à 500 tarifs par passage, mémorise le curseur d’entité et reprend au début en fin de balayage. Des erreurs sur des lignes isolées sont reprises au balayage suivant. La tâche ne dépend pas des droits fonctionnels de son compte de traçabilité.

La liste suit le filtre natif, le tri, la sélection des colonnes et la pagination Dolibarr. Elle présente le prix unitaire HT avant/après, la quantité minimale, l’origine d’observation et l’auteur lorsqu’il est connu. Le format des montants et la précision unitaire viennent de Dolibarr. Les anciens taux de change et devises de référence historiques ne sont pas reconstruits.

## Règles d’observation

- Les triggers natifs de création et de modification s’exécutent dans la transaction d’achat et utilisent le même service que le rattrapage. Le journal participe au commit ou rollback natif. Une erreur du journal est signalée dans les logs et laisse l’achat suivre son parcours natif.
- Le journal est propre à l’entité propriétaire du tarif. Une écriture sur un tarif partagé effectuée dans un autre contexte d’entité est récupérée par le travail planifié de l’entité propriétaire. La consultation est strictement limitée au journal de l’entité courante.
- La dernière révision par entité et ligne fournisseur contient le dernier instantané et le dernier identifiant du journal natif traité. Les révisions d’une observation sont écrites par une seule commande SQL. La clé unique sur l’entité, la ligne et la révision protège les rejeux concurrents. Les entrées natives sont relues dans l’ordre de leur identifiant et les observations consécutives équivalentes sont regroupées. Les états initiaux et les points de reprise techniques restent invisibles en liste.
- Une création remontée par trigger est visible. Le formulaire natif peut créer une ligne vide puis émettre uniquement un trigger de modification. Sans valeur précédente connue, l’événement est affiché comme **Premier tarif observé**. La première lecture par le rattrapage initialise discrètement l’état. Le prix zéro reste une valeur valide.
- En cas de suppression, le core transmet au trigger l’objet produit, tandis que l’identifiant du tarif supprimé reste un argument de la méthode. Le rattrapage confirme la disparition d’un tarif précédemment observé. Il conserve son dernier prix connu et n’attribue pas d’auteur. Un tarif créé et supprimé avant toute observation peut échapper au journal.
- Les écritures SQL directes sont détectées par comparaison avec l’état observé. Les mouvements intermédiaires sans historique natif ne sont pas récupérables. Un connecteur n’est pas identifié à partir du seul compte technique ou d’une variation. Le journal compare le tarif brut HT, la quantité minimale et les informations de devise disponibles dans le tarif et le journal natifs.
- Le lot B observe les achats indépendamment du contrôle des ventes du lot A. L’exploitation des événements pour la validation et la publication relève du lot C, les rapports et notifications des lots suivants.

## Preuves et limites

Lecture des sources dans `htdocs/fourn/class/fournisseur.product.class.php`, des tables fournisseur et journal natif, et des helpers de liste Dolibarr. Le déclenchement natif de la création intervient après l’écriture du log, celui de la modification avant, et la suppression intervient après son trigger.

| Dolibarr | Révision lue | Triggers d’achat | Recette d’instance |
| --- | --- | --- | --- |
| 20.0.0 | `697bf01970740a3339cd99cf055b4428fc5e051c` | `SUPPLIER_PRODUCT_BUYPRICE_*` | À faire |
| 21.0.0 | `fd970b582a4d8c5779a2958a4e9f4fce225cf085` | `SUPPLIER_PRODUCT_BUYPRICE_*` | À faire |
| 22.0.0 | `49b9a6d19f3deb6d410c0e9b3310e95be4ea7710` | `SUPPLIER_PRODUCT_BUYPRICE_*` | À faire |
| 23.0.0 | `57a1f05d490a7a80944a8232e9c613e6556d2704` | `PRODUCT_BUYPRICE_*` | À faire |
| 24.0.0 | `769c7db907099643558e77d7002c109cfda919e5` | `PRODUCT_BUYPRICE_*` | À faire |
| 25.0.0-beta | `596118a580ae16e70c48b6cfb3320f8a082affde` | `PRODUCT_BUYPRICE_*` | À faire sur la bêta |

`php test/supplier_price_journal_test.php` couvre l’état initial, les deux familles de triggers, le rapprochement avec le log natif, la séquence de prix répétée, l’annulation de transaction, l’échec d’écriture, la reprise, le cloisonnement entre entités, le prix zéro, la devise, l’écriture SQL directe et la suppression. Le test charge la classe de base des triggers Dolibarr et simule les appels métier natifs. SQLite exécute le SQL avec adaptation de la DDL et sans verrou de ligne. Le workflow GitHub dispose d’un scénario sur MariaDB avec la DDL du module et le verrou de ligne. Aucun de ces deux tests ne constitue une recette sur une instance Dolibarr avec Multicompany.

La recette sur instance doit vérifier l’installation et la réactivation sans perte des paramètres, les droits et le menu persistés, un aller-retour fiche/API/cron, le refus en URL directe sans droit, les filtres et colonnes dans le navigateur et le résultat de la tâche après deux passages.
