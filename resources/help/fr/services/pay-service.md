---
title: Comment payer le fournisseur d'un service
summary: Payez depuis la page du service, par dépense directe ou ordre de paiement, avec le numéro et le scan de la facture, et imprimez le relevé.
module: finance
pages: [services.show, payment-orders.show]
keywords: [payer, service, fournisseur, transport, facture, ordre de paiement, dépense directe, avance, relevé, montant dû]
related: [services/record-trips, services/add-service]
---

Vous payez depuis la page du service. Un paiement couvre d'abord les trajets les plus anciens. Si vous payez plus que le dû, le reste devient une avance.

:::example
**حافلة السباحة** a 8 trajets à 1500, soit 12000 dus. On paie 6000 : les 4 trajets les plus anciens passent à « Payé ».
:::

:::step Ouvrez la page du service
Le « Montant dû » et les paiements s'affichent. Payer demande les droits « Voir » et « Ajouter » sur « Finances », et « Voir » sur « Services ».
::figure svc-money ring=svc-pay zoom=svc-money
:::

:::step Cliquez « Payer »
La fenêtre de paiement s'ouvre. Le « Montant » est déjà rempli avec le dû. Changez-le pour payer une partie seulement.
::figure svc-pay-modal ring=svc-pay-amount zoom=svc-pay-category
:::

:::step Indiquez la date et la période
La « Date du paiement » est celle du jour. « Du » et « Au » reprennent la période de la page.
:::

:::step Choisissez la catégorie et le paiement
La « Catégorie de dépense » est celle du service, et reste modifiable. « Dépense directe » enregistre la dépense tout de suite : choisissez la « Caisse » et le « Mode de paiement ». « Ordre de paiement » crée un brouillon, compté une fois approuvé et payé dans « Ordres de paiement ». Cette option ne s'affiche qu'avec le droit « Ajouter » de « Ordres de paiement ».
:::

:::step Ajoutez la facture si vous l'avez
Tapez le « N° de facture » et la « Date de la facture ». Avec une dépense directe, joignez le « Scan de la facture (facultatif) ».
::figure svc-pay-modal ring=svc-pay-invoice
:::

:::step Cliquez « Enregistrer le paiement »
Le paiement apparaît sous « Paiements ». Les trajets passent à « Payé » ou « Payé en partie ».
::figure svc-pay-modal ring=svc-pay-submit
:::

:::step Imprimez le relevé
« Imprimer le relevé » imprime les trajets de la période, ses paiements et le solde.
:::

:::warning
Une saison clôturée refuse le paiement, et rien n'est enregistré. Rouvrez la saison, puis payez.
:::

Annuler la dépense, ou l'ordre de paiement avant qu'il soit payé, annule le paiement : « Annulé » s'affiche et la somme revient dans le dû. Un ordre payé ne s'annule pas : annulez sa dépense. Le paiement garde son montant et son fournisseur, sur la dépense comme sur l'ordre. Pour les changer, annulez puis payez à nouveau.
