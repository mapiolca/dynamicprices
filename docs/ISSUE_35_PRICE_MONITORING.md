# Issue 35 — Surveillance des variations tarifaires

État au 2026-11-28 : cadrage de développement, pas une annonce de livraison.
Source fonctionnelle : [issue 35](https://github.com/mapiolca/dynamicprices/issues/35), y compris le complément du 20 novembre.
Base examinée : DynamicPrices 3.0.3, commit `b93992b7ffa8c8d5a088cf2e30df6ed3aac59e39`.

Suite du cadrage : le [lot A est implémenté localement](ISSUE_35_LOT_A_VALIDATION.md), avec sa recette et ses limites distinctes de l'architecture future décrite ici. Aucune release ni clôture de l'issue n'est annoncée.

## Audit des mécanismes existants

| Domaine | Implémentation observée | Conséquence pour l'issue |
|---|---|---|
| Coût courant | `DynamicPricesCostService`, table `dynamicprices_product_cost`, clé entité/produit | Réutiliser le moteur et ses règles ; conserver le coût séparé du coût natif. |
| Historique | `dynamicprices_product_cost_log`, snapshots ancien/nouveau coût, contexte et auteur ; mode `changes_only` | Ce journal porte le résultat agrégé du calcul, pas chaque tarif fournisseur. Une hausse et une baisse qui se compensent ne doivent pas disparaître de la surveillance. |
| Simulation | `calculateProductCost()`, aperçu sur prix d'achat, simulation de masse | Réutiliser le calcul sans écriture pour présenter les impacts ; ajouter une simulation des ventes avant leur publication. |
| Écritures des ventes | `dynamicsprices_update_prices_from_base()` et `dynamicsprices_update_kit_prices_from_components()` dans `lib/dynamicsprices.lib.php` | Deux chemins d'écriture à couvrir par la même politique, dont les kits calculés depuis leurs composants. |
| Déclenchement fournisseur | `InterfaceDynamicsPricesTriggers::runTrigger()`, six codes core reconnus, condition `LMDB_SUPPLIER_BUYPRICE_ALTERED` | Dissocier la surveillance de cette option historique de recalcul. Une édition manuelle utilisant l'objet natif est observable. |
| Déduplication actuelle | Ensemble statique de produits déjà traités dans la requête | Ne constitue pas une identité d'événement. Deux modifications successives du même produit peuvent être distinctes ; deux connecteurs doivent converger sans perdre la seconde variation. |
| Recalcul programmé | `Cron_DynamicsPrices::updatePrices()` ; deux moteurs historiques | Réutiliser l'ordonnanceur Dolibarr, ajouter des tâches distinctes pour rattrapage et rapport. |
| Recalcul unitaire | Hook de prix d'achat : coût puis vente | Le verrou et la validation doivent être vérifiés au moment de publier la vente. |
| API et masse des coûts | `recalculateCost()`, `recalculateCosts()`, `cost_mass_update.php` appellent le service de coût | Ces parcours ne publient actuellement pas les ventes. Ne pas leur ajouter cet effet implicitement. |
| PriceList existant | Intégration à la priorité du coût de ligne commerciale, via `get_price()` et `getEffectiveCostPriceForRow()` | Ce contrat choisit un tarif pour un contexte commercial donné ; il ne répond pas à la question « existe-t-il un tarif dégressif pour ce produit ? ». |

L'ancien audit `technical-audit-dynamic-cost.md` décrit l'état préalable à la fonction coût ; ses constats d'absence de tables ou de hooks ne décrivent plus cette base 3.0.3.

### Points à traiter avant la validation des ventes

- Les deux fonctions de vente écrivent directement dans `product_price`, calculent la TVA localement, utilisent `price2num(..., 2)` et ne vérifient pas les erreurs d'écriture avant de compter un succès. Préparer la publication avec `Product::updatePrice()` selon les signatures réellement supportées, puis comparer le prix courant de l'objet et son historique ; conserver les règles de coefficient et de kit.
- Le cron existant ne traite pas un retour négatif du moteur comme un échec transactionnel. Il ne peut pas servir tel quel de preuve de réussite du nouveau workflow.
- Certains contrôles existants (API des coûts, masse, helper `canUseCost()`) accordent un accès par rôle administrateur ou encapsulent `hasRight()`. Toute entrée nouvelle doit contrôler directement la permission et le périmètre des données ; reprendre les contrôles concernés avant de les réutiliser pour une approbation.
- Conserver les protections de partage des prix existantes (`dynamicsprices_can_update_shared_selling_prices()`). Une politique locale ne doit pas permettre à une entité non propriétaire du catalogue partagé de publier un autre prix.

## Contrats core vérifiés par lecture de sources

Vérification du 2026-11-28 dans le dépôt Dolibarr local. Aucun essai d'instance n'est impliqué par ce tableau.

| Dolibarr | Révision du tag | Triggers dans `fourn/class/fournisseur.product.class.php` | Onglet `product/price.php` |
|---|---|---|---|
| 20.0.0 | `697bf01970740a3339cd99cf055b4428fc5e051c` | `SUPPLIER_PRODUCT_BUYPRICE_CREATE/MODIFY/DELETE` | contexte `productpricecard`, hooks `doActions`, `addMoreActionsButtons`, `formObjectOptions` |
| 21.0.0 | `fd970b582a4d8c5779a2958a4e9f4fce225cf085` | même famille `SUPPLIER_PRODUCT_BUYPRICE_*` | même contexte et points d'extension |
| 22.0.0 | `49b9a6d19f3deb6d410c0e9b3310e95be4ea7710` | même famille `SUPPLIER_PRODUCT_BUYPRICE_*` | même contexte et points d'extension |
| 23.0.0 | `57a1f05d490a7a80944a8232e9c613e6556d2704` | `PRODUCT_BUYPRICE_CREATE/MODIFY/DELETE` | même contexte et points d'extension |
| 24.0.0 | `769c7db907099643558e77d7002c109cfda919e5` | même famille `PRODUCT_BUYPRICE_*` | même contexte et points d'extension |
| 25 | non vérifiée | pas de tag `25.0.0` ni branche `25.0` retournés par `ls-remote` lors du contrôle | reste une cible ; ne pas annoncer une validation |

Les liens de preuve peuvent être construits sur ces commits, par exemple [prix fournisseur v24](https://github.com/Dolibarr/dolibarr/blob/769c7db907099643558e77d7002c109cfda919e5/htdocs/fourn/class/fournisseur.product.class.php) et [prix de vente v20](https://github.com/Dolibarr/dolibarr/blob/697bf01970740a3339cd99cf055b4428fc5e051c/htdocs/product/price.php).

Dans le code local Dolibarr `029a92fb538e90db684dec8b6ba80ee5a6638efd`, `update_buyprice()` appelle le trigger MODIFY après l'UPDATE, mais avant l'ajout de la nouvelle ligne de log et le commit. La création appelle le trigger après son log. La suppression appelle le trigger avant le DELETE. Il faut donc relire la ligne fournisseur au bon moment et ne pas supposer un même contrat de journal pour les trois opérations. Aucune affectation `oldcopy` n'a été trouvée dans les fichiers fournisseur des tags ci-dessus ; ne pas la supposer disponible.

Le journal core `product_fournisseur_price_log` est réutilisable pour les données qu'il conserve. Il peut être désactivé par `PRODUCT_PRICE_SUPPLIER_NO_LOG` ; sa table n'a pas de colonne `entity` et doit être restreinte via sa ligne fournisseur propriétaire. Il ne suffit pas à attribuer un connecteur, ni à garantir la reconstruction d'une ligne supprimée.

La signature de `Product::updatePrice()` a également été vérifiée dans `product/class/product.class.php` pour ces cinq tags : mêmes 13 paramètres, de `$newprice` à `$notrigger`. Cela confirme un point d'entrée commun possible ; le comportement complet (prix courant, niveaux, taxes locales, historique et triggers) reste à tester avant remplacement des écritures directes.

## Contrat PriceList à utiliser

Source distante examinée : [PriceList, commit `7bc49bb`](https://github.com/mapiolca/pricelist/tree/7bc49bba7f04fd331447ea93323def9d10e4cdc7), notamment `class/pricelist.class.php` (`get_price`, `fetchBestPriceForEntity`) et `sql/llx_pricelist.sql`.

- Les lignes sont rattachées à `fk_product` et `entity`, avec seuil `from_qty`, prix et/ou remise, ciblages tiers/catégories.
- Cette révision ne comporte ni statut actif/inactif, ni dates de validité sur les lignes PriceList. Il est incorrect d'inventer un filtre `active = 1`.
- `get_price()` cherche un prix pour un tiers, une quantité et un document ; il ne garantit pas l'absence d'autres tarifs ciblés si aucun prix ne correspond à ce contexte.
- Le périmètre de lecture des ventes suit l'entité et `getEntity('productprice')`, pas le seul partage produit.
- Pour cette révision, considérer comme verrouillant tout tarif de vente PriceList applicable dans le périmètre du catalogue, y compris un tarif ciblé, avec une valeur de vente ou remise explicitement renseignée (zéro reste une valeur). Ne pas confondre une règle ne fournissant qu'un coût avec un tarif de vente. Cette interprétation doit être exposée et testée avec l'installation réelle.
- La préférence explicite de l'utilisateur et le verrou calculé sont distincts. Le verrou ne réécrit pas la préférence. Après retrait de la dernière règle bloquante, restaurer la préférence précédente ; en son absence, le défaut est activé. Un simple affichage n'effectue pas de recalcul.
- Si PriceList est actif mais son contrat ne peut pas être vérifié (erreur SQL, schéma incompatible), refuser la publication des ventes et indiquer l'indisponibilité ; ne pas assimiler une erreur à l'absence de tarif.

Il n'existe pas dans la classe examinée de méthode publique dédiée à cette détection. Préférer une API future si elle existe sur la version installée ; à défaut, une lecture bornée du contrat vérifié reste nécessaire. Aucun fichier PriceList ne doit être modifié par ce travail.

## Contrat NotifHub 1.2.1 vérifié

Contrat vérifié dans les sources de la distribution NotifHub 1.2.1, fournie pour l’audit.

### Licence et disponibilité

Les entêtes PHP déclarent GPL v3 ou ultérieure ; `admin/about.php` affiche GPL v3+. Auteur original : Massaoud Bouzenad / DZPROD. L'archive ne contient pas de fichier de licence autonome ; elle référence un `doc/API.md` absent. L'intégration proposée charge l'API installée et n'embarque pas une copie du module tiers.

Le descripteur déclare la version 1.2.1, PHP 7.4 et Dolibarr 17 minimum. Ces déclarations ne constituent pas des tests de compatibilité v20–v25. Le socle DynamicPrices reste PHP 8.0 et Dolibarr v20.

### API réelle

Source examinée : `class/notifhubapi.class.php`, ligne 59 de la distribution 1.2.1.

```php
NotifHubApi::push(
	$db, $module_source, $type, $title, $message,
	$url = '', $fk_user_target = 0, $icon = '', $priority = 0,
	$group_key = null, $flash = null
);
```

| Paramètre / résultat | Contrat observé | Choix DynamicPrices proposé |
|---|---|---|
| Chargement | `dol_include_once('/notifhub/class/notifhubapi.class.php')` | Vérifier d'abord `isModEnabled('notifhub')`, puis classe/méthode publique statique et signature compatible ; déclarer l'indisponibilité sans fatal |
| Source | chaîne obligatoire | `dynamicsprices` |
| Type | `info`, `success`, `warning`, `error` ; valeur inconnue ramenée à `info` | `info` pour variation ordinaire, `warning` pour variation significative/validation, `error` pour anomalie de traitement attestée |
| Destinataire | un `fk_user_target`, ou `0` pour diffusion générale | Une notification par utilisateur interne explicitement sélectionné et autorisé ; pas de diffusion générale de données tarifaires |
| Entité/auteur | `$conf->entity` et `$user->id` globaux, sans paramètre d'entité | Worker exécuté dans la bonne entité, vérifiée avant appel ; ne pas changer les globaux temporairement pour contourner le contexte |
| Regroupement | `group_key`, longueur SQL 128, index non unique | Groupe stable `dynamicsprices:<entity>:product:<id>:<kind>` ; déduplication distincte par événement/version/destinataire |
| Toast | `null`, `flash`, `flash-urgent` ; mauvais code ramené à `null` | `null` en V1 pour limiter le bruit ; aucun toast urgent par défaut |
| Priorité | `0` ou `1` | Haute uniquement pour une action requise/anomalie, configurable ultérieurement |
| Texte/lien | titre SQL 255, URL SQL 255, message texte ; JS échappe titre/message | Messages traduits courts, URL locale construite vers un écran protégé ; pas de token ni donnée secrète |
| Retour | rowid positif à succès, `-1` sur entrée invalide ou erreur SQL | Conserver l'identifiant dans la livraison ; retour non positif = livraison non réussie |

`push()` effectue un INSERT sans contrôle des droits du producteur ou du destinataire, sans vérification d'activation et sans transaction propre. Les lectures NotifHub filtrent entité et cible, mais ne recontrôlent pas les droits DynamicPrices. Le worker doit donc résoudre les utilisateurs autorisés avant appel. Comme une notification peut survivre à un retrait de droit, retenir un texte neutre (« Des variations tarifaires nécessitent votre attention »), sans prix ni nom de produit confidentiel ; la page cible réapplique les droits et le périmètre courant.

`markReadByGroup($db, $user, $group_key)` est également public. Il marque comme lues les notifications du groupe visibles à l'utilisateur ; il ne valide aucune proposition métier. Ne pas appeler cette mutation depuis un simple GET d'affichage. Une éventuelle action explicite « marquer comme lu » doit être protégée par token et rester séparée de l'approbation.

### Idempotence, bruit et indépendance

Deux appels `push()` avec le même `group_key` insèrent deux notifications. L'index `group_key` n'est pas unique et la liste du dropdown ne fusionne pas les lignes dans le code examiné. Les quatre niveaux doivent être filtrés avant création des livraisons :

| Niveau | Événements envoyés |
|---|---|
| Désactivé | aucun |
| Anomalies seules | erreurs métier attestées et variations non calculables ; une attente de validation n'est pas automatiquement une erreur |
| Anomalies et variations significatives | précédents + seuil de signalement atteint et propositions nécessitant validation |
| Toutes les variations | précédents + toutes les variations réelles observées ; aucun recalcul inchangé |

La création d'une proposition ne doit pas produire deux notifications parce que sa variation source a déjà été signalée : préparer une seule livraison pour le même changement et destinataire, avec la priorité la plus élevée et le lien utile. En cas de rafale, prévoir un regroupement temporel borné par produit/destinataire et une synthèse ; le mode « toutes » inclut toutes les variations dans le journal et dans la synthèse, sans imposer un toast pour chacune.

La livraison NotifHub et son acquittement dans le module peuvent partager une transaction sur le même `$db` : verrouiller la livraison, appeler `push()`, persister le rowid et l'état, puis commit. Contrainte unique côté DynamicPrices et test de concurrence requis. Vérifier en intégration l'utilisation de la même connexion et le comportement des commits natifs ; ne pas annoncer une garantie avant ce test.

NotifHub possède une purge native avec rétention par défaut 30 jours. Son dropdown ne peut pas constituer le journal d'audit durable. Conserver événements et décisions dans DynamicPrices selon la politique de conservation définie pour l'entreprise.

Si NotifHub est absent/inactif/incompatible ou que l'insertion échoue, le journal et le rapport email continuent. Préserver les livraisons en attente avec un état explicite. À la réactivation, ne pas rejouer sans borne tout l'historique : proposer une synthèse des événements récents encore pertinents. L'activation de l'intégration est indépendante du rapport email et n'active aucun module tiers à la place de l'administrateur.

### Preuves obtenues et limites

Lecture des sources de l'archive et exécution de la méthode `push()` originale, sans modification, sous PHP 8.5.7 avec doublure SQL en mémoire et helpers simulés. Sept assertions réussies : deux insertions pour la même clé, auteur/entité globaux et cible, conservation du groupe/absence de toast, rejet d'une source vide sans requête, type invalide ramené à `info`, flash invalide ramené à `null`, erreur SQL retournée `-1`.

Il s'agit d'une simulation du contrat, pas d'une installation NotifHub ni d'un test de transaction MySQL. Les dix fichiers PHP livrés passent `php -l` sous PHP 8.5.7. PHPStan, comportement du dropdown en navigateur, notifications réelles et compatibilité de cette archive avec chaque version Dolibarr restent non exécutés.

## Architecture proposée — non implémentée

### Séparer observation, calcul et publication

1. L'achat fournisseur reste sous le contrôle de son objet natif et de sa transaction.
2. Une observation est enregistrée dans le module, avec référence à la ligne fournisseur et instantanés minimaux justifiés pour l'audit.
3. Un traitement différé après persistance calcule les coûts et prépare les ventes avec les moteurs existants.
4. Une politique unique décide : vente exclue, automatique, signalement, proposition en attente ou erreur.
5. La publication autorisée utilise la méthode native produit. Le refus d'une vente ne doit jamais faire échouer la mise à jour d'achat.

Éviter email, NotifHub et publication de vente à l'intérieur de la transaction d'achat : ces effets pourraient partir avant un rollback externe. Un échec de surveillance doit être diagnostiqué et récupérable par rattrapage, sans lever artificiellement une erreur contre l'achat. Une erreur de persistance ne doit pas devenir une variation « traitée ».

### Données du module proposées

Toutes les tables métier portent `entity`, des index courts et aucune FK SQL dure vers le core. Les références produit/fournisseur sont des `fk_*` ; références et libellés vivants restent dans les objets sources.

| Table logique | Contenu et identité |
|---|---|
| Gestion des ventes | préférence explicite par entité/produit, auteur, dates ; absence de ligne = défaut activé ; verrou PriceList calculé |
| État fournisseur observé | clé entité/ligne fournisseur, empreinte canonique, dernière valeur/unité/devise observée et révision ; première lecture = état initial, pas variation fictive |
| Événement tarifaire | identifiant stable d'observation, produit/fournisseur/ligne, ancien/nouveau prix unitaire et quantité/devise nécessaires à l'instantané historique, date, auteur et origine connue ou inconnue, état de traitement |
| Proposition de ventes | entité/produit, version du calcul, statut, version de politique, valeurs de référence et coût de référence figés |
| Lignes de proposition | niveau tarifaire, HT/TTC/type de base/TVA/minimum requis par la publication et par l'aperçu |
| Décision | proposition/version, acteur, date, approbation/rejet et motif ; pas de mutation silencieuse de l'historique |
| Rapport et livraisons | fenêtre figée, bornes d'événements, destinataires autorisés, état et tentatives ; unicité par entité/fenêtre/destination |

Les instantanés de prix constituent une exception historique nécessaire : une validation doit porter sur des valeurs immuables identifiables. Une référence vers une ligne fournisseur seule ne permettrait pas de retrouver un prix modifié ou supprimé.

Déduplication : utiliser les identifiants des événements du log natif quand disponibles, sinon une révision atomique de l'état observé. Une empreinte ancien/nouveau seule perdrait un mouvement réel `A → B → A → B`. Le rattrapage ne peut restituer toutes les valeurs intermédiaires d'un connecteur écrivant directement en SQL sans historique ; signaler cette limite et ne pas inventer l'origine.

### Politique et validations

- Politique d'entreprise par entité, conformément aux constantes métier Multicompany ; si un même catalogue de vente est partagé, appliquer aussi l'entité source déjà configurée. Une politique commune à plusieurs entités exigerait un choix explicite d'administration.
- Trois modes : automatique avec signalement, supervisé avec notifications, validation préalable des ventes significatives. Le mode supervisé conserve la publication automatique ; le troisième seul bloque en attente d'approbation. Documenter ce choix dans l'interface.
- Seuils hausse/baisse paramétrables ; 5 % et 15 % ne sont pas des règles métier imposées. Définir explicitement le seuil de signalement et celui de validation, et comparer à la fois les variations d'achat et les propositions de vente selon leur finalité.
- Définition proposée : égalité au seuil = seuil atteint. Ancien prix zéro/nouveau non nul = variation non calculable en pourcentage, anomalie et validation requise en mode validation. Zéro vers zéro = pas de variation. Absence, erreur, zéro et suppression restent distincts.
- Avant approbation : contrôler permission directe, périmètre, état de gestion, PriceList, prix publié courant, coût actuel et version de politique. Si l'une des références a changé, rendre la proposition obsolète et préparer une nouvelle proposition. Ne pas approuver un calcul périmé.
- Rejet : conserver le prix publié, historiser l'acteur et le motif ; un recalcul identique ne doit pas recréer une demande identique. Un changement réel de sources ou de politique peut créer une nouvelle version.
- Réactivation volontaire : recalculer le coût actuel et préparer immédiatement la vente dans le même orchestrateur. Le workflow de validation s'applique ; le bouton ne doit pas publier directement en contournant la politique.
- Prévoir une résolution de politique pouvant ultérieurement accepter fournisseur/catégorie ; seule la règle globale est fournie en V1.

### Rapport et notifications

- Déclarer un cron de rattrapage et un cron de rapport dans le descripteur ; la périodicité native déclenche le worker, qui vérifie l'heure configurée (08:00 par défaut) dans le fuseau de l'entité et les exécutions manquées. Ne pas promettre 08:00 si l'ordonnanceur externe ne tourne qu'une fois par jour à une autre heure.
- Rapport facultatif, destinataires internes configurés via sélecteurs natifs ; ne pas leur envoyer des données hors de leur périmètre. Modèle d'email natif, sélection validée par type et entité. Évaluer Notifications pour les événements CRUD ; le rapport agrégé périodique peut justifier un envoi spécifique avec les classes email Dolibarr, à documenter à l'implémentation.
- Fenêtre de rapport fondée sur des bornes persistées d'événements réellement traités ; figer le contenu pendant les tentatives. Après une exécution manquée, reprendre depuis le dernier rapport abouti ; définir une option explicite pour les journées sans variation.
- Journaliser séparément les livraisons par destinataire. Une panne entre acceptation SMTP et acquittement SQL empêche une garantie absolue « exactement une fois » ; rendre cet état ambigu visible et ne pas renvoyer automatiquement à l'aveugle.
- Ne signaler une synchronisation échouée ou périmée que si une source fiable l'atteste. L'absence de variation ne prouve ni un échec ni une synchronisation réussie.
- NotifHub : utiliser exclusivement le contrat 1.2.1 décrit ci-dessus. La lecture de la distribution a permis de vérifier l’API et les mentions de licence. L'adaptateur DynamicPrices reste à implémenter et à tester sur instance.

## Interface, permissions et points d'entrée proposés

- Réglages : onglets internes de `admin/setup.php` pour la surveillance et le rapport, avec contrôle de rôle administrateur natif et droits de configuration. Conserver un seul point d'entrée `config_page_url`. Modes et destinataires via Select2/multiselect2, booléens via switches natifs, aucune case brute.
- Produit : contrôle de gestion dans le seul onglet Prix de vente via `productpricecard`, état effectif et motif de verrou lisibles ; ne pas ajouter le switch à la fiche générale ou à Prix d'achat. POST tokenisé puis redirection, sans écriture pendant le rendu.
- Journal : liste native filtrable (produit, fournisseur, dates, sens, importance, origine, décision, statut). Pagination et filtres SQL, colonnes configurables, état vide natif. Un journal strictement limité à l'entité n'a pas besoin d'une colonne Environnement ; l'ajouter avec filtre natif si une consultation partagée est ensuite autorisée.
- Proposition : valeurs publiées/proposées par niveau, coût de référence, marge sur coût et taux de marque clairement distingués ; montant de marge via helpers natifs, ratio indisponible si dénominateur nul. Actions approuver/rejeter protégées par droits et CSRF, contrôle de concurrence et message d'obsolescence.
- Permissions distinctes proposées : lire surveillance, gérer l'exclusion produit, approuver/rejeter, configurer. Utiliser directement `$user->hasRight()` à chaque entrée et conserver les restrictions produit/service natives. Aucun administrateur n'obtient un droit métier implicite. Allouer les offsets après inventaire des valeurs existantes, sans renumérotation.
- API : lecture du journal/des propositions avec pagination ; mutation de préférence et décision explicite via authentification native. Réutiliser le même service que l'interface. L'API actuelle des coûts garde son contrat sans publication supplémentaire implicite.
- Worker : exécution par un utilisateur de service autorisé, dans le contexte natif de l'entité. Les droits du responsable de synchronisation fournisseur ne doivent pas devenir une condition artificielle bloquant l'achat ; l'observation native et le traitement autorisé différé sont séparés.
- Événements métier : si les propositions sont des objets `CommonObject`, préfixe stable et seuls codes custom CREATE/UPDATE/DELETE ; approbation, rejet et obsolescence portés par `context`/`oldcopy`. Agenda/Notifications natifs configurables si exposés, sans email parallèle depuis une page ni `ActionComm` dupliqué. Le canal NotifHub garde sa configuration indépendante.

## Matrice d'impact du développement

| Domaine | Impact prévu |
|---|---|
| SQL/migrations | nouvelles tables module et index ; initialisation sans fausse variation, reprise conservatrice |
| Service de coût | réutilisation des calculs, aucune écriture automatique de `product.cost_price` ; isoler préparation et publication |
| Ventes et kits | remplacer les deux écritures directes par publication native contrôlée ; même politique sur chaque voie |
| Droits/entités/CSRF | contrôles directs aux nouvelles entrées et correction des raccourcis existants dans les chemins réutilisés |
| Interface/traductions | hooks Prix de vente, journal, validation, réglages internes, français et anglais |
| API/masse/cron | préférence et workflow communs, résultat transactionnel réel, observation de rattrapage et rapport déclaré |
| Agenda/Notifications | uniquement événements utiles configurables par les mécanismes natifs ; rapport périodique distinct justifié |
| Documents/numérotation/catégories | aucun nouveau document PDF ni numéro métier prévu ; catégories uniquement comme extension future de politique |
| Publication | version et changelog à traiter lors de la livraison du code ; aucune version fonctionnelle publiée par ce cadrage |

## Lots de réalisation et critères de sortie

| Lot | Résultat attendu | Preuve requise |
|---|---|---|
| A | Préférence dans Prix de vente, verrou PriceList, contrôle serveur commun aux deux écritures de vente | Désactivation/verrou sans écriture de vente ; coûts et achats préservés ; restauration du choix ; entités et erreurs couvertes |
| B | Observation par triggers et rattrapage, journal natif du module | Modifications manuelles/connecteurs, créations/suppressions, rejeux, mouvements successifs et rollback achat |
| C | Préparation/publication native, trois politiques, approbation et rejet | Hausse/baisse/zéro, conflits de versions, kits, masse, API et transactions |
| D | Rapport quotidien configurable, livraisons et reprise | Heure/fuseau, absence de variations, retard, erreur SMTP et tentatives partielles |
| E | Adaptateur NotifHub réel | Licence et API vérifiées, absence du module, quatre niveaux, déduplication et bruit |
| F | Parcours complets, migrations et publication | Matrice v20 à v25, PHP compatible avec chaque core, deux entités, instance réelle et documentation des limites |

Le lot A doit rester une fondation : sa réactivation ne peut être annoncée conforme à toute l'issue tant que le lot C n'intègre pas la validation. L'issue reste ouverte jusqu'à couverture de tous les critères.

Dépendances : A prépare le contrôle des ventes ; B peut avancer avec des calculs sans publication ; C dépend de A et B pour le parcours complet ; D dépend du journal B et des états C ; E dépend du journal et des livraisons communes à D, avec API NotifHub désormais identifiée ; F valide leur combinaison. Développer A à C avant une activation de production du nouveau mécanisme.

Arbitrages métier restant à confirmer à l'implémentation : valeurs initiales des seuils et comparaison sur achat/vente, responsables destinataires et droits associés, envoi ou non des rapports vides, délai de regroupement/limite de bruit, durée de conservation, et choix d'un délai maximal si l'actualisation des ventes passe en traitement différé. Ces paramètres ne sont pas déduits de l'archive NotifHub.

## Validation à exécuter pour les développements

Tests ciblés : défaut activé, choix explicite désactivé, verrou PriceList, règle de coût seule, tarif zéro, tarifs ciblés, changement de partage, erreur de lecture, retrait de tarif et préférence retrouvée. Vérifier aussi les refus pour utilisateur sans droit, administrateur sans permission, externe, entité inaccessible, token absent/invalide et URL directe.

Parcours : trigger fournisseur, cron, deux moteurs de ventes, kits dans les deux modes, bouton produit, API des coûts et masse. Confirmer qu'aucun de ces chemins ne peut publier une vente exclue, et que les parcours de coût continuent de fonctionner.

Avant release : installation/réactivation conservatrice, migration rejouée, préfixe SQL long, tests de concurrence, tests des rapports et notifications en environnement dédié. Aucun essai réel de ces nouvelles fonctions n'a été réalisé dans ce cadrage ; PHPStan et les scénarios métier du nouveau workflow restent à exécuter lors des lots correspondants.

## Contrôles du cadrage effectués le 2026-11-28

Ces résultats concernent le code existant `b93992b`, sous PHP CLI 8.5.7, avec les doublures des scripts du dépôt. Ils ne valident aucune fonction nouvelle de surveillance.

- `php test/dynamicpricescostservice_test.php` : réussi.
- `php test/commercial_line_cost_test.php` : réussi.
- `php test/commercial_line_cost_endpoint_test.php` : réussi, 53 scénarios isolés annoncés par le script.
- `node test/commercial_line_cost_browser_test.cjs` : non exécuté jusqu'aux scénarios ; démarrage en échec car `playwright` est absent. Aucune dépendance installée pour ce cadrage documentaire.
- PHPStan : aucun exécutable trouvé dans le PATH ni configuration/exécutable versionné dans le module ; non exécuté. Aucun PHP modifié.
- Aucun accès à une instance déployée, aucune modification de configuration ni envoi d'email/notification. Tests métier réels, MySQL/MariaDB et Multicompany non exécutés.
- Revue finale des fichiers documentaires modifiés, liens locaux et `git diff --check`.

## Lot F — Validation de la branche d’intégration

Base vérifiée le 2026-12-10 à `0f026a7fc865f63b8a7a438c9abd0c9a6219d0a6` après fusion du [modèle HTML](https://github.com/mapiolca/dynamicprices/pull/42). La référence de départ pour la mise à jour est [la version 3.0.4](https://github.com/mapiolca/dynamicprices/releases/tag/3.0.4), commit `ef65ebc052595361cf70191cfa27d89001621b06`.

### Vérifications exécutées

- Les scripts PHP du dépôt réussissent sous PHP CLI 8.5.7. Le test de soumission fournisseur émet quatre avis de dépréciation liés aux propriétés dynamiques de sa doublure de trigger. Les tests de journal et de récapitulatif tournent sur SQLite, avec envoi simulé.
- Le test de gestion des ventes passe 178 assertions avec SQL simulé. Il vérifie notamment que le cron recalcule le coût et conserve le prix de vente en présence d’un verrou PriceList, dans chacun des deux moteurs.
- Les six révisions Dolibarr épinglées dans le [workflow CI](../.github/workflows/php.yml) passent chacune 183 assertions en local sous PHP 8.5.7, avec les classes `HookManager` et `CommonHookActions` natives. La CI ajoute les couples 20/PHP 8.0, 21–22/PHP 8.2, 23–24/PHP 8.3 et 25 alpha/PHP 8.4. Le test simule la base et les objets métier. La référence 25 est une préversion.
- L’adaptateur NotifHub a également passé le test SQLite avec la classe de l’API de la [version 1.2.1 d’origine](https://github.com/mapiolca/notifhub/releases/tag/1.2.1). PHPStan n’a pas été exécuté, faute d’outillage local configuré.
- Le journal et l’écran À propos s’ouvrent sur develop. La version affichée est 3.1.0. Cette valeur ne permet pas d’identifier la révision servie. Aucun essai de mise à jour ni nouvel envoi SMTP n’a été réalisé pendant ce passage.
- Les recettes réelles précédentes sont rattachées à leurs propres commits. Voir [journal et API](https://github.com/mapiolca/dynamicprices/pull/37#issuecomment-7359600908), [modes et seuils](https://github.com/mapiolca/dynamicprices/pull/38#issuecomment-7361425943), [nouvelle proposition après obsolescence](https://github.com/mapiolca/dynamicprices/pull/39#issuecomment-7369371325), [récapitulatif SMTP](https://github.com/mapiolca/dynamicprices/pull/41#issuecomment-7438798669) et [NotifHub](https://github.com/mapiolca/dynamicprices/pull/43#issuecomment-7460738006).

### Recette d’instance avant fusion de la PR #36

| Scénario | Résultat à constater |
| --- | --- |
| Mise à jour depuis la 3.0.4 | Sur une copie de recette avec les données et réglages 3.0.4, établir l’état initial en TEST 1 et TEST 2. Déployer le commit candidat, actualiser le module dans les deux entités, puis rejouer l’actualisation. Vérifier les tables, les hooks, les menus, les modèles existants, les tâches activées ou désactivées, les attributions et les réglages. Comparer les coûts existants et le prix de revient natif. |
| PriceList, kits, liste et cron | Utiliser un produit et un kit fictifs avec des prix publiés connus. Poser un tarif dégressif actif sur le produit à verrouiller, puis effectuer le recalcul ciblé, le recalcul en masse et le lancement natif de la tâche de vente avec un périmètre de recette. Vérifier que le coût est recalculé, que les ventes verrouillées et leur historique restent stables, que l’achat reste modifiable et que le motif du verrou est visible. Retirer le tarif et vérifier la préférence antérieure ainsi que les deux modes de calcul des kits. |
| Compte associé à la tâche de vente | Sur une entité de recette isolée, exécuter le travail natif avec un compte interne sans droit de vente ni droit `cost/massupdate`. Vérifier le recalcul, l’auteur dans l’historique, l’absence d’écriture hors entité et l’application du verrou et du circuit d’approbation. Vérifier aussi qu’un utilisateur sans droits ne peut pas publier via un parcours interactif. Les deux moteurs et le rejeu d’une proposition de kit sont couverts par les tests avec SQL simulé. |
| Deux connecteurs de recette | Avec deux connecteurs déjà isolés des catalogues réels, consigner leur version et la ligne native ciblée. Écrire une variation, rejouer la même valeur depuis l’autre connecteur, lancer deux rattrapages puis produire une seconde variation réelle. Attendre une entrée pour chaque changement réel, zéro pour les rejeux, et aucune entrée de l’autre entité. Les écritures SQL sans historique peuvent perdre des valeurs intermédiaires et ne permettent pas toujours d’identifier leur origine. |
| Récapitulatif et NotifHub après intégration | Avec les destinataires de test autorisés, vérifier le modèle HTML et le modèle texte existant, le cloisonnement des deux entités et un rejeu sans doublon. |
| Logo du récapitulatif dans Mail sur iPhone | Corriger l’intégration MIME du logo. La recette de la PR #42 montrait l’image dans le corps du courriel sur ordinateur, puis une image cassée dans le corps et le logo affiché à part sur iPhone. Ajouter un test qui contrôle la correspondance entre le Content-ID référencé dans le HTML et la partie image MIME. Envoyer un récapitulatif ponctuel via SMTP sur develop. Vérifier que le logo s’affiche une seule fois dans le corps sur iPhone et sur ordinateur. |
