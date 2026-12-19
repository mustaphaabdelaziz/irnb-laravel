---
title: Comment annuler une ou plusieurs transactions
summary: Annulez une transaction saisie deux fois ou par erreur, avec un motif, et saisissez la bonne à sa place si besoin. Aucune transaction n'est jamais supprimée.
pages: [transactions.index, transactions.show, transactions.correct]
keywords: [annuler une transaction, supprimer une transaction, transaction en double, doublon, motif d'annulation, transaction annulée, annulée, corriger une transaction, annuler plusieurs transactions, erreur de saisie, jamais supprimée, archiver]
related: [finance/record-transaction, finance/find-export-import, finance/transaction-history, subscriptions/fix-payment]
---

Vous avez saisi une transaction deux fois ou par erreur ? Annulez-la depuis la liste « Transactions », en indiquant le motif. Rien à recalculer.

Aucune transaction n'est jamais supprimée de l'application, pas même par l'administrateur. Une transaction annulée reste conservée avec son motif, le nom de la personne qui l'a annulée et la date. Elle ne compte plus dans les totaux ni dans le solde de la caisse.

:::example
La facture d'électricité a été saisie deux fois, avec le même montant. On annule la deuxième ligne, le doublon, et on garde la première.
:::

:::step Ouvrez la page « Transactions »
Sur téléphone, ouvrez d'abord le menu avec le bouton ☰. Dans le menu, cliquez sur « Transactions » sous « Finances ». Vous ne la voyez pas ? Cliquez sur « Finances » pour la faire apparaître.
::figure fin-tx-list ring=nav-transactions
:::

:::step Tapez « كهرباء » dans la zone de recherche
Tapez le mot « كهرباء » (électricité) dans la zone « Rechercher ». Il reste deux lignes « فاتورة الكهرباء » (facture d'électricité), avec le même montant et la même caisse. Seule la date diffère. La ligne du haut est la plus récente : c'est le doublon.
::figure fin-tx-search ring=tx-search,tx-row-first
:::

:::step Cliquez sur « Annuler la transaction » sur la ligne en double
À la fin de la ligne, cliquez sur le bouton rouge avec un cercle et une croix. Survolez-le pour voir son nom : « Annuler la transaction ». Sur téléphone, le bouton est en bas de la fiche de la transaction. Vous le trouvez aussi sur la page de la transaction, et sur la ligne du paiement dans la page d'un joueur. Vous ne voyez pas le bouton ? Il vous faut le droit « Supprimer » sur « Transactions ».
::figure fin-tx-duplicate ring=tx-cancel-first zoom=tx-cancel-first
:::

:::step Écrivez le motif de l'annulation
La fenêtre « Annuler la transaction » s'ouvre. Dans la zone « Motif de l'annulation », écrivez un motif court, par exemple « doublon ». Le motif est obligatoire, 500 caractères au maximum. Le bouton « Annuler la transaction » reste inactif tant que vous n'en avez pas écrit un. La fenêtre indique : « Une transaction n'est jamais supprimée : elle reste visible comme annulée, avec le motif, votre nom et la date. ».
::figure fin-tx-cancel-modal ring=tx-cancel-reason
:::

:::step Cliquez sur « Annuler la transaction » pour confirmer
Cliquez sur le bouton rouge « Annuler la transaction » dans la fenêtre. Le message « Transaction annulée. » s'affiche. La transaction quitte la liste, et les chiffres du haut changent.
::figure fin-tx-cancel-modal ring=tx-cancel-confirm zoom=tx-cancel-confirm
:::

:::step Saisissez la bonne transaction à sa place, si besoin
Vous annulez parce que le montant était faux ? Avant de confirmer, cochez « Saisir la transaction corrigée à la place ».
::figure fin-tx-cancel-modal ring=tx-cancel-with-copy zoom=tx-cancel-with-copy
:::

C'est le paiement d'un joueur (une cotisation, un don ou un paiement de dette) ? Les zones du montant, du mode de paiement, de la caisse et de la description apparaissent dans la même fenêtre. Saisissez les bonnes valeurs, puis cliquez sur « Annuler la transaction ». La première est annulée et la seconde enregistrée, ensemble.

Une autre transaction, comme une dépense ou une recette générale ? Le bouton devient « Continuer vers la transaction corrigée ». La page « Corriger la transaction n°… » s'ouvre. C'est le formulaire complet de la transaction, avec une zone « Motif de l'annulation ».

:::step Corrigez les champs et enregistrez
Modifiez ce qui est faux, puis cliquez sur « Annuler l'originale et enregistrer la corrigée ». L'originale est annulée et la bonne enregistrée, ensemble.
::figure fin-tx-correct ring=txf-cancel-reason
:::

La nouvelle transaction porte la mention « Corrige la transaction n°… ». L'annulée porte « Remplacée par n°… », avec un lien vers la nouvelle. Il vous faut le droit « Ajouter » sur « Transactions » pour saisir une bonne transaction à sa place.

:::step Annulez plusieurs transactions à la fois
Cliquez sur la case au début de chaque ligne pour la cocher. Une barre colorée apparaît au-dessus de la liste. Elle indique le nombre de lignes cochées, comme « 1 sélectionné(s) ». La case de l'en-tête de colonne coche toutes les lignes de la page. Le bouton × de la barre vide la sélection.
::figure fin-tx-bulk ring=tx-select-first,tx-bulk-bar
:::

:::step Cliquez sur « Annuler la transaction » dans la barre
Dans la barre, cliquez sur le bouton rouge « Annuler la transaction ». La fenêtre s'ouvre avec un titre comme « Annuler 1 transactions ». Écrivez le motif, le même pour toutes les lignes cochées, puis cliquez sur « Annuler la transaction ». Un message comme « 1 transaction(s) annulée(s). » s'affiche. Pas de transaction corrigée ici : l'annulation groupée n'a pas de remplaçante.
::figure fin-tx-bulk-cancel-modal ring=tx-cancel-reason
:::

La limite est de 500 transactions à la fois. Les transactions d'une saison clôturée ne sont pas annulées.

S'il y en a dans la sélection, l'application les ignore. Elle écrit par exemple : « 3 transaction(s) annulée(s), 2 ignorée(s) (exercice clôturé). »

Une seule transaction d'une saison clôturée ? L'application refuse de l'annuler. Elle écrit : « La saison … est clôturée. Rouvrez-la pour modifier ses transactions. ». Rouvrez d'abord la saison depuis la page « Finances », puis annulez.

:::step Retrouvez les transactions annulées
La liste cache les annulées. Dans la zone d'état, qui affiche « Actives », choisissez « Annulées ». Les lignes apparaissent barrées, avec un badge « Annulée ». Les totaux du haut et l'export Excel suivent ce que vous voyez. Dans l'état « Annulées », les chiffres ne concernent que les annulées, et aucune ne compte dans un solde.
::figure fin-tx-state ring=tx-filter-state zoom=tx-filter-state
:::

:::tip
Modifier le montant, le type ou la catégorie d'une transaction avec le bouton crayon s'enregistre comme une annulation et un remplacement : l'ancienne est annulée et une nouvelle enregistrée à sa place. Les autres champs, comme le titre, la description et la date, se modifient sur place, sans annulation.
:::

:::tip
Deux exceptions. Le paiement d'un joueur garde son type et sa catégorie : seul son montant se corrige. Une dépense liée à un ordre de paiement ou à un achat d'équipement garde son montant, son type et sa catégorie, et ne reçoit pas de transaction corrigée : elle peut seulement être annulée. L'application l'indique et renvoie à la page de l'ordre de paiement ou de l'équipement.
:::

:::tip
La transaction est un paiement de cotisation ? Le plus simple est de la corriger depuis la page du joueur, comme dans « Comment corriger un paiement ou accorder une remise ». L'annuler ici recalcule aussi la dette du joueur.
:::

:::tip
Un paiement de joueur qui lui a laissé de la monnaie due ? L'annuler annule aussi la monnaie, sauf si elle a déjà été rendue ou utilisée : l'application refuse alors. Plusieurs abonnements payés ensemble partagent une seule monnaie : elle ne part qu'avec l'annulation du dernier d'entre eux. Un paiement corrigé garde la monnaie. Annuler la ligne de monnaie elle-même retire son argent de la caisse sans enregistrer de remboursement : pour rendre l'argent, utilisez « Rendre la monnaie » sur la page du joueur.
:::

:::warning
Une transaction ne peut pas être supprimée, et une transaction annulée ne peut pas être rétablie. Annulée par erreur ? Enregistrez une nouvelle transaction avec la bonne valeur. Pour la même raison, un joueur ne peut pas être supprimé définitivement tant qu'il a une transaction, même annulée. Archivez-le plutôt.
:::
