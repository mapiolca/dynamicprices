# Issue 35 — Lot C — Surveillance et validation des prix de vente

## Configuration de recette

1. Mettre à jour le module par son activation native dans chaque entité concernée pour créer la table des propositions et enregistrer les nouveaux droits. Les constantes existantes et les données de validation sont conservées.
2. Attribuer le droit de configuration à l’administrateur qui pilote la surveillance. Attribuer séparément le droit d’approbation aux responsables. Pour publier une proposition, le compte doit aussi avoir les droits de lecture du journal et du produit, de lecture des fournisseurs et d’écriture du type de produit concerné.
3. Dans **Surveillance des prix de vente**, régler le mode et les seuils propres à l’entité. Les valeurs initiales sont de 5 % pour les signalements et de 15 % pour la validation dans les deux sens. Elles sont modifiables. Pour un catalogue de vente partagé, choisir une seule entité source dans les réglages existants.
4. Ouvrir le journal fournisseur, puis **Suivi des prix de vente** pour consulter les signalements, les alertes, les demandes et les décisions. L’affichage des variations d’achat compare les prix unitaires de même devise au seuil de signalement actuellement configuré.

## Comportement attendu

- **Automatique avec signalement** publie au moyen de la méthode native Dolibarr et conserve une entrée de suivi pour chaque variation significative.
- **Supervisé** publie également et ajoute une alerte dans le suivi. L’envoi quotidien et les notifications NotifHub sont les lots D et E.
- **Validation préalable** conserve le prix publié quand une hausse ou une baisse atteint son seuil. Le premier prix et le passage de zéro à une valeur non nulle sont soumis à approbation. La décision porte sur l’ensemble des niveaux modifiés et tient compte du minimum.
- Un rejet exige un motif. Le même calcul rejeté ne recrée aucune demande. L’approbation contrôle de nouveau le verrou PriceList, les droits, l’entité, les prix publiés, la politique, les sources de coût, le dernier mouvement d’achat observé et les prix des composants du kit. Une demande obsolète exige un nouveau recalcul pour préparer une éventuelle nouvelle proposition.
- Les mises à jour d’achat et le recalcul du coût restent distincts de la décision de publication. Les traitements de masse et la tâche de recalcul existante utilisent la même politique lorsqu’ils publient des ventes. L’API de coût garde son contrat de calcul et n’acquiert pas de point de publication des ventes.

## Recette à exécuter sur instance

Tester les deux sens à la limite du seuil, un prix initial, zéro, un rejet et un rejeu, la modification de la politique ou d’un prix natif entre proposition et approbation, un verrou PriceList apparu après la proposition, un kit simple et un kit dont le tarif d’un composant a changé. Vérifier la file et le bouton sur deux entités avec droits de lecture et d’approbation distincts. Vérifier le recalcul natif par lot et par cron, ainsi que l’abandon d’une publication partielle si le deuxième niveau échoue.

Les tests du dépôt simulent l’interface de base et l’objet natif sur ces chemins. La lecture des sources Dolibarr v20 à v24 et du checkout de développement confirme la signature de publication. La recette interactive, les migrations et la publication native sur une instance Dolibarr restent à vérifier.
