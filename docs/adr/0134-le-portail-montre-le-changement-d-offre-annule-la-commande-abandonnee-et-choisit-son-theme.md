# ADR-0134 — Le portail montre le changement d'offre, annule la commande abandonnée et choisit son thème

- **Statut** : Accepté (le code est livré et vérifié ; la décision suit le code)
- **Date** : 2026-11-22
- **Décideurs** : commanditaire (« je ne vois pas sur le portail comment un client peut changer de plan alors qu'il en a un en cours […] je ne vois pas une facture dans le portail comme étant en cours […] l'application portal est seulement en mode dark pourquoi ? »), comité d'architecture
- **Dérives concernées** : D4 intégrité des données
- **Précise** : ADR-0075 §3, ADR-0075 §Security, ADR-0072 §2, ADR-0073 §3, ADR-0094 §5, ADR-0117 §4, ADR-0097
- **Amende** : ADR-0075 §3 (le changement d'offre est visible et proposé par défaut)

## Contexte

Le portail client est livré (lot 13) et fonctionne. Trois gestes y manquent
ou s'y font mal, et le client final les a rencontrés :

1. **Le changement d'offre est invisible.** Le mécanisme existe — la route
   `POST /portal/subscriptions/{id}/change-plan`, la page « Offres et
   tarifs », la règle `allowPlanChange` (ADR-0097) — mais la page **« Mon
   abonnement »**, qui est l'endroit où le client se demande « comment
   changer de plan ? », n'offre **aucune** entrée. Le client qui a un
   contrat en cours ne trouve le geste qu'en allant sur la page des offres,
   sans comprendre ce que le bouton y fera. Pire : `allowPlanChange` vaut
   `false` **par défaut**, donc un projet qui n'a rien touché refuse le
   geste, et le client ne voit rien du tout.

2. **Une commande abandonnée laisse une facture « en cours ».** Le client
   clique un pack, la page de paiement s'ouvre, il abandonne. Le Core a
   déjà écrit : un supplément `pending` (ADR-0117 §4) et une facture `open`
   (ADR-0073 §1). L'argent n'est pas dû — mais la facture est là, dans
   « Factures », avec le statut « À payer », et le client ne peut rien en
   faire. Il a cliqué sur un pack, pas sur un abonnement : la commande et
   l'abonnement sont deux choses, et la commande abandonnée n'a aucun moyen
   de disparaître. La facture.wait, non plus : une commande d'abonnement
   dont la première facture n'est pas payée tient le contrat en
   `incomplete` pendant `incomplete_expiry_hours` (72 h par défaut), et ce
   contrat **bloque** toute nouvelle souscription (ADR-0075 §3).

3. **Le portail n'est qu'en mode sombre.** La feuille de style a bien un
   `:root` clair et une media query `prefers-color-scheme: dark` — mais le
   client **n'a aucun choix** : il reçoit ce que son système d'exploitation
   a décidé. Un portail de facturation qui ne sait pas être clair n'est pas
   un portail de facturation.

Le point commun des trois : le mécanisme existe ou peut exister, mais le
client **ne le voit pas** — ou le voit mal.

## Décision

**Décision 1 — le changement d'offre est visible là où il se décide.**

La page « Mon abonnement » porte un bouton **« Changer d'offre »** (un
lien vers la page des offres), et la phrase qui dit ce que le geste
provoque : *« Le tarif choisi s'applique à la fin de la période en cours ;
vous gardez le vôtre jusque-là. »*

Le bouton n'est dessiné que lorsqu'il **aboutirait** : contrat
`active`/`trialing`/`past_due`, sans fin de période déjà armée, sans
changement déjà programmé, session non lecture seule, projet ayant laissé
le geste. Un bouton qui serait refusé est une promesse que le portail ne
tiendrait pas.

**Décision 2 — le changement d'offre est proposé par défaut.**

`portal_settings.allow_plan_change` vaut `true` **par défaut** pour un
projet nouveau (migration : le **défaut** de la colonne change ; les
projets existants gardent la valeur de leur opérateur). Le geste reste
fermable : le réglage existe, la console le montre, et le portail respecte
le refus.

