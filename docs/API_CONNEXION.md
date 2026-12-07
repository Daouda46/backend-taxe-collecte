# API — Connexion et session

Base : `http://backend-taxe-collecte.test/api/v1` (Laragon). Réponses en JSON, messages en français.
Chaque erreur fonctionnelle renvoie `{ "message": "...", "code": "..." }`.

**Règle générale : tout compte confirme son numéro par SMS** — à la création (contribuable),
à la première connexion (agent, bureau), après tout changement de numéro, et après 24 h d'inactivité.

## Contribuable : téléphone + code SMS

1. `POST /auth/contribuable/otp` `{ "telephone": "07 07 07 07 07" }`
   → SMS envoyé (code à 4 chiffres, valable 5 min, renvoi possible après 60 s, 5 envois / heure).
   Réponse : `telephone` normalisé, `compte_existant`, `longueur_code`.
2. `POST /auth/contribuable/verifier` `{ "telephone", "code", "appareil"? }`
   - compte existant → `{ "jeton", "profil": "contribuable", "compte": {...} }`
   - nouveau numéro → `{ "nouveau_compte": true, "jeton_inscription" }` (le compte n'est **pas** encore créé)
3. (nouveau numéro) `POST /auth/contribuable/inscription` `{ "jeton_inscription", "nom", "prenoms" }` → `201` + jeton.
   Le compte n'est créé qu'avec un `jeton_inscription`, donc seulement après un code SMS valide.

Erreurs : `otp_incorrect` (+ `essais_restants`), `otp_bloque` (5 essais), `otp_expire`, `otp_trop_rapide` (429, + `attente_secondes`), `telephone_invalide`.

## Agent et bureau

- `POST /auth/agent/login` `{ "matricule": "AGT-0012", "pin": "1234" }`
- `POST /auth/admin/login` `{ "identifiant": "ADM-001", "code": "1234" }`

**Première connexion (activation du compte créé par le bureau)** : si le numéro n'a jamais été confirmé,
la réponse est `202` (pas de jeton) :
```json
{ "activation_requise": true, "jeton_activation": "...", "telephone_masque": "05 •• •• •• 12" }
```
Un code est envoyé au numéro de l'agent. Puis :
- `POST /auth/activation/verifier` `{ "jeton_activation", "code" }` → jeton (compte activé) ;
- `POST /auth/activation/renvoyer` `{ "jeton_activation" }` → nouveau code. Le jeton d'activation est valable 15 min.

Les connexions suivantes avec le PIN donnent directement un jeton.
Si le bureau modifie le numéro d'un agent, la confirmation par SMS est redemandée à sa prochaine connexion.
Pour le bureau, l'activation s'applique dès qu'un numéro est renseigné sur le compte.

5 PIN / codes faux → blocage 15 min (`compte_bloque`, 429).

## Utiliser le jeton

En-tête `Authorization: Bearer <jeton>` sur toutes les routes protégées.
`GET /auth/me` renvoie le profil connecté. `POST /auth/logout` supprime le jeton (et termine le service d'un agent).

## Expiration après 24 h d'inactivité → code SMS (tous profils)

- Le jeton reste valide tant que l'application fait des appels : **chaque appel repousse l'expiration de 24 h**.
- Après 24 h sans aucun appel, l'API répond `401` :
  ```json
  { "message": "Votre session a expiré après 24 h d’inactivité. Confirmez avec le code que nous allons vous envoyer par SMS.",
    "code": "session_expiree", "profil": "agent", "reprise": "sms" }
  ```
- L'application garde l'ancien jeton et enchaîne, **pour le contribuable comme pour l'agent** :
  1. `POST /auth/reprise/otp` `{ "ancien_jeton" }` → code envoyé au numéro du compte (`telephone_masque` dans la réponse) ;
  2. `POST /auth/reprise/verifier` `{ "ancien_jeton", "code" }` → nouveau jeton. L'ancien est supprimé.
- La reprise par SMS est possible pendant 30 jours (`SESSION_REPRISE_JOURS`). Au-delà, ou si `reprise_impossible`,
  reconnexion normale (téléphone pour le contribuable, matricule + PIN pour l'agent).
- `code: "non_authentifie"` = jeton absent ou invalide → écran de connexion normal.
- Durée d'inactivité réglable : `SESSION_INACTIVITE_MINUTES=1440`.

## Variables `.env` utiles en développement

```
OTP_CODE_TEST=1234     # code fixe (ignoré en production)
OTP_EXPOSER=true       # renvoie "code_test" dans la réponse /otp (ignoré en production)
SMS_DRIVER=log         # les SMS sont écrits dans sms_envoyes et storage/logs, pas envoyés
```

## Autres routes de cette étape

| Méthode | Route | Profil |
| --- | --- | --- |
| GET | `/config` | public (gère `If-None-Match` / 304) |
| GET | `/contribuable/tableau-de-bord` | contribuable |
| GET | `/contribuable/etablissements`, `/contribuable/etablissements/{id}` | contribuable |
| PATCH | `/contribuable/assujettissements/{id}/frequence` `{ "frequence": "trimestrielle" }` | contribuable |
| POST | `/contribuable/devis` `{ "etablissement_id", "operateur", "selection"? }` | contribuable |
| GET | `/agent/etablissements?statut=en_retard&quartier=koko` | agent |
| GET | `/agent/etablissements/code/{code}` (scan de plaque), `/agent/etablissements/{id}` | agent |
| POST | `/agent/devis` (espèces autorisées) | agent |
