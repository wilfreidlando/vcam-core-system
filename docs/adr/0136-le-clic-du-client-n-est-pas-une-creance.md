# ADR-0136 — Le clic du client n'est pas une créance

- **Statut** : Accepté (le code est livré et vérifié ; la décision suit le code) — **amendé par [ADR-0137](0137-le-contrat-commence-le-jour-du-paiement.md)** (§2 : la première facture est émise **sans période**, et la période s'ouvre **le jour du paiement**)
- **Date** : 2026-11-24
- **Décideurs** : commanditaire (« il ne doit pas constituer une créance pour une facture générée car on va remplir le système avec des données qui ne portent pas les vraies intentions du client […] il peut cliquer sur le bouton que pour voir le processus mais ne termine pas […] le début du contrat commence bien le jour de l'émission de la facture »), comité d'architecture
- **Dérives concernées** : D4 intégrité des données
- **Précise** : ADR-0071 §4, ADR-0072 §2, ADR-0073 §1, §3, §4, ADR-0075 §3, ADR-0094 §8, ADR-0098, ADR-0134 §4
- **Amende** : ADR-0072 §2, ADR-0073 §4, ADR-0094 §8

## Contexte

Le portail propose « Souscrire ». Le client clique, et la facture de la
première période est **émise sur-le-champ** : le numéro lui est attribué
(`FACT-2026-000042`), le grand livre inscrit la créance
(Débit `customer_receivable:<client>` / Crédit `revenue`, ADR-0073 §3), et le
contrat attend son paiement 72 heures (ADR-0072 §2).

C'est ce que la commande a produit, et c'est faux.

1. **Le clic n'est pas une intention de payer.** Le client veut **voir** le
   processus — le tarif, la facture, le chemin de paiement. Il peut le voir
   et ne pas le terminer. Mais la créance existe dès le clic : elle entre
   dans les « créances par ancienneté » de la console (lot 14), dans le
   solde du client, dans le chiffre d'affaires du projet. Le système se
   remplit de dettes qui ne correspondent à rien.

2. **Le clic ne donne aucun droit.** Un contrat `incomplete` n'accorde rien
   (ADR-0072 §3) : le client ne peut rien consommer tant qu'il n'a pas
   payé. Le clic ouvre donc une dette **sans contrepartie** — le pire des
   deux mondes.

3. **Le contrat ne court pas à la bonne date.** La période commence au
   clic. Si le client demande sa facture trois jours plus tard, il a perdu
   trois jours de période. La période doit courir à partir de la facture :
   c'est elle qui dit ce qui est dû, et quand.

La relecture a trouvé trois autres divergences, dans le même paysage :

4. **Le reçu hors ligne ne libère pas le contrat.** ADR-0073 §4 veut que
   l'encaissement hors ligne — comme l'encaissement en ligne — solde la
   période et libère le contrat. Le code ne le fait pas : le contrat reste
   `incomplete`, donc le client **n'a toujours pas ses droits** après avoir
   payé en espèces à l'agence. Seul le chemin en ligne (`AllocateInvoicePaymentUseCase`)
  settle la période.

5. **La facture d'abonnement est taxée à zéro en dur.** `PeriodInvoiceIssuer`
   écrit `taxRateBps: 0` au lieu de laisser la ligne prendre le taux par
   défaut du projet (ADR-0094 §4) : un projet qui a déclaré 19,25 % facture
   ses abonnements sans taxe.

6. Le document de `CreateSubscriptionUseCase` dit que « la première période
   est donc créée sans facture — `invoice_id` reste null ». C'est faux
   depuis le lot 11.

## Décision

**Décision 1 — le clic du portail n'émet aucune facture.**

`CreateSubscriptionCommand` porte un booléen `issueFirstInvoice` (vrai par
défaut). Le portail le passe à **faux**. Le contrat naît alors `incomplete`,
**sans période**, **sans facture**, **sans numéro**, **sans créance** : le
grand livre ne bouge pas d'un centime et la série des numéros du projet
n'est pas entamée. Ce que le client a fait est une **commande en attente**,
pas une dette.

Tous les gestes du portail sont des clics : « Souscrire » comme
« Renouveler mon abonnement ». Le renouvellement crée donc lui aussi une
commande en attente — le client demande sa facture sur la page de son
abonnement.

**Décision 2 — la facture est émise quand le client la demande.**

Un geste unique, « Recevoir la facture » (`POST /portal/subscriptions/{id}/invoice`),
appelle le contrat `IssueSubscriptionInvoice` de `billing`. Dans **une seule
transaction** :

- la première période est créée (`seq 1`, `kind = paid`, `state = current`) ;
- la facture est créée **et émise** — le numéro lui est attribué, la
  créance entre au grand livre (ADR-0094 §6).

**La période commence le jour de l'émission de la facture** : `starts_at`
est l'instant de l'émission, et l'ancre du contrat est repositionnée sur ce
jour (ADR-0071 §4) — les périodes suivantes s'alignent alors sur lui. Le
contrat ne court donc ni avant que le client ait demandé sa facture, ni à
compter d'un clic qui n'était qu'une visite.

Tant que la facture n'est pas émise, la commande expire comme une commande
abandonnée (ADR-0072 §2) : 72 heures après le clic, le contrat expire, et
il n'y a rien à contre-passer, puisqu'aucune créance n'a jamais existé.

**Décision 3 — le client peut annuler sa commande.**

Une commande en attente (un contrat `incomplete` sans facture) se **annule**
depuis le portail : le contrat passe `canceled`, le client peut choisir
autre offre sans attendre les 72 heures. Rien n'est contre-passé : il n'y a
pas de créance à reprendre, seulement un contrat à clore. C'est le pendant
exact d'ADR-0134 §4 (qui annule la facture d'une commande **déjà émise**).

**Décision 4 — le reçu hors ligne libère le contrat.**

L'encaissement hors ligne — le reçu enregistré puis validé (ADR-0073 §4,
ADR-0094 §13) — solde la période comme le fait le paiement en ligne : la
période est constatée payée et le contrat passe `incomplete` → `active`.
Le chemin est **le même code** pour les deux encaissements (un service
`SubscriptionPeriodSettler`), pour qu'aucun ne puisse libérer un contrat
que l'autre laisse verrouillé.

