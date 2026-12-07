# Opérateurs mobile money : connecteurs directs

Le backend parle directement à chaque opérateur, sans agrégateur. Il y a un connecteur par opérateur,
derrière une interface commune (`App\Services\Paiements\Passerelle`) :

| Opérateur | Connecteur | Produit / API | Parcours du client |
| --- | --- | --- | --- |
| Wave | `Operateurs\WaveConnecteur` | Checkout API | ouvre le lien Wave → valide dans l'application Wave |
| MTN MoMo | `Operateurs\MtnMomoConnecteur` | MoMo API, produit *Collection* (request to pay) | push USSD → code PIN |
| Orange Money | `Operateurs\OrangeMoneyConnecteur` | Orange Money Web Payment | ouvre le lien Orange → numéro + code secret |
| Moov Money | `Operateurs\MoovMoneyConnecteur` | API marchand Moov (remise au contrat) | push USSD → code secret |

Chaque opérateur se règle séparément dans `.env` : `simulation` (développement, aucun appel) ou `direct`.
On peut donc ouvrir un opérateur à la fois.

## URL à communiquer aux opérateurs

L'API doit être joignable en **HTTPS** depuis Internet (pas `localhost`/Laragon). Avec `APP_URL=https://api.ma-mairie.ci` :

| Opérateur | URL de notification |
| --- | --- |
| Wave | `https://api.ma-mairie.ci/api/v1/webhooks/wave` (à saisir dans le Wave Business Portal) |
| MTN MoMo | `https://api.ma-mairie.ci/api/v1/webhooks/mtn_momo` (envoyée à chaque demande ; l'hôte `api.ma-mairie.ci` doit être déclaré comme *providerCallbackHost* de l'API user) |
| Orange Money | envoyée automatiquement à chaque paiement (`notif_url`) |
| Moov Money | `https://api.ma-mairie.ci/api/v1/webhooks/moov_money` si Moov propose un rappel |

Page de retour après paiement par lien (Wave, Orange) : `PAIEMENT_URL_RETOUR` (HTTPS).

---

## 1. Wave

**À obtenir**

1. Un **compte Wave Business** au nom de la mairie (dossier entreprise / administration auprès de Wave CI).
2. Dans le Business Portal, section *Développeurs* :
   - une **clé API** avec le droit *Checkout API* → `WAVE_API_KEY` (affichée une seule fois) ;
   - un **webhook** vers l'URL ci-dessus, stratégie *Signing secret*, événements
     `checkout.session.completed` et `checkout.session.payment_failed` → secret dans `WAVE_WEBHOOK_SECRET`.
3. Les frais Wave Business (1 % par défaut dans `Operateur::tauxFrais()`, à ajuster au contrat).

Wave n'a pas de bac à sable : on teste avec de petits montants réels.

```dotenv
WAVE_MODE=direct
WAVE_API_KEY=wave_ci_prod_xxxxxxxx
WAVE_WEBHOOK_SECRET=wave_ci_WHS_xxxxxxxx
# WAVE_RESTREINDRE_PAYEUR=true   # oblige à payer depuis le compte Wave du numéro saisi
```

Fonctionnement : `POST /v1/checkout/sessions` (session de 30 min) → l'app ouvre `wave_launch_url`
→ notification signée `Wave-Signature` → reçu. Statut relu par `GET /v1/checkout/sessions/{id}`.

## 2. MTN MoMo (Côte d'Ivoire)

**À obtenir**