Le mécanisme lui-même **ne change pas** : toujours `effective:
'period_end'`, jamais de prorata (ADR-0075 §3).

**Décision 3 — le client abandonne lui-même sa commande.**

Une facture `open`, **sans règlement reçu**, de **son** compte, porte le
bouton **« Annuler cette commande »**. Le geste :

- **annule** la facture — il ne la supprime jamais (ADR-0094 §5 : elle garde
  son numéro), et la contre-passation de la créance est faite comme pour
  toute annulation (ADR-0073 §3) ;
- **annule les suppléments** que la facture portait : un pack acheté et
  jamais payé ne recharge rien (ADR-0117 §4) ;
- **annule le contrat `incomplete`** qui attendait cette facture : le
  client n'est pas bloqué 72 h par une commande qu'il a lui-même
  abandonnée. Le contrat incomplet n'a jamais donné de droit (ADR-0072 §2) :
  l'annuler ne perd rien.

Une facture **déjà réglée** ne peut pas être annulée : l'argent reçu
devrait être rendu, et cela est un remboursement, pas une annulation
(ADR-0073 §3). Le client est renvoyé au service client.

La tentative de paiement en cours n'est **pas** fermée par l'annulation :
elle appartient au module `payment`, et un règlement tardif sur une facture
annulée part en **exception d'argent** (ADR-0073 §2) — l'argent n'est
jamais perdu, il est signalé. C'est déjà le sort d'un règlement qui arrive
sur une facture soldée.

**Décision 4 — l'ordonnanceur annule la facture d'un contrat expiré.**

Un contrat `incomplete` dont la première facture n'a pas été payée expire
après `incomplete_expiry_hours` (ADR-0072 §2). Jusque-là, la facture
restait `open` : le client trouvait une facture à régler pour une commande
qui n'existait plus. **La facture est désormais annulée avec le contrat** —
la même contre-passation, le même événement `invoice.voided`.

Une annulation impossible (un règlement est arrivé entre-temps) n'empêche
pas le contrat d'expirer : l'ordonnanceur ne s'arrête jamais sur une
facture (ADR-0072 §8) ; l'anomalie est journalisée.

**Décision 5 — le portail a trois thèmes, choisis par le client.**

La CSP du portail est `default-src 'none'` : **aucun JavaScript** (ADR-0075
§Security). Un thème qui se change par un clic demanderait un script. Il y
a une troisième voie, et c'est celle-ci :

- le choix voyage dans un **cookie** (`__Host-portal-theme` en HTTPS,
  `portal-theme` en HTTP local) ;
- le serveur l'écrit sur `<html data-theme="light|dark|auto">` ;
- la feuille de style branche sur cet attribut.

Le clic est un **formulaire** : `POST /portal/theme`, avec le jeton CSRF
du portail, et le navigateur suit la redirection. Aucun script, aucun style
en ligne, rien que la CSP refuse.

Les trois états sont **clair**, **sombre** et **automatique** (aucun
attribut : la feuille suit `prefers-color-scheme`, comme avant). La route
est **hors du groupe authentifié** : le choix est une préférence, pas un
secret, et la page de connexion l'offre aussi.

Le jeton anti-faux est vérifié **quand une session existe** : un client
connecté qui poste le formulaire porte le jeton du portail, et sans lui la
page est refusée (419), comme pour tout autre geste. Un visiteur sans
session change une couleur — et rien d'autre.

## Alternatives écartées

- **Laisser `allow_plan_change` à `false` et demander à l'opérateur de
  l'activer projet par projet.** Rejeté : le geste est sûr (il ne coûte
  rien, il ne s'applique qu'à la fin de la période payée) ; le refus doit
  être un choix, pas un oubli.
- **Ajouter un bouton « Changer d'offre » sur la page des offres, et
  rien d'autre.** Rejeté : c'est là que le geste est déjà, et c'est
  précisément pourquoi le client ne le trouve pas. La question « comment
  changer de plan ? » se pose sur l'abonnement.
