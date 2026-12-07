# API — Paiements et reçus

## Déroulé d'un paiement mobile money (contribuable)

1. **Devis** (facultatif, pour l'écran récapitulatif) : `POST /contribuable/devis`
   `{ "etablissement_id": 12, "operateur": "wave", "selection": { "TFPCA": 3 } }`
2. **Payer** : `POST /contribuable/paiements`
   ```json
   { "uuid": "<uuid généré par l'app>", "etablissement_id": 12, "operateur": "wave",
     "selection": { "TFPCA": 3 }, "telephone_payeur": "0707070707" }
   ```
   - `uuid` : à générer côté Flutter et à **renvoyer tel quel en cas de nouvel essai** (coupure réseau) :
     le serveur renvoie alors le même paiement (`200`, `deja_enregistre: true`), jamais un doublon.
   - `selection` absente = tout ce qui est dû. Le montant est toujours recalculé par le serveur.
   - Réponse `201` : `data.statut = "en_attente"`, `instructions` (consigne à afficher) et `lien_paiement` :
     - **Wave** et **Orange Money** : `lien_paiement` est renseigné. L'app doit l'ouvrir **hors de l'app**
       (`launchUrl(..., mode: LaunchMode.externalApplication)`), pas dans une webview : Wave ouvre son application,
       Orange affiche sa page de paiement ;
     - **MTN MoMo** et **Moov Money** : `lien_paiement` est `null`, le client reçoit un push USSD et saisit son code.
   - `502 operateur_indisponible` : l'opérateur n'a pas répondu ; proposer de réessayer ou un autre moyen.
3. **Attendre la confirmation** : interroger `GET /paiements/{uuid}` toutes les 3 à 5 secondes
   jusqu'à `statut` = `confirme` (afficher le reçu) ou `echoue` (afficher `motif_echec`).
   Pendant ce suivi, le serveur relit lui-même le statut chez l'opérateur (au plus toutes les 10 s).
4. Sans réponse de l'opérateur sous 35 min (`PAIEMENT_EXPIRATION_MINUTES`), le serveur vérifie une dernière fois
   chez l'opérateur puis passe le paiement en `echoue`. Une confirmation tardive reste acceptée.

À la confirmation, le serveur :
- attribue le **numéro de reçu** `KRG-2026-004821` (séquence par année) ;
- enregistre les **périodes payées** figées au moment du paiement (une période ne peut pas être payée deux fois) ;
- envoie une **notification** dans l'app et un **SMS de reçu** au payeur.

## Agent

- `POST /agent/paiements` : mêmes champs, avec `operateur: "especes"` possible.
  - Espèces : confirmé immédiatement, reçu dans la réponse.
    Refusé si l'agent n'est pas autorisé (`especes_non_autorisees`), si sa caisse du jour est clôturée
    (`caisse_cloturee`) ou au-delà de son plafond journalier (`plafond_especes`, avec `reste_autorise`).
  - Mobile money assisté : comme le contribuable (`en_attente` puis confirmation).
  - Mode hors connexion : envoyer `date` (heure réelle de l'encaissement) et le même `uuid` qu'au moment de la saisie.

## Reçus

| Route | Accès | Rôle |
| --- | --- | --- |
| `GET /paiements/{uuid}` | contribuable concerné, agent | suivi et détail |
| `GET /contribuable/paiements?etablissement_id=&operateur=&statut=&du=&au=` | contribuable | historique + `meta.par_mois` + `meta.total_confirme` |
| `GET /recus/{numero}` | contribuable concerné, agent | reçu complet (lignes, périodes, pénalités, frais) |
| `GET /recus/verifier/{numero}` | **public** | authentique oui / non (scan du QR d'un reçu, anti faux tickets) |

Le champ `qr` du reçu (`RECU|KRG-2026-004821|15655`) est le contenu à mettre dans le QR code imprimé.

## Notifications des opérateurs (webhooks)

`POST /webhooks/{wave|mtn_momo|orange_money|moov_money}` (MTN peut aussi envoyer en `PUT`).
Chaque opérateur envoie **son propre format**, lu par son connecteur (`app/Services/Paiements/Operateurs`) :

| Opérateur | Authentification | Avant de confirmer |
| --- | --- | --- |
| Wave | en-tête `Wave-Signature: t=…,v1=…` (HMAC-SHA256, 5 min de tolérance) | montant comparé |
| MTN MoMo | aucune (rappel non signé) | statut **relu** chez MTN (`GET requesttopay/{id}`) |
| Orange Money | `notif_token` comparé à celui reçu à la création (`notif_url?ref=<uuid>`) | statut relu (`transactionstatus`) |
| Moov Money | aucune | statut relu (`getTransactionStatus`) |

- Authenticité non établie → `401`, rien n'est confirmé.
- Montant différent du total attendu → paiement **non** confirmé, incident noté dans `journal_audit`.
- Notification rejouée → aucun effet (pas de second reçu ni de second SMS).
- Deux paiements simultanés pour les mêmes périodes → les périodes ne sont enregistrées qu'une fois,
  le second paiement est marqué `periodes_deja_payees` dans `journal_audit` (remboursement par le bureau).
- Chaque notification est conservée dans `webhooks_operateur` (sans les jetons Orange).
- Notification perdue : `php artisan paiements:verifier` (planifié toutes les 2 min) relit les paiements en attente.

Ce qu'il faut obtenir auprès de chaque opérateur et les variables `.env` : voir `docs/OPERATEURS_PAIEMENT.md`.

## Développement (Laragon)

- `PAIEMENT_MODE=simulation` (par défaut) : aucun opérateur n'est appelé. Un opérateur peut passer en réel
  seul (`WAVE_MODE=direct`) pendant que les autres restent simulés.
- Pour simuler la réponse de l'opérateur :
  `POST /api/v1/dev/paiements/{uuid}/simuler` `{ "resultat": "succes" }` (ou `"echec"`).
  Cette route n'existe pas en production.
- En simulation, un webhook peut aussi être envoyé au format normalisé
  `{ "reference_interne": "<uuid>", "statut": "succes", "montant": 15655 }`, signé par
  `X-Signature: sha256=<HMAC du corps>` avec `PAIEMENT_SIMULATION_SECRET` (non signé accepté hors production si vide).
- Tâches planifiées (vérification et expiration des paiements, purge des jetons) : `php artisan schedule:work`.
