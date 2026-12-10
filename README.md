# DynamicsPrices

Version en préparation : 3.1.0.

## Présentation

DynamicsPrices est un module externe Dolibarr qui calcule et exploite des prix dynamiques à partir des coûts, prix fournisseurs et coefficients métier.

Depuis la version 3.0, le module dispose d'un prix de revient propre par produit et par entité Multicompany. Ce prix est stocké dans les tables du module, historisé, exposé en API/export et peut être utilisé pour alimenter les coûts de lignes commerciales sans écraser le champ natif Dolibarr `llx_product.cost_price`.

## Fonctionnalités

- Calcul des prix de revient DynamicPrices par couple `entity + product`.
- Historique des recalculs et des valeurs appliquées.
- Calcul métier basé sur la moyenne des prix d'achat unitaires fournisseurs valides multipliée par le coefficient de prix de revient de la catégorie commerciale.
- Fallback configurable lorsque le coût DynamicPrices est absent.
- Recalcul unitaire depuis l'onglet **Prix d'achat** du produit.
- Prévisualisation sans écriture.
- Recalcul de masse avec simulation, confirmation et export CSV.
- Migration non destructive depuis l'ancien comportement.
- Option d'application aux lignes de devis, commandes et factures via `pa_ht`, désactivée par défaut.
- Snapshots des coûts appliqués aux lignes commerciales.
- API REST pour lecture, historique, recalcul et override manuel.
- Export Dolibarr natif des coûts DynamicPrices.
- Traductions `fr_FR`, `en_US`, `es_ES`, `de_DE` et `it_IT`.
- Mise à jour automatique des prix de vente en fonction du prix d'achat moyen et d'un dictionnaire de coefficients dédié.
- Recalcul des kits à partir de la somme des prix de revient DynamicPrices valides de leurs composants, multipliés par les quantités de composition.
- Plus grand nombre de triggers pour couvrir les actions courantes (création, modification, réception d'achat, etc.).
- Calcul automatique des prix de revient à partir des nouveaux dictionnaires et de la moyenne des prix d'achat.
- Alerte sur les kits : si un composant ne possède pas de prix de revient DynamicPrices valide, le calcul du kit est interrompu sans conserver un ancien montant comme s'il était courant.
- Actualisation contrôlée des prix d'achat fournisseur depuis les commandes fournisseurs, avec prise en compte des quantités minimum et conditionnements saisis dans la modale.
- Exclusion des prix fournisseur incomplets du calcul DynamicPrices et refus serveur de toute actualisation vidant la référence fournisseur obligatoire.

## Compatibilité

- Dolibarr v20 ou supérieur.
- PHP 8.0 ou supérieur.
- MySQL/MariaDB via l'abstraction Dolibarr.
- Module externe à installer dans `htdocs/custom/dynamicsprices`.

## Installation

### Depuis une archive ZIP

1. Télécharger l'archive du module.
2. Déployer l'archive via **Accueil > Configuration > Modules > Déployer un module externe**.
3. Activer le module **DynamicsPrices** dans **Configuration > Modules/Applications**.

### Depuis un dépôt Git

```bash
cd htdocs/custom
git clone git@github.com:gitlogin/dynamicsprices.git dynamicsprices
```

Puis activer le module depuis l'administration Dolibarr.

## Configuration

Les réglages se trouvent dans `admin/setup.php`, seul point d'entrée déclaré dans le descripteur du module.

Les onglets internes disponibles sont :

- réglages ;
- compatibilité ;
- migration des coûts ;
- à propos.

Réglages principaux du prix de revient DynamicPrices :

- `DYNAMICPRICES_COST_ENABLE` : active la lecture et le calcul du coût DynamicPrices.
- `DYNAMICPRICES_COST_USE_FOR_SALES` : autorise l'application aux lignes commerciales. Désactivé par défaut.
- `DYNAMICPRICES_COST_LINE_STRATEGY` : stratégie d'application aux lignes.
- `DYNAMICPRICES_COST_LINE_SOURCE_PRIORITY` : ordre automatique des sources à appliquer à la création des lignes commerciales (`dynamicprices`, valeur par défaut Dolibarr, PMP, coût Dolibarr et, si disponible, `pricelist`).
- `DYNAMICPRICES_COST_FALLBACK` : comportement si aucun coût DynamicPrices n'est disponible.
- Formule produit/service : moyenne des prix d'achat unitaires fournisseurs actifs, complets et accessibles x coefficient de prix de revient de la catégorie commerciale.
- Formule kit : somme de `prix de revient DynamicPrices du composant x quantité de composition`.
- `DYNAMICPRICES_COST_INCLUDE_SERVICES` : inclut les services dans le calcul.
- `DYNAMICPRICES_COST_LOG_MODE` : historisation des changements uniquement ou de tous les recalculs.
- `DYNAMICPRICES_COST_ALLOW_MANUAL_OVERRIDE` : autorise l'override manuel via API.
- `DYNAMICPRICES_COST_ALLOW_NATIVE_WRITE` : option legacy pour écrire aussi dans `llx_product.cost_price`. Elle est désactivée par défaut.

### Priorités PriceList (3.0.2)

La version 3.0.2 ajoute **Prix de revient Tarifs Dégréssifs** lorsque PriceList est actif et compatible. Les réglages proposent alors cinq rangs, avec les sélecteurs natifs et l'option **Ignorer ce rang**. L'ordre existant est conservé : l'administrateur peut placer PriceList au rang souhaité, par exemple PriceList → DynamicPrices → prix de revient Dolibarr → PMP → valeur par défaut Dolibarr.

La première source disponible fournit le coût. Zéro est une valeur valide ; un tarif ou un coût absent laisse la place à la source suivante. Une erreur PriceList rencontrée pendant la résolution interrompt l'enregistrement de la ligne. Le rang PriceList reste enregistré par entité lorsqu'il est désactivé ou incompatible : il est affiché comme indisponible et ignoré jusqu'à sa réactivation.

L'aperçu suit le produit et la quantité. Le serveur utilise le document et son tiers pour résoudre les règles PriceList à la création des lignes de devis, commandes et factures, y compris sans navigateur. Un choix manuel autorisé est conservé ; une sélection explicite de PriceList est recalculée côté serveur. Les lignes existantes ne sont pas recalculées par cette intégration. **Valeur par défaut Dolibarr** conserve le coût reçu après les traitements natifs et des autres modules.

Aucune migration SQL n'est nécessaire. Cette évolution ne change ni les prix de vente ni le calcul des coûts produits. L'onglet **Compatibilité** indique la disponibilité de l'intégration. Le contrat et les limites de validation sont décrits dans [l'architecture](docs/ARCHITECTURE_DYNAMIC_COST.md#intégration-optionnelle-pricelist) et le [plan de test](docs/TEST_PLAN_DYNAMIC_COST.md#intégration-pricelist).

### Créations automatiques par Workflow (3.0.3)

Lors de l'insertion d'une ligne de devis, commande ou facture, si l'utilisateur ne possède pas le droit natif de création du document cible, DynamicPrices ignore son recalcul automatique et conserve exactement le coût reçu du traitement natif, y compris zéro ou une valeur nulle. Aucune recherche de tarif, écriture de coût ou création de snapshot DynamicPrices n'est exécutée dans ce cas ; une trace de niveau DEBUG explique le recalcul ignoré sans exposer de montant ni de donnée client.

Un commercial autorisé à signer un devis peut ainsi laisser le module Workflow créer sa commande sans recevoir le droit de créer manuellement des commandes. L'autorisation de l'opération reste gérée par le parcours natif. Les contrôles de consultation Ajax, les contrôles d'entité et d'accès métier des recalculs autorisés, ainsi que les erreurs de calcul restent inchangés. Les administrateurs suivent le même résultat de `hasRight()`.

Aucune migration SQL ni modification des permissions n'est nécessaire. Ce correctif ne traite pas l'erreur native Dolibarr 23.0.2 concernant `fk_user_modif`. La recette du parcours complet est décrite dans le [plan de test](docs/TEST_PLAN_DYNAMIC_COST.md#créations-automatiques-workflow-303).

## Migration

### Key features

- Automatic selling-price updates driven by average purchase price and a dedicated coefficient dictionary.
- Kits recalculated from the sum of the valid DynamicPrices costs of their components multiplied by composition quantities.
- Expanded trigger coverage for common actions (creation, modification, purchase receipt, etc.).
- Automatic cost-price computation from dedicated dictionaries and purchase-price averages.
- Kit calculation is aborted when a component has no valid DynamicPrices cost; incomplete supplier prices are ignored and supplier references cannot be cleared by the module.

### Compatibility

- Dolibarr ≥ 20.0.
- External module installable in `htdocs/custom/dynamicsprices`.

### Installation

#### From a ZIP archive

1. When this version is published as an installable package, download `module_dynamicsprices-3.1.0.zip`.
2. Deploy it via **Home > Setup > Modules > Deploy an external module**.
3. Enable the **DynamicsPrices** module in **Setup > Modules/Applications**.

#### From a Git repository

```bash
cd htdocs/custom
git clone git@github.com:gitlogin/dynamicsprices.git dynamicsprices
```
L'assistant `admin/migrate_dynamic_cost.php` initialise les coûts DynamicPrices sans modifier le coût natif Dolibarr.

Modes disponibles :

- depuis le coût Dolibarr ;
- depuis le calcul moteur DynamicPrices ;
- mixte ;
- aucun, pour simulation ou contrôle.

La migration est filtrée par entité courante, protégée par token CSRF et rejouable grâce à la clé unique `(entity, fk_product)`.

## Utilisation

Sur l'onglet **Prix d'achat** du produit, le module affiche le coût DynamicPrices courant, la source, la règle, le dernier calcul et l'accès à l'historique lorsque l'utilisateur dispose des droits.

Le recalcul de masse est disponible via `cost_mass_update.php`. Il permet de filtrer les produits, prévisualiser les résultats, exporter la simulation en CSV, puis confirmer l'écriture.

Les coûts appliqués aux lignes commerciales sont activables explicitement. Tant que `DYNAMICPRICES_COST_USE_FOR_SALES` reste désactivé, les devis, commandes et factures conservent le comportement Dolibarr standard.

Le **Journal des tarifs fournisseurs** affiche les variations observées et récupérées dans l’entité courante. Le journal est accessible sous **Produits** et sous **Services**. Chaque sous-menu affiche les variations de sa rubrique. Après mise à jour, réactiver le module dans les entités concernées pour actualiser les menus natifs. La tâche native **Rattrapage du journal des tarifs fournisseurs** est à activer dans chaque entité concernée pour compléter les triggers et détecter les suppressions confirmées.

## API et export

Le module expose une API REST dédiée aux coûts DynamicPrices :

- `GET /costs/{product_id}` ;
- `GET /costs/{product_id}/history` ;
- `POST /costs/{product_id}/recalculate` ;
- `POST /costs/recalculate` ;
- `POST /costs/{product_id}/manual` ;
- `DELETE /costs/{product_id}/manual`.

Un export Dolibarr natif `dynamicsprices_dynamic_cost` liste les coûts DynamicPrices produits de l'entité courante.

## Documentation technique

- [Issue 35 — lot A](docs/ISSUE_35_LOT_A_VALIDATION.md) : interrupteur Prix de vente, préférence par entité, verrou PriceList, installation et preuves de test du patch en développement. La validation par seuil reste au lot C.
- [Issue 35 — lot B](docs/ISSUE_35_LOT_B_VALIDATION.md) : installation du journal fournisseur, rattrapage et validation.
- [Issue 35 — lot C](docs/ISSUE_35_LOT_C_VALIDATION.md) : modes, seuils, approbation des ventes et recette.
- [Issue 35 — surveillance tarifaire](docs/ISSUE_35_PRICE_MONITORING.md) : audit préalable, contrats core/PriceList, architecture proposée et lots de réalisation ; fonctionnalité en préparation.
- `docs/technical-audit-dynamic-cost.md` : audit initial.
- `docs/ARCHITECTURE_DYNAMIC_COST.md` : architecture du prix de revient DynamicPrices.
- `docs/MIGRATION_DYNAMIC_COST.md` : procédure de migration.
- `docs/TEST_PLAN_DYNAMIC_COST.md` : plan de test fonctionnel et technique.
- `docs/DEVELOPMENT_RULES_DOLIBARR.md` : règles locales de développement Dolibarr.

## Licence

Code sous GPLv3 ou ultérieure.

### Récapitulatif quotidien des tarifs fournisseurs (lot D, 3.1.0 en préparation)

Actualiser le module dans chaque entité concernée pour créer le suivi des rapports, enregistrer la tâche native **Récapitulatif quotidien des tarifs** et installer le modèle de courriel natif par défaut. Le modèle public est classé sous le nom traduit du module, **Prix de vente dynamiques**. Son habillage reprend la newsletter Les Métiers du Bâtiment avec une carte fluide de 900 px maximum. Les modèles et sélections existants sont conservés.

Le modèle HTML insère la synthèse via `__DYNAMICPRICES_DIGEST_HTML__`. Le titre traduit et l’URL du logo sont disponibles via `__DYNAMICPRICES_TITLE__` et `__DYNAMICPRICES_LOGO_URL__`. Les modèles personnalisés qui utilisent `__DYNAMICPRICES_DIGEST__`, ou omettent la variable de synthèse, conservent leur envoi en texte simple. L’envoi utilise le sujet et le contenu du modèle sans reprendre ses destinataires, pièces jointes ni options d’envoi.

Dans les réglages DynamicPrices, choisir l’heure (08:00 par défaut), le fuseau (celui du serveur par défaut), le modèle et jusqu’à 20 utilisateurs internes de l’entité. Les destinataires doivent disposer des droits de lecture du journal, des fournisseurs, de tous les tiers, des produits et des services. Le récapitulatif couvre les produits et les fournisseurs appartenant à l’entité, y compris les premières observations, les hausses et baisses significatives, les comparaisons impossibles et le nombre de propositions en attente. Il inclut au plus 25 références produit ou service et un lien vers le journal. Une absence de variations ne permet pas de déduire l’état des synchronisations.

L’envoi et la tâche sont désactivés à l’installation. Une fois l’envoi configuré, activer la tâche dans **Travaux planifiés**. Elle contrôle l’heure toutes les cinq minutes par défaut, selon la fréquence effective de l’ordonnanceur Dolibarr. Au premier passage dû, le rapport couvre la période depuis l’heure de coupure de la veille. Ensuite, les passages manqués sont regroupés et une observation arrivée tardivement est rattachée au prochain rapport. Par défaut, une période sans variation ni proposition en attente est enregistrée sans e-mail.

Le résultat et les tentatives sont visibles dans l’onglet du récapitulatif. Une livraison confirmée ne repart pas. Une erreur SMTP confirmée est éligible à une nouvelle tentative au bout de 15 minutes. Une interruption après la prise en charge d’un envoi, ou un résultat que le transport ne confirme pas, est marqué **Incertain** et n’est pas renvoyé automatiquement. Vérifier alors la trace SMTP ou la boîte de réception. Un destinataire dont le droit, le compte ou l’adresse a changé est écarté de cet envoi. Un doublon d’adresse est regroupé au moment de la préparation.

### Notifications NotifHub (lot E, 3.1.0 en préparation)

L’intégration utilise l’API PHP `NotifHubApi::push()` vérifiée sur NotifHub 1.2.1 (GPL v3 ou ultérieure). NotifHub est facultatif. En son absence ou lorsqu’il est désactivé dans l’entité, le journal des tarifs et le récapitulatif par courriel continuent de fonctionner.

Après actualisation de DynamicPrices dans l’entité, ouvrir l’onglet **Notifications NotifHub** des réglages. Choisir **Désactivé**, **Anomalies seules**, **Anomalies et variations significatives** ou **Toutes les variations**. Les hausses et baisses significatives suivent les seuils de signalement de l’entité. Le niveau Toutes les variations inclut les créations et suppressions de tarifs. Les lignes techniques de référence et de pointage ne déclenchent aucune notification.

Sélectionner jusqu’à 20 utilisateurs internes actifs de l’entité disposant des droits de lecture du journal, des fournisseurs, de tous les tiers, des produits et des services. DynamicPrices vérifie ces droits à chaque passage. Chaque notification cible un utilisateur sélectionné et renvoie vers le journal pour le détail.

Activer la tâche **Notifier les variations de tarifs dans NotifHub** depuis les **Travaux planifiés** de Dolibarr. Le niveau et la tâche sont désactivés à l’installation. Par défaut, la tâche vérifie le journal toutes les cinq minutes, selon la fréquence effective de l’ordonnanceur. L’activation du niveau fixe le point de départ au dernier identifiant du journal dans l’entité. Les entrées suivantes sont traitées par lots, y compris celles provenant du rattrapage. Changer de niveau ne rejoue pas les entrées déjà traitées. Quand NotifHub est temporairement indisponible, la tâche peut reprendre les entrées en attente au retour du module. Repasser par **Désactivé** puis réactiver le niveau fixe un nouveau point de départ.
