# Recette de bout en bout par navigateur — 2026-10-29

> **Session du soir (même jour) — à lire aussi.** Les lots 14, 15 et 17 ont été livrés **après**
> cette session et n'avaient jamais été pilotés dans un navigateur. Une seconde passe a été menée le
> même jour (console, portail, audits ECC en lecture seule) : elle a trouvé **4 bloquants
> fonctionnels** — console inutilisable sur mobile, erreurs de validation jamais affichées,
> expression Alpine invalide, écran « Export des données » en 500 — et **193 écarts** au total.
> Registre complet : [`docs/audit/ecarts-recette-2026-10-29.md`](../audit/ecarts-recette-2026-10-29.md),
> avec ses trois annexes (accessibilité, robustesse, sécurité).

> **Session du 2026-11-29 — à lire aussi.** Le symptôme rapporté : « le Core appelle la
> simulation, il réconcilie pour obtenir le statut financier final, et ça ne passe plus ».
> Deux causes distinctes ont été trouvées : les **workers longs** (Horizon, scheduler) ne
> relisent pas le code monté en volume (le poste de développement avait des processus
> de 9 jours) — l'allocation du paiement, donc l'ouverture de la première période, se
> faisait avec l'ancien code ; et la **réconciliation n'est pas un no-op** (elle l'est
> pour un paiement *simulé*, par construction). Détail, preuve et verdict QA :
> [§ Session du 2026-11-29](#session-du-2026-11-29--le-contrat-qui-ne-s-ouvre-plus).

Session menée dans un vrai navigateur (Chrome, pilotage DevTools) contre la pile de développement,
**en partant de la console de toute la plateforme** : on ne prépare aucune donnée à la main, on la crée
par l'interface, puis on pilote l'API avec la clé émise dans l'interface, puis on vérifie ce que voit le
client dans le portail.

Reproduire : `make e2e-seed` crée un opérateur (identifiants affichés) ; se connecter sur
`/admin/login`, enrôler le MFA (le secret TOTP est dans la page), puis suivre les scénarios.
Le simulateur de paiement doit être actif (`PAYMENT_SIMULATOR_ENABLED=true`, dev seulement).
Ne **pas** lancer `make ci` pendant une session : il touche la base de développement et ferme les sessions.

## Scénarios et résultats

| # | Scénario | Résultat |
|---|---|---|
| 1 | Connexion console : mot de passe, enrôlement MFA (TOTP), tableau de bord | ✔ |
| 2 | Reconnexion d'un compte déjà enrôlé : mot de passe + code TOTP | ✔ |
| 3 | Balayage de tous les écrans globaux de la barre latérale (12) et de tous les écrans d'un projet (24) | ✔ aucune erreur après corrections |
| 4 | Créer une organisation puis un projet par la console | ✔ |
| 5 | Émettre une clé d'API (« Serveur complet ») : secret montré une seule fois | ✔ |
| 6 | API avec cette clé : `whoami`, paiement `payin`, **rejeu de la même clé = même paiement**, simulation, lecture | ✔ |
| 7 | Argent : 50 000 en séquestre, transfert à deux jambes (45 000 / 5 000), retrait enregistré (20 000), **découvert refusé `409 insufficient-funds`**, paiement sans clé d'idempotence refusé `400` | ✔ |
| 8 | La console montre le paiement, les portefeuilles (total 30 000 = 50 000 − 20 000), les écritures de chaque portefeuille | ✔ |
| 9 | **Grand livre** du projet : balance par devise, somme nulle, écritures | ✔ (écran créé pendant la session) |
| 10 | Enregistrement d'un endpoint webhook : URL locale refusée (garde anti-SSRF) | ✔ refus attendu ; la livraison signée est prouvée par les tests automatisés |
| 11 | Créer une offre, lui ajouter une version, la publier (console) | ✔ après correction (défauts 1 et 2) |
| 12 | Créer un client, l'abonner (essai 14 jours), droits et quotas visibles sur sa fiche | ✔ |
| 13 | Facture manuelle (2 lignes), émission, numéro `FACT-2026-000001`, **encaissement hors ligne**, validation, comptabilisation | ✔ après correction (défaut 3) |
| 14 | Réglages du portail par la console (nom, couleur, adresse de retour, autorisations) | ✔ |
| 15 | Portail client : lien à usage unique, accueil à la marque réglée dans la console, facture « Payée » | ✔ |
| 16 | Portail : payer une facture par MTN Mobile Money (simulateur) → confirmation → **facture payée 3 s plus tard** (réveil du relais après commit) | ✔ |
| 17 | Quota : 10 unités admises, **la 11ᵉ refusée `429`**, un rejeu compté une fois ; le portail affiche « Quota atteint » | ✔ |
| 18 | Portail : « Ne pas renouveler » puis « Reprendre le renouvellement » | ✔ |
| 19 | Portail : page des offres (tarification avec avantages) | ✔ |
| 20 | **Connexion directe par code** : activation refusée sans session WhatsApp, page de connexion, mauvais code refusé, bon code accepté, arrivée sur l'espace client en mobile | ✔ |
| 21 | Indicateurs du projet (chiffres, courbes, créances, checklist) et fil d'Ariane sur chaque page | ✔ après corrections (défauts 4 et 6) |
| 22 | **Gestion de comptes** : inviter un opérateur, l'invité active son compte sur la page dédiée (mauvais jeton, mot de passe trop court, jeton déjà utilisé refusés avec une phrase claire), configure son MFA (QR code scannable), se connecte | ✔ après correction (défauts 10 à 12) |
| 23 | Changer le rôle d'un opérateur : effet immédiat sur sa session ouverte ; le révoquer : sa session meurt aussitôt | ✔ |
| 24 | Un compte **ne peut pas se révoquer lui-même** ni révoquer le dernier administrateur de plateforme | ✔ après correction (défaut 13) |
| 25 | Inviter un membre d'organisation (propriétaire), activation par la même page, cloisonnement (une seule organisation visible, opérateurs interdits), **protection du dernier propriétaire** | ✔ après correction (défauts 14 et 15) |
| 26 | Portefeuilles : tiers affichés par leur référence, recherche par référence, montants séparés, détail d'un paiement | ✔ après correction (défauts 7, 8, 16) |

## Défauts trouvés par la session, corrigés avec un test

| # | Défaut | Correction |
|---|---|---|
| 1 | « Nouveau plan » : erreur 500 (route générée avec un code de plan vide) | route `plans/versions` qui lit le code dans le formulaire (`BillingPlansPageTest`) |
| 2 | Tout formulaire de la console envoie des **chaînes** à des commandes typées `int` en mode strict : création d'une version, reçu hors ligne, facture, jours offerts, réglages du commerce… plantaient dans un vrai navigateur (les tests envoyaient des entiers) | casts explicites ; les tests envoient des chaînes |
| 3 | Facture manuelle impossible avec moins de 3 lignes (champs `required` sur les lignes vides) | seule la première ligne est obligatoire, les lignes vides sont ignorées ; libellé « Taxe (‰) » corrigé en points de base |
| 4 | Les tuiles « Encaissé », « Créances », « Attrition » affichaient « 85 » pour « 85 000 XAF » (le composant convertissait en nombre) | propriété `text` du composant, test dédié |
| 5 | Le grand livre d'un projet n'avait aucun écran | `/admin/projects/{id}/ledger` (balance par devise, contrôle somme nulle, transactions par curseur) |
| 6 | Pas de fil d'Ariane dans la console | `AdminBreadcrumbComposer` : dérivé de la route, nom du projet lu par un port à portée requise |
| 7 | Colonne « Tiers » des portefeuilles : identifiant interne tronqué | référence du tiers (`escrow`, `partner:7`) via `PartyLookup::externalRefsOf` |
| 8 | Montants console non séparés (« 50000 ») | `Money::groupedAmount()` sur tous les écrans de la console |
| 9 | Message « seconde validation » faux (ADR-0095 : un seul compte valide) | « il attend sa validation » |
| 10 | **Aucune page web n'acceptait une invitation** (opérateur ou membre d'organisation) : l'invité ne pouvait activer son compte que par l'API JSON | `/admin/invitation` : le jeton est collé dans un formulaire (jamais dans l'adresse), le mot de passe est choisi par l'invité, puis MFA ; lien depuis la connexion et depuis les pages d'invitation |
| 11 | **Page MFA : une chaîne de texte immense traversait toute la page** — le générateur de QR renvoyait une URI `data:image/svg+xml;base64,…` imprimée comme du texte | SVG brut (`outputBase64 => false`), cadre de taille fixe, texte alternatif |
| 12 | Bandeau « mode développement local » affiché même quand l'option qu'il décrit est désactivée | affiché seulement si `IDENTITY_DISABLE_TOTP_IN_LOCAL` est actif |
| 13 | **Un administrateur pouvait révoquer son propre compte**, même le dernier : plus personne ne pouvait gérer les comptes (reprise possible seulement par la ligne de commande) | règle dans le cas d'usage (`CannotRevokeOwnAccount`, `LastPlatformAdmin`, 409), messages en français, test |
| 14 | L'écran des membres d'une organisation n'était lié depuis aucune page | lien « Membres » dans la liste des organisations |
| 15 | Refus affichés en anglais avec des identifiants bruts (dernier propriétaire, privilège, déjà membre) ; la page des opérateurs n'affichait aucune erreur | messages en français ; bloc d'erreurs |
| 16 | Les tables larges étaient **coupées** à droite (colonne « Action » invisible) ; la recherche de portefeuille ne trouvait pas un tiers par sa référence | défilement horizontal ; `PartyLookup::idsMatchingRef` |
| 17 | `make ci` **vidait la base de développement** (`migrate:fresh --env=testing` sans `.env.testing` retombe sur `.env`) et fermait les sessions | la commande vise explicitement la base de test (`TEST_DB`) |

## Constats non corrigés (à décider)

* Les clés « Serveur complet » portent `payouts:*` et `exports:write` alors que ces fonctions n'existent pas
  (modules reportés) : à retirer de la liste tant que rien ne les consomme.
* La livraison d'un webhook et l'envoi réel d'un message WhatsApp ne sont pas testables dans cet environnement
  (pas d'adresse publique, pas de WAHA) : couverts par les tests automatisés et la recette du kit.
* Playwright n'est pas installé : la session est pilotée à la main et n'est pas rejouable en CI.

## Session du 2026-11-29 — le contrat qui ne s'ouvre plus

**Symptôme rapporté.** « Le Core appelle la simulation du paiement, il réconcilie pour obtenir
le statut financier final, et ça ne passe plus. » Concrètement : la facture est **payée**,
et pourtant le contrat reste `incomplete`, sans aucune période.

Trois causes distinctes se cachaient derrière ce même symptôme. Elles sont séparées ici parce
qu'elles ne se soignent pas de la même façon.

### 1. Les workers longs ne relisent pas le code (la cause du symptôme)

Le chemin qui ouvre la première période est **le relais de l'outbox** :
`AllocateInvoicePaymentUseCase` → `$invoice->credit()` → `publishPaid()` →
`SubscriptionPeriodSettler::settleThePeriodOf()` → ouverture de la période 1
(`kind = paid`, `state = current`, ancrage à l'instant de l'argent) → confirmation du
paiement de la période → passage du contrat `incomplete → active`
(ADR-0137, `05440b6` du 2026-11-29 14:10).

Ce relais tourne dans les **processus longs** : le worker Horizon et le conteneur scheduler.
Or, sur un poste de développement, le code est **monté en volume** dans le conteneur : le
processus PHP garde la classe chargée en mémoire depuis son démarrage. Le conteneur `app` ne
change pas non plus : `php-fpm` recharge ses workers à chaque requête, donc l'API et le
navigateur voyaient le nouveau code — pendant que la file et l'ordonnanceur continuaient
d'exécuter **l'ancien**.

| | avant le redémarrage | après |
|---|---|---|
| Worker/ordonnanceur démarrés le | 2026-11-19 | 2026-11-29 |
| Code du relais (`settleThePeriodOf`) | pré-ADR-0137 | ADR-0137 |
| Facture | `paid` | `paid` |
| Période 1 | **aucune** | `seq 1 / kind paid / state current`, `paid_at` = instant de l'argent |
| Contrat | `incomplete` | `active` |

Ce n'est **pas** un problème d'opcache : `opcache.validate_timestamps=On`,
`revalidate_freq=0`, `file_cache` non défini — l'opcache vérifie bien les horodatages. C'est
la **durée de vie du processus** qui est en cause.

> **Règle pour le poste de développement.** Après une modification de code, les workers longs
> doivent être redémarrés, sinon ils exécutent l'ancien code en silence :
> `docker restart core-system-horizon-1 core-system-scheduler-1` (ou `php artisan horizon:terminate`
> depuis le conteneur `app`). En production ce piège n'existe pas : le déploiement construit
> une **image** qui embarque le code et recrée **tous** les conteneurs
> ([`vcam-infra-deploy`](../DEPLOIEMENT.md) § « Livrer une nouvelle version »).
> Rappel du déploiement : les migrations sont un cas à part — elles passent par
> `MIGRATE_CMD` (`templates/platform.env`), exécuté dans un conteneur éphémère avant le
> redéploiement ; s'il n'est pas positionné, la base reste en retard sur le code.

### 2. Réconcilier un paiement *simulé* ne peut pas aboutir

`ReconcilePaymentUseCase` interroge le **provider** pour connaître l'état réel du paiement.
Un paiement **simulé** n'a pas de provider à interroger : par construction (ADR-0066), la
réconciliation est un **no-op** sur un paiement simulé. Seul
`POST /v1/payments/{payment_id}/simulate` fait passer le paiement à `succeeded`, et c'est cet
appel qui déclenche l'allocation. Enchaîner « simuler » puis « réconcilier » pour obtenir un
statut final ne peut donc pas aboutir : le statut final est celui de la simulation.

### 3. Deux identifiants, une seule route (`payment.id` ≠ `payment.payment_id`)

`POST /v1/payments/{id}/simulate` ne connaît que l'identifiant **du paiement**
(`payment.payment_id`). La tentative qui porte le paiement sur la facture a son propre
identifiant (`payment.id`) : le coller dans la route répond `404 payment-not-found`.

L'indice renvoyé par `POST /v1/invoices/{id}/pay` gardait un `{id}` à remplacer — le testeur
devait deviner lequel des deux coller, et le mauvais répondait `404`. L'indice porte
maintenant l'identifiant du paiement (correction dans
`PayInvoiceController::hintWithThePaymentId()`, test `tests/Integration/InvoicePayHintTest.php`).

### 4. Le portail propose des gestes qui ne peuvent pas aboutir

La passe « nouveau client » a trouvé deux **incohérences entre le portail et le Core** —
le portail affiche un geste, le geste échoue. Les deux sont corrigées.

**(a) « Recevoir la facture » sur un contrat qui a déjà sa facture.** ADR-0136 §1 : un
contrat signé **hors du portail** (console, API publique, session serveur à serveur) porte
sa première facture dès sa signature — ADR-0137 §2 l'émet « sans période ». Le portail, lui,
proposait quand même « Recevoir la facture », et la phrase de la page affirmait « aucune
facture n'a encore été émise » : **le portail mentait**, et le geste répondait
`422` (« The contract … already has its invoice »). C'est le chemin le plus courant en
production, puisqu'un SaaS signe ses contrats par l'API.

*Correction* : le portail connaît désormais la facture de chaque contrat
(`PortalWorkspace::invoicesBySubscription()`) ; la page montre la facture — un lien « Voir la
facture » — au lieu du geste, et le geste lui-même est **idempotent** : demander sa facture
quand on l'a déjà ne rend pas une page d'erreur, ça rend la facture
(`PortalWorkspace::issueFirstInvoice()`). Test :
`tests/Integration/PortalContractWithInvoiceTest.php`.

**(b) « Payer » sur une facture qui a déjà une collecte en cours.** Le Core refuse — à
juste titre — de lancer un second encaissement sur une facture dont l'argent peut encore
arriver. Mais le portail renvoyait « Le paiement n'a pas pu être lancé. Réessayez ou
contactez le support. » : le client ne pouvait **rien** faire, et la page ne lui montrait pas
qu'il avait un paiement à confirmer sur son téléphone.

*Correction* : la page de facture distingue la collecte en cours (« Un paiement est déjà en
cours sur cette facture. Confirmez-le sur votre téléphone… ») et le formulaire de paiement
disparaît tant qu'elle dure ; le geste répond une phrase qui dit quoi faire
(`PortalWorkspace::pay()`).

**(c) L'indice du prestataire affichait `{id}` au client.** Le même défaut que la route
`POST /v1/invoices/{id}/pay` (§ 3) existait **aussi** dans le portail : la page
« confirmez sur votre téléphone » affichait l'indice du provider avec son `{id}` — au
client, qui n'a aucun moyen de savoir quel identifiant remplacer. *Correction* :
`PortalWorkspace::pay()` résout le `{id}` avec l'identifiant **du paiement** avant
l'affichage (`PortalWorkspace::hintWithThePaymentId()`), comme le fait le contrôleur de
l'API. Test : `tests/Integration/PortalFlowTest.php`
(« the hint of the provider shows the payment itself and not a placeholder »).

### Parcours prouvé

Scénario « nouveau client » complet, sur le client de recette `REC-180153`, en
alternant **API** et **navigateur** (Chrome, écran du poste).

| Étape | Moyen | Résultat |
|---|---|---|
| Client + commande | API | contrat `incomplete`, aucune période |
| Première facture | API (contrat signé hors portail) | `FACT-2026-000012` émise **sans période** |
| Page abonnement | **navigateur** | « Voir la facture » (et non « Recevoir la facture ») |
| « Payer » (canal + numéro) | **navigateur** | tentative créée, page « confirmez sur votre téléphone » |
| Simulation | API `POST /v1/payments/{payment_id}/simulate` | paiement `succeeded` |
| Relais de l'outbox | worker/ordonnanceur (redémarrés) | période 1 `paid`/`current`, contrat `active` |
| Renouvellement | `ends_at` décalé dans le passé + `billing:advance-subscriptions` | « 1 renouvellement(s) préparé(s) », facture `FACT-2026-000013` émise (période 24/11 → 24/12) |
| Paiement du renouvellement | **navigateur** | tentative créée (« Confirmez sur votre téléphone ») |
| Simulation du renouvellement | API `POST /v1/payments/{payment_id}/simulate` | paiement `succeeded` |
| Relais | relais de l'outbox | période 2 `paid_at` = 2026-11-29 17:53:37, contrat `active`, **les deux factures `paid`** |

Les sept pages du portail ont ensuite été relues sur ce contrat actif (abonnement, offres,
factures, factures détail, paiements, utilisation, profil) : **0 erreur console, 0 réponse
≥ 400**, aucun débordement horizontal, montants et usage cohérents avec le Core (25 000
XAF/mois, « Jusqu'à 100 students » = usage « Students 0 / 100 »).

### QA navigateur (skill ECC `browser-qa`) — 2026-11-29

Passe **en lecture seule** sur le portail client (client dont la facture est payée et
l'abonnement actif), Chrome sur l'écran du poste.

| Contrôle | Résultat |
|---|---|
| Erreurs console | **0** |
| Réponses réseau ≥ 400 | **0** |
| Débordement horizontal (375 / 768 / 1440 px) | **aucun** (`scrollWidth = clientWidth`) |
| Facture « Payée » visible | ✔ |
| Navigation clavier (Tab) | le focus atteint bien un lien (« Factures ») |
| Audit axe-core | 3 violations « serious »/« moderate », **présentes sur les 4 pages** : `color-contrast`, `region`, et `definition-list` (accueil seul) |

CSP du portail : `default-src 'none'` — une balise `<script>` injectée pour axe-core est
refusée ; l'injection passe par `addInitScript`, qui précède le chargement de chaque page.

**Verdict : SHIP WITH FIXES.** Aucun bloquant fonctionnel ; les trois écarts d'accessibilité
(contraste, repères de page, `<dl>` mal ordonné sur l'accueil) **sont corrigés depuis** —
voir § « Les trois écarts axe-core, corrigés ». Ils étaient préexistants et indépendants du
correctif d'indice.

### Ce qui reste à décider

* ~~Corriger les trois écarts axe-core du portail~~ — **fait** (§ « Les trois écarts
  axe-core, corrigés »).
* ~~Exposer `payment_id` au niveau supérieur de la réponse de
  `POST /v1/invoices/{id}/pay`~~ — **fait** (§ « Les deux identifiants, nommés »).
* ~~Rappeler dans la réponse qu'un paiement simulé **ne se réconcilie pas**~~ — **fait**
  (`simulated` + `note` dans la réponse, et `simulated` sur les routes de paiement).
* Rejouer l'audit axe-core **dans le navigateur** après les correctifs (la passe statique
  ci-dessous est verte, mais seule une passe navigateur prouve le rendu réel). Cela demande
  l'accord explicite du commanditaire : la session de portail s'écrit dans la base partagée.

## Les trois écarts axe-core, corrigés

Les trois violations de l'audit du 2026-11-29 sont corrigées **à la source** — pas
neutralisées dans le rapport d'audit.

| Violation | Cause réelle | Correction |
|---|---|---|
| `color-contrast` | `--ink-3` (les petites capitales des libellés) était à **3.7:1** en clair et **3.9:1** en sombre — sous le seuil de 4.5:1 du WCAG 2.2 AA (1.4.3) | `--ink-3` passe à `#5f6b80` (clair) et `#8b95a8` (sombre) : les deux blocs sombres ont été changés **ensemble**, comme l'exige la feuille de style |
| `region` | l'interrupteur du menu mobile était **hors de tout repère**, et la marque était dans un `<div>` ordinaire | l'interrupteur passe **dans la bannière** (`<header class="mobilebar">`) et le menu devient un `<aside>` (repère complémentaire) ; la feuille de style suit (`:has()` remplace le sélecteur frère) |
| `definition-list` | la page d'accueil mettait un `<p class="kpi__hint">` **dans** la `<dl>` des indicateurs | chaque indicateur porte **sa** `<dl>` (un `<dt>`, un `<dd>`) et l'indication reste **à côté** ; la `<dl>` unique devient un groupe (`role="group"`) |

### Garde-fou durable

`tests/Integration/PortalAccessibilityGuardTest.php` — l'audit navigateur est **évaluation
ponctuelle** ; ces tests en sont la forme qui survit. Ils rendent les **huit** pages du
portail par le chemin HTTP réel (session, layout complet) et vérifient :

* le contraste des encres `--ink-2` et `--ink-3` sur `--surface`, `--surface-2` et `--bg`,
  dans les **trois** blocs de thèmes (clair, sombre automatique, sombre explicite) — la
  luminance relative est recalculée en PHP, avec la formule du WCAG ;
* qu'aucune page ne porte de contenu **hors repère** (approximation de la règle `region`) ;
* que chaque `<dl>` ne contient que des `<dt>` et des `<dd>` (à travers un `<div>` éventuel) ;
* que la bannière, le `<main>`, le `<nav>` et le `<aside>` sont là, que l'interrupteur est
  dans la bannière et que le lien d'évitement pointe vers `#main`.

## Les deux identifiants, nommés

`POST /v1/invoices/{id}/pay` répond désormais, **au niveau supérieur** :

```json
{
  "payment": { "id": "<la tentative>", "payment_id": "<le paiement>", "status": "pending", "…": "…" },
  "payment_id": "<le paiement>",
  "attempt_id": "<la tentative>",
  "requires_action": true,
  "payment_url": null,
  "action_hint": "… POST /v1/payments/<payment_id>/simulate.",
  "simulated": true,
  "note": "Simulated payment: it cannot be reconciled — its final status is the one the simulation sets (…)."
}
```

* `payment_id` — **le paiement** : c'est lui que la route
  `POST /v1/payments/{id}/simulate` attend.
* `attempt_id` — **la tentative** : la ligne qui porte le paiement sur la créance. Les deux
  restent dans `payment` (`payment.id`, `payment.payment_id`) : rien n'est retiré, on **rajoute**
  (ADR-0086 §2 — un champ de réponse peut être ajouté dans une majeure).
* `simulated` — le fait qu'il s'agit d'une simulation (ADR-0066). Un paiement simulé n'a pas
  de provider à interroger : la réconciliation est un **no-op** sur lui, par construction.
  Le `note` le dit en clair, pour que le testeur n'aille pas chercher un statut final qui
  ne viendra pas.

Le même fait `simulated` est propagé partout où un paiement est montré : `PaymentView`
(listings `GET /v1/payments`, export), la route de démarrage d'un paiement, et la route de
simulation (`POST /v1/payments/{id}/simulate`) qui répond désormais `simulated: true` avec la
même note.

Test : `tests/Integration/InvoicePayHintTest.php` (« the payment id is at the top level of
the answer »).


