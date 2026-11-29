# ADR-0135 — Le pack porte un prix fixe

- **Statut** : Accepté (le code est livré et vérifié ; la décision suit le code)
- **Date** : 2026-11-22
- **Décideurs** : commanditaire (« pour les montants des packs je vois que tu multiplie par la quantité […] on doit entrer le prix fixe. Je peux dire par exemple 1000 messages égale 1000 XAF hors toi tu affiche 1000000 »), comité d'architecture
- **Dérives concernées** : D4 intégrité des données
- **Précise** : ADR-0119 §2, §3, §5, ADR-0117 §4, ADR-0073 §1, ADR-0094 §6
- **Amende** : ADR-0119 §2 et §3 (le pack porte un prix fixe ; la facture porte le pack comme un produit)

## Contexte

ADR-0119 a livré le **catalogue de packs** : un projet propose des
recharges ("Pack de 50 messages"), le client en achète une, et le Core
facture le supplément correspondant (ADR-0117 §4).

Le catalogue portait un prix **unitaire** : `unit_price_minor`. La facture
portait alors une ligne « 50 × 100 XAF », et l'opérateur saisissait le
prix d'**une** unité.

C'est un prix de vente, pas un prix d'achat. Le client qui achète un pack
achète **un pack** : « 1 000 messages = 1 000 XAF ». trois conséquences
suivaient, toutes mauvaises :

1. **L'opérateur doit faire une multiplication.** Une recharge de 1 000
   messages à 1 XAF l'unité se saisit « 1 000 × 1 » — et la console
   affiche 1 000 000 XAF. Le prix affiché à l'opérateur n'est pas le prix
   que le client paiera, et le client ne peut pas le vérifier.
2. **La facture parle au client d'une multiplication** : « 1 000 × 1 XAF ».
   Un pack est un **produit** ; il doit se lire comme un produit.
3. **Un prix de pack qui ne se divise pas** n'a pas de prix d'unité entier :
   une facture ne porte pas de fraction (G5). Le cas devait donc être
   traité — il ne l'était pas.

## Décision

**Décision 1 — le catalogue porte le prix du pack.**

`SupplementPack` porte `price_minor` : **le prix total de la recharge**,
en unités mineures de la devise du projet (G5). L'opérateur saisit ce que
le client paie. Le champ de la console s'appelle **« Prix du pack »**, et
l'indication dit ce qu'il faut : *« Le prix total du pack […] Il doit être
divisible par la quantité : le prix d'une unité est déduit. »*

**Décision 2 — le prix unitaire est une conséquence, et il doit être exact.**

Le supplément fige ses conditions sous la forme « quantité × prix
unitaire » (ADR-0117 §1, §4) : le prix d'une unité est donc **déduit**
(`intdiv`), jamais saisi. Il n'est entier que si le prix du pack se divise
exactement par la quantité.

Un pack dont le prix ne se divise pas est **refusé**, avec le chiffre qui
manque : *« Le prix du pack (1 001 XAF) doit être divisible par la quantité
(1 000) : sinon le prix d'une unité ne serait pas un nombre entier. »*
C'est un refus de **déclaration**, pas une correction en silence
(ADR-0119 §2) — et il porte le nom de la devise du projet.

**Décision 3 — la facture porte le pack comme un produit.**

La ligne de facture d'un achat à prix fixe se lit **« 1 × prix du pack »**
(la quantité de la facture vaut 1), et non « quantité × prix unitaire ».

La quantité **réelle** — les unités accordées au compteur — reste dans le
supplément, où elle a sa raison d'être (ADR-0117 §2 : c'est elle qui
donne le quota). La facture, elle, se lit : « Pack de 1 000 messages —
1 000 XAF ».

Un supplément acheté **à l'unité** — la route de l'opérateur
(`POST /v1/subscriptions/{id}/supplements`) — garde sa ligne « quantité ×
prix unitaire » : il n'y a pas de pack dans ce geste, il n'y a qu'une
quantité.

**Décision 4 — les packs déjà écrits restent lisibles.**

Une ligne de catalogue écrite avant cette décision portait
`unit_price_minor`. Elle est lue comme le pack qu'elle décrivait — le
prix du pack **déduit** du prix unitaire (`unit_price_minor ×
quantity`) — et la prochaine sauvegarde du catalogue la réécrit au format
nouveau. Aucune reprise de données, aucune migration : la lecture
absorbe l'écart.

**Décision 5 — le prix d'un pack reste dans les mêmes bornes.**

Un pack à prix nul reste refusé (ADR-0121 : le grand livre refuse une
ligne à zéro, le portail n'offre jamais ce qu'il ne peut pas vendre) ; un
prix au-delà du plafond reste refusé.

## Alternatives écartées

- **Laisser l'opérateur saisir le prix unitaire et corriger l'affichage de
  la console.** Rejeté : l'affichage n'est pas le problème — la **saisie**
  l'est. L'opérateur doit pouvoir écrire le prix qu'il annonce.
- **Autoriser un prix unitaire fractionnaire.** Rejeté : une facture porte
  des unités mineures entières (G5), et le supplément fige un prix
  unitaire entier (ADR-0117 §1). La fraction n'a nulle part où se loger.
- **Arrondir le prix unitaire.** Rejeté : le Core n'invente jamais un
  prix (ADR-0119 §3) ; un arrondi serait une correction silencieuse, la
  chose que tout le catalogue refuse par ailleurs.
- **Multiplier la quantité du pack par le prix unitaire, et garder
  « 1 000 × 1 XAF » sur la facture.** Rejeté : la facture doit se lire
  comme un produit ; c'est la réclamation elle-même.
- **Faire porter le prix fixe par la seule console, et garder le prix
  unitaire dans le Core.** Rejeté : la source de vérité du prix d'un pack
  est le catalogue du projet ; deux représentations du même prix
  s{divergeraient.

## Conséquences

- La console affiche et saisit « Prix du pack » ; l'API publique `/v1` des
  suppléments **unitaires** ne change pas (`unit_price_minor`).
- `SupplementPackView` porte désormais `priceMinor` (le prix du pack) et
  `unitPriceMinor` (le prix déduit) ; `totalMinor` reste le prix du pack.
- `PurchaseSubscriptionSupplementCommand` porte un `fixedPriceMinor`
  optionnel : `null` pour un supplément à l'unité, le prix du pack pour un
  pack.
- Un pack dont le prix ne se divise pas est refusé à la déclaration — à la
  console comme à l'API de réglages — et jamais corrigé.
- Les catalogues écrits avant cette décision se relisent sans reprise.

## Vérification

- Test : le catalogue enregistre le prix du pack ; le prix unitaire en est
  déduit.
- Test : un prix de pack indivisible par la quantité est refusé, avec le
  chiffre qui manque.
- Test : un pack à prix nul ou négatif est refusé (ADR-0121).
- Test : la facture d'un pack porte une ligne « 1 × prix du pack » ; le
  supplément porte la quantité réelle ; le quota n'est accordé qu'au
  règlement.
- Test : une ligne de catalogue écrite au format ancien est lue, et
  réécrite au format nouveau à la sauvegarde.