- **Supprimer la facture d'une commande abandonnée.** Rejeté : une facture
  garde son numéro et reste dans la série du projet (ADR-0094 §5) ; la
  suppression laisserait un trou dans la numérotation.
- **Fermer la tentative de paiement en cours quand le client abandonne.**
  Rejeté : la tentative appartient au module `payment` ; la fermer ferait
  passer un règlement tardif en exception **sans** l'avertissement du
  chemin normal, et ferait perdre la trace de ce qui a été demandé.
- **Ajouter du JavaScript au portail pour un interrupteur clair/sombre.**
  Rejeté : la CSP est stricte et sans JavaScript (ADR-0075 §Security) ;
  une feuille de style en ligne serait refusée aussi (`style-src 'self'`).
- **Laisser le système d'exploitation décider, sans choix.** Rejeté : c'est
  la réclamation elle-même.

## Conséquences

- La page « Mon abonnement » porte une action de plus ; la page des offres
  garde la sienne (elle est le chemin de la comparaison).
- Un projet nouveau a le changement d'offre **activé** ; un projet ancien
  garde la valeur de son opérateur — il faut l'ouvrir dans la console
  (« Portail client ») pour que le geste apparaisse.
- Le portail a une route de plus (`POST /portal/theme`) et une écriture de
  plus dans `AdvanceSubscriptionsUseCase`.
- La feuille de style porte deux jeu de jetons sombres : un pour
  `prefers-color-scheme`, un pour l'attribut `data-theme`. Ils doivent
  être modifiés ensemble. Elle suit désormais la maquette validée
  (`maquettes/portail-v2.html`) : un bandeau de chiffres plutôt que des
  cartes flottantes, des panneaux à en-tête et un corps, des tableaux
  aux montants alignés, des pastilles lisibles, un bandeau d'action en
  tête de l'accueil quand il y a quelque chose à faire. Les noms de
  classes sont ceux des vues : la maquette est traduite, pas copiée
  (aucun style en ligne, aucun script — ADR-0075 §Security).
- Le sélecteur de thème **renvoie le client à la page qu'il regarde**, par
  un champ `return` que la page rend. Une page qui répond « introuvable »
  — ou qui refuse un geste — rend ce champ à l'identique pour toute
  adresse demandée (`/portal`) : la réponse donnée pour une ressource d'un
  autre client et celle donnée pour une ressource qui n'a jamais existé
  doivent être la même, mot pour mot (G-15). Une page d'erreur ne
  répète donc jamais l'identifiant qu'on lui a demandé.
- Le client qui abandonne une commande la voit apparaître **annulée** dans
  « Factures » — l'historique reste vrai.

## Vérification

- Test : la page « Mon abonnement » propose « Changer d'offre » sur un
  contrat vivant, et ne le propose pas sur un contrat qui se termine, qui
  a un changement programmé, ni en session lecture seule.
- Test : un projet nouveau a `allow_plan_change` à `true` ; un projet
  existant garde la valeur de son opérateur.
- Test : le geste est proposé par défaut (le catalogue des offres montre
  « Choisir cette offre », la souscription aboutit) ; un projet qui ferme
  le droit voit le geste disparaître et le reçoit refusé (422).
- Test : le client annule une commande non réglée — la facture est
  `void`, le supplément est `canceled`, le quota n'a pas bougé, le contrat
  `incomplete` est annulé, et le client peut de nouveau souscrire.
- Test : le client ne peut pas annuler la facture d'un autre client (404),
  ni une facture déjà réglée (422).
- Test : le contrat `incomplete` expiré laisse une facture `void`.
- Test : le choix de thème écrit le cookie et l'attribut ; `auto` suit le
  système ; une adresse de retour étrangère est refusée.
- Test : une page « introuvable » ne répète pas l'adresse qui lui a été
  demandée — son sélecteur de thème renvoie au tableau de bord. La route
  d'abandon d'une commande est inscrite au manifeste IDOR (G-10) : elle
  répond « introuvable » pour une facture d'un autre client, comme pour
  une facture qui n'a jamais existé.
