# Backend « Collecte digitale des taxes communales » — Fonctionnalités

Document déduit de l'application Flutter `taxe_collecte` (écrans, modèles, `app_state.dart`, `periodes.dart`, `mock_data.dart`).
Tout ce que l'application fait aujourd'hui en mémoire doit être porté par l'API Laravel décrite ici.

- Framework : Laravel 12 (PHP 8.2), API REST JSON sous `/api/v1`.
- Authentification : Laravel Sanctum (jetons Bearer), trois profils : **contribuable**, **agent**, **administrateur**.
- Base : MySQL (Laragon). Script : `database/sql/taxe_collecte.sql`. Migrations : `database/migrations/2026_12_06_*`.
- Montants en FCFA entiers. Dates au fuseau `Africa/Abidjan`.

---

## 1. Profils, rôles et authentification

| Profil | Connexion | Ce qu'il voit |
| --- | --- | --- |
| Contribuable | Téléphone (10 chiffres) + code SMS (OTP) | Ses établissements, paiements, reçus, notifications, réclamations |
| Agent collecteur | Matricule (`AGT-0012`) + PIN | Établissements des quartiers de son secteur, sa tournée, sa caisse |
| Administrateur (bureau) | Identifiant (`ADM-001`) + code / mot de passe | Toute la commune : suivi des agents, validation, paramétrage, statistiques |

Rôles administrateur : `super_admin` (tout, y compris paramétrage et comptes), `recouvrement` (suivi agents, validation, réclamations), `receveur` (caisse, versements, rapprochement), `superviseur` (lecture + suivi terrain), `lecture`.

Règles :
- Normalisation du téléphone : suppression des espaces, retrait de l'indicatif `225` si présent → 10 chiffres.
- OTP : 4 à 6 chiffres, validité 5 min, 5 tentatives max, 1 envoi / 60 s par numéro (limitation de débit), code stocké haché.
- Numéro inconnu à la vérification OTP → création du compte (inscription : nom, prénoms) + notification « Bienvenue ».
- PIN agent stocké haché ; blocage après 5 échecs ; possibilité de lier l'agent à un téléphone (`device_id`).
- La déconnexion d'un agent **termine son service en cours** (motif `deconnexion`).
- Middleware par profil : `auth:sanctum` + `abilities` (`contribuable`, `agent`, `admin`) + policies Laravel.

| Méthode | Endpoint | Description |
| --- | --- | --- |
| POST | `/auth/contribuable/otp` | Envoie un code SMS au numéro |
| POST | `/auth/contribuable/verifier` | Vérifie le code ; renvoie le jeton (+ `nouveau_compte: true` si inconnu) |
| POST | `/auth/contribuable/inscription` | Complète nom / prénoms d'un nouveau compte |
| POST | `/auth/agent/login` | Matricule + PIN → jeton |
| POST | `/auth/admin/login` | Identifiant + code → jeton |
| POST | `/auth/logout` | Révoque le jeton (et arrête le service d'un agent) |
| GET | `/auth/me` | Profil connecté |

---

## 2. Paramétrage de la mairie (référentiels)

Aujourd'hui dans `assets/config/mairie.json` ; doit être servi par l'API et modifiable par le bureau.
**Le contribuable ne saisit jamais le nom ni le type de son établissement** : il choisit une activité dans une liste.

Données : commune (nom, région, maire, receveur, préfixes reçu et plaque, contour GPS), quartiers (contour, centre), marchés (quartier, position), taxes (code, libellé, description, base légale, tarif mensuel, fréquences autorisées, icône), catégories (icône, au marché, taxes par défaut avec fréquence), activités (catégorie).

| Méthode | Endpoint | Accès | Description |
| --- | --- | --- | --- |
| GET | `/config` | public | Tout le paramétrage en une réponse (même forme que `mairie.json`), avec `version`/`ETag` pour le cache hors ligne |
| GET | `/quartiers`, `/marches`, `/taxes`, `/categories`, `/activites?categorie=` | public | Listes séparées |
| GET | `/taxes/{code}/tarifs` | public | Montant par fréquence calculé (journalier, hebdo, mensuel, trimestriel, annuel) |
| CRUD | `/admin/communes/{id}`, `/admin/quartiers`, `/admin/marches`, `/admin/taxes`, `/admin/categories`, `/admin/activites` | super_admin | Paramétrage |
| POST | `/admin/config/import` | super_admin | Import du fichier `mairie.json` (seeder initial) |

Paramètres de commune : taux de pénalité (10 %), délai avant pénalité (30 jours), frais mobile money à la charge du contribuable (oui/non), précision GPS max recensement (20 m) et tracé (50 m), numéros d'aide (service des recettes, USSD `*144*99#`, WhatsApp).

---

## 3. Moteur de calcul des échéances (cœur métier)

À porter fidèlement de `periodes.dart` et `app_state.dart` dans un service `EcheanceService` (testé unitairement).

**Périodes** — clé unique par fréquence :
`J:2026-11-25` (jour), `S:2026-11-23` (semaine commençant le lundi), `M:2026-11` (mois), `T:2026-4` (trimestre), `A:2026` (année).
- Le **dimanche n'est pas taxable** : pour le journalier, un dimanche est rattaché au samedi précédent et sauté dans la suite.

**Montant d'une période** (à partir du tarif mensuel, arrondi au multiple de 25 FCFA supérieur) :
- journalier = tarif / 26 ; hebdomadaire = tarif × 12 / 52 ; mensuel = tarif ;
- trimestriel = tarif × 3 × 0,98 (remise 2 %) ; annuel = tarif × 12 × 0,95 (remise 5 %).

**État d'une taxe pour un établissement** :
- Exonérée ou date de début future → rien à payer.
- Retards = périodes échues non payées depuis `date_debut` (antériorité limitée à **60 jours** pour le journalier), hors période en cours.
- **Pénalité de 10 %** du montant de la période si elle est échue depuis plus de **30 jours**.
- Montant dû = montant période × (nb retards + période courante si non payée) + pénalités.

**Statut d'un établissement** : `en_validation` (non validé) → `ferme` → `en_retard` (au moins une période échue impayée) → `a_payer` (période courante due) → `a_jour`. Un établissement fermé ou non validé ne doit rien.

**Ordre de paiement** : d'abord les retards (du plus ancien au plus récent), puis la période en cours, puis les périodes futures (paiement d'avance). Interdit de payer une période future en laissant une période plus ancienne impayée.

