---
title: Comment gérer la saison financière et le budget
summary: Fixez le budget de la saison actuelle, puis clôturez-la à la fin et rouvrez-la si besoin.
module: finance
pages: [finance.index, finance.settings]
keywords: [saison, exercice fiscal, budget, clôturer l'année, rouvrir, solde initial, report du solde, paramètres financiers, ajouter une année, supprimer l'année]
related: [finance/dashboard-report, finance/record-transaction, finance/cancel-transaction]
---

Chaque saison a ses chiffres : un solde initial, des revenus, des dépenses et un budget prévu. À la fin de la saison, vous la clôturez : son solde est reporté sur la saison suivante.

:::example
La saison passée est clôturée, et elle a reporté 120 000,00 sur la saison actuelle. Le trésorier fixe le budget « Équipement » à 30 000,00, puis clôture la saison à la fin.
:::

:::step Ouvrez la page « Finances »
Sur un téléphone, ouvrez d'abord le menu avec le bouton ☰. Dans le menu, cliquez sur « Finances », le dernier élément du groupe « Finances ». Vous ne le voyez pas ? Cliquez sur le titre « Finances » pour afficher le groupe. La page montre les chiffres de la saison actuelle.
::figure fin-dashboard-settings-link ring=nav-finance
:::

:::step Cliquez sur le bouton « Paramètres financiers »
En haut de la page, cliquez sur le premier bouton blanc en partant de la droite, avec l'icône des réglages. Passez la souris dessus : son nom « Paramètres financiers » s'affiche. Vous ne voyez pas le bouton ? Il vous faut la permission « Modifier » sur « Finances ».
::figure fin-dashboard-settings-link ring=fin-settings-link zoom=fin-settings-link
:::

:::step Vérifiez la saison dans la carte « Budget »
Descendez jusqu'à la carte « Budget ». Pour descendre, tournez la molette de la souris vers vous, ou glissez deux doigts sur le pavé tactile. Sur un téléphone, faites glisser l'écran vers le haut avec le doigt. Vérifiez que la saison actuelle est choisie. Changez-la seulement pour modifier une autre saison.
::figure fin-budget ring=budget-season
:::

:::step Tapez le montant prévu pour chaque catégorie
Chaque catégorie a un seul champ. Pour « Équipement », tapez 30000. Tapez 0 pour retirer la ligne de la catégorie du budget.
::figure fin-budget ring=budget-line-eqp
:::

:::step Cliquez sur « Enregistrer le budget »
Le message « Budget enregistré. » s'affiche. Le bouton est en haut de la carte, à côté du nom de la saison.
::figure fin-budget ring=budget-save zoom=budget-save
:::

:::step Cliquez sur le bouton « Clôturer l'année » à la fin de la saison
Remontez en haut de la page, jusqu'au tableau « Exercice fiscal ». Pour remonter, tournez la molette de la souris loin de vous, ou glissez deux doigts sur le pavé tactile. Sur un téléphone, faites glisser l'écran vers le bas avec le doigt. Cliquez sur le petit bouton de la ligne de la saison ouverte. Passez la souris dessus : son nom « Clôturer l'année » s'affiche. La deuxième ligne est la saison passée, clôturée, avec le bouton « Rouvrir ».
::figure fin-seasons ring=fy-close-current zoom=fy-close-current
:::

:::step Confirmez la clôture
Une fenêtre s'ouvre : « Clôturer cette année ? Les transactions seront verrouillées et le solde reporté à l'année suivante. ». Cliquez sur « Clôturer l'année ». Le message « Exercice … clôturé. Solde reporté sur …. » s'affiche.
::figure fin-close-confirm ring=confirm-ok zoom=confirm-ok
:::

:::warning
La clôture verrouille toutes les transactions de la saison. Vous ne pouvez plus en ajouter, en modifier ni en annuler. Il faut corriger quelque chose ? Cliquez sur « Rouvrir » sur la saison clôturée, puis clôturez-la à nouveau après la correction.
:::

:::tip
Une nouvelle saison commence toute seule avec la première transaction datée dans cette saison. « Ajouter une année » ne sert que pour fixer son solde initial à l'avance.
:::

:::tip
Un exercice ne peut pas être supprimé tant qu'il contient une transaction, même annulée, car les transactions ne sont jamais supprimées. Seul un exercice vide peut l'être. Le bouton « réinitialiser les finances » qui effaçait les transactions n'existe plus.
:::
