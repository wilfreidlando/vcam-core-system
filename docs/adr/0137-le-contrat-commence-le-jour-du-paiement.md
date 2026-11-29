# ADR-0137 — Le contrat commence le jour du paiement

- **Statut** : Accepté (décision du commanditaire ; le code suit cette décision)
- **Date** : 2026-11-29
- **Décideurs** : commanditaire (« le client paye un contrat qui commence le jour où on reçoit exactement le paiement […] s'il renouvelle ou change, le nouveau contrat doit commencer à la fin de l'ancien, même s'il paye avant »), comité d'architecture
- **Dérives concernées** : D5 contrat · D6 intégrité financière
- **Précise** : ADR-0071 §4, ADR-0073 §4, ADR-0094 §6, ADR-0134 §4
- **Amende** : ADR-0072 §2, ADR-0072 §4, ADR-0094 §6, ADR-0136 §2

## Contexte

ADR-0136 a supprimé la facture que le simple clic « Souscrire » produisait :
un clic n'est pas une intention de payer, et il ne doit pas créer de
créance. Mais l'ADR a laissé un choix ouvert, et ce choix est faux :

> « La période commence le jour de l'émission de la facture. »

C'est une date que le client n'a pas choisie et qu'il ne connaît pas encore :
le contrat court **avant** que l'argent soit arrivé, et il court à partir
d'un jour que le client n'a jamais demandé. Concrètement, un client qui
demande sa facture le 1ᵉʳ et paie le 5ᵉ a acheté un mois begun le 1ᵉʳ — il
a perdu quatre jours de service qu'il a nonetheless paid for.

Le commanditaire tranche : **le contrat commence le jour où le paiement est
reçu**. Et il précise le reste :

> « Si un client a déjà un contrat et qu'il renouvelle ou change, le nouveau
> contrat doit commencer à la fin de l'ancien, même s'il paye avant. »

Deux questions restaient ouvertes, que l'ADR tranche aussi :

1. **Pourquoi un client aurait-il une facture impayée ?** Une facture
   impayée est un document que l'argent n'a pas encore soldé : c'est la
   définition d'une créance (ADR-0073 §3). Mais un client qui n'a jamais
   demandé à être facturé ne doit pas traîner de dette. La facture naît donc
   d'un **geste de facturation**, jamais d'une visite.
2. **Jusqu'à quand une première facture peut-elle rester ouverte ?**
   Aujourd'hui, deux horloges se contredisent : la facture dit « à payer
   avant le 1ᵉʳ janvier » (l'échéance vaut la fin de la période) et le
   contrat meurt 72 heures après l'émission (`incomplete_expiry_hours`). Une
   seule horloge doit régner.

## Décision

**Décision 1 — une période s'ouvre à la fin de la précédente ; la première
s'ouvre au paiement.**

La règle se dit en une phrase, et elle vaut pour tous les chemins :

- la **première période** d'un contrat payant s'ouvre **le jour où l'argent
  est reçu** ; l'ancre du contrat se pose sur ce jour, et les périodes
  suivantes s'alignent dessus ;
- une **période suivante** (renouvellement, changement d'offre à
  l'échéance) s'ouvre **à la fin de la période précédente**, quel que soit
  le jour du paiement : le paiement anticipé est une avance, le paiement
  tardif tombe dans le délai de grâce. La fenêtre est une fenêtre ;
- un **changement d'offre immédiat** ferme la période en cours **maintenant**
  et ouvre la nouvelle **maintenant** (ADR-0072 §5 : pas de prorata en v1).

Un essai reste gratuit : il s'ouvre à la signature, comme avant.

**Décision 2 — la première facture est émise sans période, et la période
naît au règlement.**

`IssueSubscriptionInvoice` (et `CreateSubscription` quand il émet la
première facture) n'émettent plus de période : ils émettent **la facture
seule**. La ligne dit ce qu'elle achète sans dire une fenêtre qui n'existe
pas encore :

> `Abonnement pro — 1 mois`

et non plus `Abonnement pro — période du 01/12 au 01/01`. La facture est
liée au contrat (`subscription_id`) mais **pas** à une période
(`period_id` reste `null`).

Au règlement — **le même code pour les trois encaissements** (ADR-0136 §4 :
paiement en ligne, reçu hors ligne enregistré, reçu hors ligne validé) — le
service `SubscriptionPeriodSettler` :

- crée la première période (`seq 1`, `kind = paid`, `state = current`),
  **`starts_at` = l'instant où l'argent est arrivé**, `ends_at` = cet
  instant plus l'intervalle du contrat ;
- **pose l'ancre** du contrat sur cet instant (elle ne peut bouger qu'une
  fois, et seulement tant que le contrat n'a pas de période) ;
- relie la facture à la période qu'elle vient d'ouvrir ;
- puis la déclaration existante (`ConfirmSubscriptionPeriodPayment`)
  constate le règlement et libère le contrat : `incomplete` → `active`, avec
  l'événement `subscription.activated`.

L'instant de l'argent est celui que chaque chemin connaît :

- le paiement en ligne : l'instant où le paiement a été imputé ;
- le reçu hors ligne : **`received_at`**, le jour où le client a remis
  l'argent à l'agence — pas le jour où l'opérateur a validé le reçu. Le
  client a payé ce jour-là ; son service commence ce jour-là.

`paid_at` de la période reste l'instant de la **déclaration** : les deux
dates sont honnêtes et distinctes.

**Décision 3 — une seule horloge pour la commande.**

- une commande **sans facture** (un simple clic) expire après
  `incomplete_expiry_hours` (72 h par défaut) : c'est le nettoyage des
  visites ;
- une commande **avec facture** expire à l'**échéance de sa facture**, et
  l'échéance de la première facture est **l'émission + le même délai**
  (`incomplete_expiry_hours`). La facture dit donc la vérité — « à payer
  avant le 4 décembre » — et le contrat meurt au même moment, pas avant ;
- à l'expiration, la facture ouverte est **annulée** avec la commande
  (ADR-0134 §4) : la créance contre-passe et disparaît. Il ne reste pas de
  dette pour un client qui n'a jamais eu de service.

Les factures de **renouvellement** gardent leur échéance propre : la fin de
la période (ADR-0072 §4). Le client a le service ; sa créance est
légitime ; le délai de grâce joue son rôle.

**Décision 4 — le portail propose de payer, pas de facturer.**

La page « commande en attente » porte un seul geste qui crée la facture,
et il est libellé par l'intention du client (« **Payer mon
abonnement** ») autant que par l'acte (« **Recevoir la facture** ») :

- **« Recevoir la facture »** — la facture est émise, et le client
  arrive sur la page de la facture, où il paie. La facture naît donc au
  moment où le client s'engage à payer ;
- il peut aussi payer à l'agence ou par virement : la facture est la
  même ; elle est annulée avec la commande si elle n'est pas payée dans
  le délai.

L'écran dit la règle au client : « votre abonnement commence le jour où
vous payez ».

**Décision 5 — le changement d'offre immédiat est offert par le portail.**

`billing` savait déjà changer d'offre immédiatement (`effective:
immediate`, ADR-0072 §5) ; seul le portail ne le proposait pas. Le client
peut désormais demander le changement **sur-le-champ** : la période en
cours est close maintenant, la nouvelle s'ouvre maintenant, **avec sa
facture**. Il peut aussi demander le changement **à l'échéance** (le
comportement actuel, `pending_plan_version_id`).

Deux règles rendent ce geste honnête :

- la nouvelle période **porte sa facture** : une période que personne ne
  facture est un mois de service offert. Le renouvellement que
  l'ordonnanceur avait déjà préparé (et déjà facturé) est **annulé** —
  il portait l'ancien tarif ; la créance disparaît avec lui
  (ADR-0073 §3) ;
- un renouvellement **déjà payé** fait **refuser** le changement
  immédiat : l'argent du client a payé cette période, et l'absorber
  serait un vol. Le client attend la fin de la période, ou demande un
  avoir.

Le portail propose les deux gestes, côte à côte : « Choisir cette
offre » (à l'échéance) et « Choisir et facturer maintenant » (sur-le-
champ), avec la règle écrite à côté.

## Alternatives écartées

- **Faire commencer la première période à l'émission de la facture**
  (ADR-0136 §2). Rejeté : le client court pendant qu'il n'a rien payé, et
  il perd les jours entre sa demande et son règlement. C'est la décision
  que le commanditaire remplace.
- **Décaler l'ancre à chaque paiement (le cycle suit le client).** Rejeté :
  le commanditaire veut des fenêtres fixes (« le nouveau contrat commence à
  la fin de l'ancien, même s'il paye avant »). Un cycle qui glisse avec
  chaque paiement rend l'échéance illisible pour le client comme pour le
  projet.
- **Ne pas émettre de facture du tout : encaisser d'abord.** Rejeté : la
  facture est le document que l'argent solde ; le Core n'impute un
  encaissement que sur une facture (ADR-0094 §8). La facture doit exister
  avant l'argent — mais elle naît d'un geste, pas d'une visite.
- **Laisser une première facture ouverte pendant un mois.** Rejeté : ce
  serait recréer l'impayé que le commanditaire refuse. Le délai de la
  commande est celui du projet (`incomplete_expiry_hours`), et il est le
  même pour la facture et pour le contrat.
- **Créer la période à l'émission et la décaler au paiement.** Rejeté :
  deux périodes pour un même mois, la contrainte d'exclusion
  (ADR-0072 §1) refuse de les faire cohabiter, et la fenêtre de la facture
  resterait fausse.

## Conséquences

- `IssueSubscriptionInvoice` n'a plus de période à créer ; l'ancre n'est
  plus posée à l'émission mais au règlement.
- `SubscriptionPeriodSettler` connaît deux cas : la facture d'une période
  existante (renouvellement — rien de neuf) et la facture d'un contrat sans
  période (première période — elle s'ouvre).
- `CreateSubscription` (console, API publique) émet la première facture
  **sans période** elle aussi : le contrat reste `incomplete` jusqu'au
  règlement, dans tous les chemins. `start_at` ne fixe plus le début d'un
  contrat payant — c'est l'argent qui le fixe ; il reste la date de début
  d'un **essai**.
- L'ordonnanceur trouve la facture d'une commande **par abonnement** (plus
  par période) et compte le délai de la commande depuis l'émission de la
  facture quand il y en a une.
- Aucune migration : `invoices.period_id`, `invoice_lines.period_start` et
  `invoice_lines.period_end` sont déjà nullables.

## Vérification

- Test : demander sa facture **n'ouvre aucune période** et n'ancre rien ; la
  facture est ouverte, numérotée, et son libellé ne cite aucune fenêtre.
- Test : le paiement de cette facture **crée la première période**, qui
  commence à l'instant du paiement, et le contrat passe `active` — la
  période et l'ancre portent la date de l'argent, pas celle de l'émission.
- Test : le reçu hors ligne ouvre la première période à la date de
  réception (`received_at`), pas à la date de validation.
- Test : la commande dont la facture n'est pas payée expire à l'échéance de
  la facture et l'annule ; la créance disparaît.
- Test : le renouvellement garde sa fenêtre (la période s'ouvre à la fin de
  la précédente), que la facture soit payée avant ou après.
- Test : le changement d'offre immédiat ouvre une période **facturée** au
  nouveau tarif, et annule la facture du renouvellement que l'ordonnanceur
  avait préparée (le client ne doit pas deux bills pour le même mois).
- Test : un renouvellement **déjà payé** fait **refuser** le changement
  immédiat — l'argent du client n'est pas absorbé.