**Changement de fréquence** : refusé s'il y a des retards sur la taxe ; prend effet au 1er du mois suivant (au trimestre suivant pour le trimestriel, au 1er janvier pour l'annuel) ; application automatique à la date d'effet (tâche planifiée).

**Attestation de régularité** : possible seulement si tous les établissements validés et ouverts du contribuable n'ont aucun retard. Valable jusqu'à la fin du mois en cours.

---

## 4. Établissements

Champs : code de plaque `ETB-KRG-01001`, activité (donne le nom), quartier, marché (facultatif), emplacement, position GPS + précision, superficie, photo de façade, propriétaire (nom, téléphone), contribuable rattaché, fermé, validé, agent recenseur, date de recensement, taxes (assujettissements).

Règles :
- Position obligatoirement **dans le contour de la commune** (test point-dans-polygone côté serveur) ; précision ≤ 20 m pour un recensement agent.
- Le quartier doit contenir le point (ou être celui choisi, avec alerte en cas d'incohérence).
- Code de plaque généré par séquence (`sequences`, type `plaque`), unique.
- Taxes proposées par défaut selon la catégorie ; seules les fréquences autorisées par la taxe sont acceptées.
- Date de début de chaque taxe = début de la période courante au moment du recensement.
- Déclaration par un contribuable → `valide = 0` (« En validation ») jusqu'à validation par un agent ou le bureau.
- Recensement par un agent → `valide = 1`, décrément de ses **plaques restantes**, SMS d'information au propriétaire.
- **Rattachement par QR** : un contribuable rattache un établissement via son code ; refusé si déjà rattaché à un autre compte dont le téléphone diffère du téléphone du propriétaire.

| Méthode | Endpoint | Accès | Description |
| --- | --- | --- | --- |
| GET | `/contribuable/etablissements` | contribuable | Mes établissements avec statut, montant dû, prochaine échéance |
| GET | `/contribuable/etablissements/{id}` | contribuable | Détail : taxes, état de chaque taxe, paiements, contrôles |
| POST | `/contribuable/etablissements` | contribuable | Déclarer un établissement (en validation) |
| POST | `/contribuable/etablissements/rattacher` | contribuable | Rattacher par code de plaque |
| PATCH | `/contribuable/etablissements/{id}/fermeture` | contribuable | Signaler fermé / rouvert |
| PATCH | `/contribuable/assujettissements/{id}/frequence` | contribuable | Demander un changement de fréquence |
| GET | `/agent/etablissements` | agent | Établissements de son secteur, triés par priorité (retard, à payer, à jour), filtrables par statut |
| GET | `/agent/etablissements/code/{code}` | agent | Recherche par code de plaque (scan QR) |
| GET | `/agent/etablissements/{id}` | agent | Fiche + état des taxes + historique |
| POST | `/agent/etablissements` | agent | Recensement en 4 étapes (établissement, localisation, propriétaire, fiscalité et plaque) + photo |
| POST | `/agent/etablissements/{id}/valider` | agent | Valider une déclaration de contribuable sur place |
| GET/PATCH | `/admin/etablissements` | admin | Liste, recherche, carte, modification, validation/rejet, fermeture, exonération |

---

## 5. Paiements et reçus

**Canaux** : `Application` (contribuable), `Agent` (encaissement assisté ou espèces), `USSD`, `WhatsApp`.
**Opérateurs** : Wave (frais 1 %), Orange Money, MTN MoMo, Moov Money (1,5 %), Espèces (0 %). Préfixes de référence : WV, OM, MP, MV, ESP.

Déroulé :
1. **Devis** : l'app envoie l'établissement, le nombre de périodes par taxe et l'opérateur ; le serveur recalcule les lignes (périodes, montant, pénalité), les frais et le total. *Le serveur ne fait jamais confiance au montant envoyé par le téléphone.*
2. **Initiation** : création du paiement `en_attente` avec un `uuid` (idempotence), appel de l'API opérateur / agrégateur (push USSD ou lien Wave).
3. **Webhook opérateur** : vérification de signature, journalisation dans `webhooks_operateur`, passage à `confirme` ou `echoue`.
4. **Confirmation** : attribution du **numéro de reçu** séquentiel `KRG-2026-004821`, enregistrement des **périodes payées** (contrainte d'unicité = pas de double paiement), notification push « Paiement confirmé » et SMS reçu.
5. Les fonds vont directement sur le compte marchand de la commune.

Espèces : seulement par un agent autorisé, sous son **plafond journalier** (150 000 FCFA par défaut), et tant que sa caisse du jour n'est pas clôturée.

**Hors connexion (agent)** : les encaissements sont stockés sur le téléphone avec leur `uuid` puis envoyés par lot ; le serveur les accepte une seule fois (idempotence), revérifie les périodes et confirme.

**Vérification de reçu** (anti faux tickets) : un agent ou n'importe qui scanne le QR du reçu → authentique / introuvable.

| Méthode | Endpoint | Accès | Description |
| --- | --- | --- | --- |
| POST | `/paiements/devis` | contribuable, agent | Calcul détaillé avant paiement (sélection par défaut = tout ce qui est dû) |
| POST | `/paiements` | contribuable, agent | Initier un paiement (mobile money) ou enregistrer des espèces |
| GET | `/paiements/{uuid}/statut` | contribuable, agent | Suivi pendant la validation sur le téléphone (polling) |
| POST | `/webhooks/{operateur}` | public signé | Confirmation des opérateurs |
| GET | `/contribuable/paiements` | contribuable | Historique filtrable (établissement, taxe, opérateur, période) avec totaux par mois |
| GET | `/contribuable/etablissements/{id}/calendrier` | contribuable | Jours / périodes payés et impayés |
| GET | `/recus/{numero}` | contribuable, agent | Détail d'un reçu |
| GET | `/recus/{numero}/pdf` | contribuable, agent | Reçu PDF avec QR code |
| GET | `/recus/verifier/{numero}` | public | Authenticité d'un reçu |
| POST | `/agent/synchronisation` | agent | Envoi par lot des paiements, contrôles et points GPS saisis hors ligne |
| POST | `/admin/paiements/{id}/annuler` | receveur | Annulation / remboursement (avec motif, audit) |

USSD / WhatsApp (phase 2) : `POST /ussd/callback`, `POST /whatsapp/webhook` — consultation du montant dû par code de plaque et paiement.

---

## 6. Agent : tournée, contrôles, caisse

**Service et tracé GPS**
- « Démarrer mon service » crée un service ; un seul service en cours par agent.
- Points GPS envoyés par lots pendant le service seulement ; serveur : rejet des points de précision > 50 m, des points à moins de 5 m du précédent, marquage `dans_commune = 0` pour les points hors commune.
- « Arrêter » ferme le service ; calcul de la distance, du nombre de points et des anomalies.
- Source `GPS` ou `Simulation` (démonstration, à interdire en production).

**Objectifs du jour** : nombre de contrôles (25) et montant (60 000 FCFA) ; progression renvoyée par l'API.

**Contrôle et constat**
- Scan de plaque → contrôle enregistré avec le statut et le montant dû au moment du contrôle.
- Constat : nature (non-paiement, occupation non déclarée, superficie supérieure, refus de présenter le reçu, établissement fermé, autre), commentaire, photo, position.
- **Mise en demeure** : notification au contribuable « régularisez sous 8 jours », échéance enregistrée.

**Caisse du jour** : total espèces, total mobile money, nombre de reçus, objectif ; **clôture** une fois par jour (bloque les espèces ensuite) ; le bureau enregistre le versement des espèces et les écarts.

| Méthode | Endpoint | Description |
| --- | --- | --- |
| GET | `/agent/tableau-de-bord` | Objectifs, contrôles et encaissements du jour, service en cours, plaques restantes, éléments à synchroniser |
| POST | `/agent/services` | Démarrer le service |
| POST | `/agent/services/{uuid}/points` | Lot de points GPS |
| POST | `/agent/services/{uuid}/arreter` | Arrêter le service |
| GET | `/agent/services` | Mes tournées (historique) |
| GET | `/agent/services/{uuid}` | Tracé + contrôles + encaissements de la tournée (chronologie) |
| POST | `/agent/controles` | Contrôle ou constat (+ mise en demeure) |
| GET | `/agent/controles?date=` | Mes contrôles |
| GET | `/agent/caisse` | Caisse du jour |
| POST | `/agent/caisse/cloture` | Clôturer la caisse |
| GET | `/agent/carte` | Établissements du secteur géolocalisés avec statut |

---

## 7. Contribuable : espace personnel

| Méthode | Endpoint | Description |
| --- | --- | --- |
| GET | `/contribuable/tableau-de-bord` | Montant total dû, établissements et statut, prochaine échéance, « en règle » oui/non |
| GET/PATCH | `/contribuable/profil` | Nom, prénoms, CNI, langue (Français, Dioula, Sénoufo…), notifications push / SMS, jeton FCM |
| GET | `/contribuable/notifications` | Liste + nombre non lues |
| POST | `/contribuable/notifications/{id}/lu` et `/contribuable/notifications/tout-lu` | Marquer lu |
| GET/POST | `/contribuable/reclamations` | Mes réclamations / nouvelle réclamation (objet, établissement, description, pièce jointe) ; numéro `REC-2026-00088` ; délai cible 72 h |
| POST | `/signalements` | Signaler un abus (agent qui exige des espèces, ticket non officiel, montant supérieur au tarif, comportement inapproprié, autre) ; référence `SIG-xxxxxx` ; possible anonymement |
| GET | `/contribuable/attestation` | Attestation si en règle, sinon liste des établissements à régulariser |
| GET | `/contribuable/attestation/pdf` | PDF avec QR `SIDCF-ATT|numéro|contribuable` |
| GET | `/attestations/verifier/{code}` | Vérification publique d'une attestation |
| GET | `/projets` | Projets communaux sur la carte (budget, avancement, part financée par les taxes, statut) |

---

## 8. Bureau de la mairie (administration)

- **Suivi des agents** : carte des agents (en service avec tracé en direct / dernière position connue), nombre en service / hors service, historique des tournées par agent, points hors commune.
- **Gestion des agents** : création, PIN, quartiers affectés, objectifs, plafond espèces, autorisation espèces, dotation en plaques, désactivation.
- **Validation** des établissements déclarés par les contribuables ; correction ; exonérations (avec motif).
- **Réclamations** : file de traitement, réponse, statut (En cours / Traitée / Rejetée), notification au contribuable.
- **Signalements** : enquête, suite donnée, lien avec l'agent mis en cause.
- **Caisse et versements** : clôtures des agents, versements d'espèces, écarts ; rapprochement mobile money avec les relevés opérateurs.
- **Statistiques** : encaissé du mois par quartier, taux d'établissements à jour par quartier, par taxe, par opérateur, par agent, par canal ; évolution mensuelle ; liste des retardataires ; exports Excel/CSV/PDF.
- **Projets communaux** : CRUD et publication.
- **Notifications de masse** : message à tous ou par quartier (SMS / push).
- **Journal d'audit** : toutes les actions sensibles (validation, annulation, exonération, changement de tarif).

| Méthode | Endpoint | Description |
| --- | --- | --- |
| GET | `/admin/agents/carte` | Position et service en cours de chaque agent |
| GET | `/admin/agents/{id}/services` | Tournées d'un agent |
| GET | `/admin/services/{uuid}` | Tracé en direct ou historique |
| CRUD | `/admin/agents` | Gestion des agents |
| GET | `/admin/etablissements/en-validation` | Déclarations à valider |
| POST | `/admin/etablissements/{id}/valider` / `rejeter` | Décision |
| PATCH | `/admin/assujettissements/{id}` | Exonération, fréquence, date de début |
| GET/PATCH | `/admin/reclamations` | Traitement |
| GET/PATCH | `/admin/signalements` | Traitement |
| GET/PATCH | `/admin/clotures` | Versements des agents |
| GET | `/admin/statistiques/quartiers`, `/taxes`, `/agents`, `/operateurs`, `/evolution` | Tableaux de bord |
| GET | `/admin/exports/{type}` | Exports |
| CRUD | `/admin/projets` | Projets communaux |
| POST | `/admin/notifications` | Diffusion |
| GET | `/admin/audit` | Journal |

---

## 9. Tâches planifiées et files d'attente

| Tâche | Fréquence | Rôle |
| --- | --- | --- |
| Appliquer les changements de fréquence | quotidien 00:05 | `frequence_a_venir` → `frequence` à la date d'effet |
| Rappels d'échéance | quotidien 07:00 | Notification « Échéance du jour » / fin de mois |
| Avis de retard | quotidien | Notification + SMS pour les retards |
| Paiements en attente expirés | toutes les 5 min | Passer en `echoue` après 15 min sans webhook, interroger l'opérateur |
| Clôture automatique des services | 23:59 | Arrêter les services restés ouverts (`motif_fin = automatique`) |
| Envoi des SMS et push | file `jobs` | Envoi asynchrone, réessais |
| Purge des OTP | quotidien | Supprimer les codes expirés |

---

## 10. Intégrations externes

- **Mobile money** : agrégateur (CinetPay, PayDunya, Hub2…) ou API directes Wave / Orange Money / MTN MoMo / Moov ; webhooks signés.
- **SMS** : fournisseur local (OTP, reçus, rappels) ; journal `sms_envoyes`.
- **Notifications push** : Firebase Cloud Messaging.
- **Cartographie** : contours en JSON (option : MySQL spatial ou PostGIS plus tard).
- **PDF** : reçus et attestations (barryvdh/laravel-dompdf + QR code).
- **Stockage** : photos de façade, constats, pièces jointes (`storage/app/public` ou S3).

---

## 11. Sécurité et exigences techniques

- HTTPS, jetons Sanctum avec expiration, limitation de débit (OTP, login, webhooks).
- Contrôle d'accès strict : un contribuable ne voit que ses données ; un agent que son secteur ; le bureau selon son rôle.
- Montants toujours recalculés côté serveur ; transactions SQL et verrous (`SELECT … FOR UPDATE`) sur les séquences et les périodes payées.
- Idempotence par `uuid` (paiements, contrôles, services) pour le mode hors connexion.
- Journal d'audit, sauvegardes quotidiennes, horodatage serveur et horodatage téléphone conservés.
- Format de réponse JSON homogène (`data`, `meta`, `message`, erreurs 422 de validation en français).

---

## 12. Tables de la base (33)

Référentiels : `communes`, `quartiers`, `marches`, `taxes`, `taxe_frequences`, `categories_etablissement`, `categorie_taxes`, `activites`.
Utilisateurs : `contribuables`, `otp_codes`, `agents`, `agent_quartier`, `administrateurs`, `personal_access_tokens`.
Établissements : `etablissements`, `assujettissements`, `changements_frequence`.
Tournées : `services_agent`, `points_trace`.
Paiements : `paiements`, `paiement_lignes`, `periodes_payees`, `clotures_caisse`, `webhooks_operateur`, `sequences`.
Contrôle et relation usager : `controles`, `reclamations`, `signalements`, `attestations`.
Communication : `notifications_contribuables`, `sms_envoyes`, `projets_communaux`, `journal_audit`.

Les migrations Laravel par défaut (`users`, `cache`, `jobs`) sont conservées : `jobs` sert aux files d'attente, `cache` au cache ; `users` n'est pas utilisée par l'application.