1. Un **compte marchand MTN MoMo** (agence MTN Business, dossier KYC de la mairie ; compter 1 à 3 semaines).
2. Un compte sur le **portail partenaires** MTN MoMo (production) et l'abonnement au produit **Collection** :
   - la **clé d'abonnement** (Primary key) → `MTN_MOMO_SUBSCRIPTION_KEY` ;
   - un **API user** et son **API key** → `MTN_MOMO_API_USER`, `MTN_MOMO_API_KEY`
     (fournis par MTN en production, avec l'hôte de rappel déclaré) ;
   - l'**environnement cible** de Côte d'Ivoire (`mtncotedivoire`) et l'URL de production → à confirmer par MTN.
3. Pour développer avant le contrat : un compte gratuit sur `momodeveloper.mtn.com` (bac à sable, devise `EUR`).

```dotenv
MTN_MOMO_MODE=direct
MTN_MOMO_API_URL=https://proxy.momoapi.mtn.com
MTN_MOMO_TARGET_ENV=mtncotedivoire
MTN_MOMO_SUBSCRIPTION_KEY=xxxxxxxx
MTN_MOMO_API_USER=xxxxxxxx-xxxx-4xxx-xxxx-xxxxxxxxxxxx
MTN_MOMO_API_KEY=xxxxxxxx
MTN_MOMO_CURRENCY=XOF
# Bac à sable : MTN_MOMO_API_URL=https://sandbox.momodeveloper.mtn.com, MTN_MOMO_TARGET_ENV=sandbox, MTN_MOMO_CURRENCY=EUR
```

Fonctionnement : jeton `POST /collection/token/` (mis en cache 1 h) → `POST /collection/v1_0/requesttopay`
(X-Reference-Id = uuid du paiement) → push USSD → rappel. Le rappel MTN n'étant pas signé, le serveur
**relit toujours** le statut (`GET /collection/v1_0/requesttopay/{id}`) avant de délivrer un reçu.

## 3. Orange Money (Côte d'Ivoire)

**À obtenir**

1. Un **compte marchand Orange Money** auprès d'Orange CI (dossier entreprise), avec activation du **Web Payment**.
2. Un compte sur **developer.orange.com**, une application abonnée à l'API *Orange Money Web Pay* :
   - **Client ID** et **Client Secret** (ou directement l'en-tête *Authorization header* « Basic … ») ;
   - la **merchant key** remise par Orange → `ORANGE_MONEY_MERCHANT_KEY` ;
   - le **code pays** de l'URL pour la Côte d'Ivoire (`ci` par défaut ici, à faire confirmer par Orange)
     et la devise (`XOF` ; `OUV` en bac à sable avec le code pays `dev`).

```dotenv
ORANGE_MONEY_MODE=direct
ORANGE_MONEY_CLIENT_ID=xxxxxxxx
ORANGE_MONEY_CLIENT_SECRET=xxxxxxxx
# ou : ORANGE_MONEY_AUTH_HEADER="Basic xxxxxxxx"
ORANGE_MONEY_MERCHANT_KEY=xxxxxxxx
ORANGE_MONEY_COUNTRY=ci
ORANGE_MONEY_CURRENCY=XOF
```

Fonctionnement : jeton `POST /oauth/v3/token` → `POST /orange-money-webpay/{pays}/v1/webpayment`
(renvoie `payment_url`, `pay_token`, `notif_token`) → l'app ouvre `payment_url` → notification
`{status, notif_token, txnid}` ; le `notif_token` est comparé à celui de la création, puis le statut est relu
par `transactionstatus`.

## 4. Moov Money (Moov Africa Côte d'Ivoire)

Moov ne publie pas d'API marchand en libre accès : la documentation, l'adresse du service et les identifiants
sont remis **à la signature du contrat marchand**.

**À obtenir**

1. Un **compte marchand Moov Money** (Moov Africa CI, service entreprises) avec l'option **paiement par push USSD**.
2. La **documentation technique** de l'API marchand, l'**URL du service** (`MOOV_MONEY_API_URL`),
   le **jeton** ou les identifiants d'accès (`MOOV_MONEY_TOKEN`), l'éventuelle **liste d'adresses IP** à déclarer
   (IP du serveur de l'API), et l'existence ou non d'un rappel.

```dotenv
MOOV_MONEY_MODE=direct
MOOV_MONEY_API_URL=https://…           # fourni par Moov
MOOV_MONEY_TOKEN=xxxxxxxx              # fourni par Moov
# MOOV_MONEY_NAMESPACE=http://api.merchant.tlc.com/
# MOOV_MONEY_FEE=0
```

⚠️ Le connecteur suit l'interface « push USSD » de Moov Africa telle qu'elle est utilisée dans d'autres pays
(service SOAP, `pushWithPendingTransaction` puis `getTransactionStatus`, statut `0` = succès, `100` = en attente).
Il **doit être validé avec la documentation Moov CI** : si le format diffère, seules les méthodes `enveloppe()` et
`lire()` de `MoovMoneyConnecteur` sont à adapter. En attendant, laisser `MOOV_MONEY_MODE=simulation`.
Sans rappel de Moov, le statut est relu automatiquement (`paiements:verifier` toutes les 2 min, et à chaque
consultation du paiement par l'application).

---

## Mise en production : liste de contrôle

- [ ] API en HTTPS public, `APP_URL` à jour (ou `PAIEMENT_URL_WEBHOOKS`, `PAIEMENT_URL_RETOUR`).
- [ ] Planificateur actif : tâche cron `* * * * * php artisan schedule:run`
      (`paiements:verifier` toutes les 2 min, `paiements:expirer` toutes les 5 min).
- [ ] Cache partagé (`CACHE_STORE=database` ou `redis`) pour les jetons MTN et Orange.
- [ ] Taux de frais réels de chaque contrat dans `App\Enums\Operateur::tauxFrais()`.
- [ ] Un paiement réel de 100 FCFA par opérateur, puis vérification du reçu et de `webhooks_operateur`.

## Variables communes

```dotenv
PAIEMENT_MODE=simulation            # mode par défaut de tous les opérateurs
PAIEMENT_EXPIRATION_MINUTES=35      # Wave garde une session ouverte 30 min
PAIEMENT_DELAI_HTTP=30
# PAIEMENT_URL_WEBHOOKS=https://api.ma-mairie.ci/api/v1/webhooks
# PAIEMENT_URL_RETOUR=https://ma-mairie.ci/paiement/retour
# PAIEMENT_SIMULATION_SECRET=        # signature des webhooks de simulation
```

## Sources

- Wave Checkout API : https://docs.wave.com/checkout — webhooks : https://docs.wave.com/webhook
- MTN MoMo API : https://momodeveloper.mtn.com (produit Collection)
- Orange Money Web Pay : https://developer.orange.com/apis/om-webpay