**Décision 5 — la facture d'abonnement porte le taux du projet.**

La ligne d'un abonnement laisse le taux par défaut des réglages du projet
(ADR-0094 §4) au lieu de forcer zéro. Un projet sans taux déclaré facture
comme avant (le défaut est zéro).

**Décision 6 — la console, l'API publique et l'ouverture de session restent
immédiates.**

Le contrat signé par l'opérateur (console), par l'application cliente (API
`POST /v1/subscriptions`) ou par l'ouverture de session serveur-à-serveur
est un **acte délibéré** : quelqu'un, pour le compte du projet, décide que
le client est facturé. Ces chemins émettent la facture immédiatement, comme
avant. Seul le **clic du client** est différé — c'est le seul endroit où
l'intention n'est pas établie.

## Alternatives écartées

- **Créer la facture en brouillon au clic.** Un brouillon ne porte ni
  numéro ni créance (ADR-0073 §1) : l'alternative paraît gratuite. Elle ne
  l'est pas : le brouillon remplit la série du projet d'un document sans
  commande, l'opérateur le voit dans ses factures, et la période devrait
  quand même attendre l'émission pour courir à la bonne date. Le report
  porte sur la **période**, pas sur une ligne de facture fantôme.
- **Émettre la facture et la contre-passer aussitôt.** La créance
  vivrait et mourrait dans la même transaction : le grand livre serait
  exact, mais le client verrait une facture à payer qu'il n'a pas demandée,
  et le numéro serait consommé pour rien. Le numéro est une chose rare et
  définitive (ADR-0094 §5) : il ne se gaspille pas.
- **Attendre la facture avant de créer le contrat.** Le contrat serait créé
  au moment du paiement : la commande du client ne laisserait aucune trace,
  et le client qui abandonne n'aurait rien à annuler. Le contrat porte les
  conditions signées (ADR-0072 §1) : il existe avant que l'argent ne
  bouge.
- **Laisser le client payer la facture dès l'émission, sans demander de facture.**
  C'est le comportement d'aujourd'hui : c'est précisément ce que la
  commanditaire refuse.
- **Faire courir la période depuis le clic.** La période serait consommée
  pendant que le client n'a rien demandé et ne peut rien consommer
  (ADR-0072 §3). La commande décide.

## Conséquences

- La facture d'un abonnement souscrit depuis le portail n'existe plus
  qu'**à la demande** ; la page « Mon abonnement » porte le geste, et le
  tableau de bord n'annonce une dette que lorsqu'il y en a une.
- Le contrat `CreateSubscriptionCommand` porte un booléen de plus ; les
  chemins qui n'en disent rien (console, API) continuent d'émettre.
- `billing` expose un contrat de plus (`IssueSubscriptionInvoice`) : c'est
  l'arête `portal → billing` qui l'exploite.
- Le service `SubscriptionPeriodSettler` est partagé par les trois chemins
  d'encaissement : le reçu hors ligne libère enfin le contrat.
- La facture d'abonnement suit le taux du projet : un projet qui a déclaré
  une taxe la voit s'appliquer (le défaut, zéro, ne change rien).
- Le portail n'affiche plus de facture « en attente de paiement » pour un
  simple clic : la commande en attente porte un badge et deux gestes.

## Vérification

- Test : un clic « Souscrire » du portail ne crée **ni facture, ni numéro,
  ni créance** — le grand livre du client ne porte aucune écriture.
- Test : la demande de facture crée la première période **à la date de
  l'émission**, émet la facture (numéro attribué) et inscrit la créance ;
  une seconde demande est refusée.
- Test : le client annule sa commande en attente — le contrat est `canceled`,
  le client peut de nouveau souscrire, et aucune créance n'a jamais existé.
- Test : une commande en attente sans facture expire comme une commande
  abandonnée, sans rien laisser derrière elle.
- Test : le reçu hors ligne solde la période et libère le contrat — le
  client a ses droits après avoir payé en espèces.
- Test : la facture d'un abonnement porte le taux du projet.
