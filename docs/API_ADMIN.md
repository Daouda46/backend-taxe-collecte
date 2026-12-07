# API — Site d'administration (bureau de la mairie)

Base : `http://backend-taxe-collecte.test/api/v1` · préfixe `/admin` · authentification **Bearer** (Sanctum).
Le jeton s'obtient par `POST /auth/admin/login` (voir `API_CONNEXION.md`). Toutes les routes exigent
le profil `admin` ; certaines exigent en plus un rôle (colonne « Rôle »). `super_admin` a tous les droits.

Conventions :
- listes paginées : `?page=&par_page=` → `{ "data": [...], "meta": { "page", "pages", "total", "par_page", ... } }` ;
- périodes : `?du=AAAA-MM-JJ&au=AAAA-MM-JJ` ;
- erreurs : `422` validation (`errors`), `{ "message", "code" }` pour les erreurs métier ;
- toutes les données sont limitées à la commune de l'administrateur connecté ;
- les actions sensibles sont inscrites au journal d'audit (`GET /admin/audit`).

## Rôles du bureau

| Rôle | Droits en écriture |
|---|---|
| `super_admin` | tout, y compris paramétrage et comptes du bureau |
| `recouvrement` | agents, établissements (validation…), réclamations, signalements, notifications, projets |
| `receveur` | caisse (versements), annulation de paiements |
| `superviseur` | signalements |
| `lecture` | consultation seulement |

`GET /auth/me` et les réponses de connexion renvoient `compte.permissions` (liste de droits) pour adapter l'interface.

## Pilotage et cartographie

| Méthode | Route | Rôle | Description |
|---|---|---|---|
| GET | `/admin/tableau-de-bord` | | Indicateurs du jour et du mois, évolution, alertes |
| GET | `/admin/carte` | | Contour de la commune, quartiers (contour + taux), marchés, établissements géolocalisés avec statut, agents, projets |
| GET | `/admin/agents/carte` | | Positions GPS et tracés du jour des agents (rafraîchissement) |
| GET | `/admin/referentiels` | | Commune, quartiers, marchés, taxes (tarifs), catégories, activités, fréquences |
| GET | `/admin/statistiques` | | Résumé, par jour, quartier, taxe, opérateur, canal, agent, évolution 12 mois |
| GET | `/admin/retardataires` | | `q, quartier_id, min_montant` · `meta.montant_total` |
| GET | `/admin/exports/{type}` | | CSV (`;`, UTF-8 BOM) : `paiements, etablissements, retardataires, clotures, contribuables, agents` |

## Établissements et contribuables

| Méthode | Route | Rôle | Description |
|---|---|---|---|
| GET | `/admin/etablissements` | | Filtres `q, statut, quartier_id, marche_id, categorie_id, agent_id, contribuable_id, rattache, origine, tri` · `meta.par_statut`, `meta.montant_total_du` |
| GET | `/admin/etablissements/en-validation` | | Déclarations des contribuables à valider |
| GET | `/admin/etablissements/{id}` | | Fiche complète : taxes, échéances, paiements, contrôles, historique |
| POST | `/admin/etablissements` | recouvrement | Création (code `ETB-<COMMUNE>-00001` attribué) |
| PATCH | `/admin/etablissements/{id}` | recouvrement | Modification |
| DELETE | `/admin/etablissements/{id}` | recouvrement | Suppression (sans paiement) |
| POST | `/admin/etablissements/{id}/valider` | recouvrement | Valide une déclaration |
| POST | `/admin/etablissements/{id}/rejeter` | recouvrement | `{ motif }` — le contribuable est notifié |
| PATCH | `/admin/etablissements/{id}/fermeture` | recouvrement | `{ ferme, depuis }` |
| POST | `/admin/etablissements/{id}/taxes` | recouvrement | Ajoute une taxe `{ taxe_id, frequence, date_debut }` |
| PATCH | `/admin/assujettissements/{id}` | recouvrement | `frequence, exonere, motif_exoneration, date_debut, actif` |
| GET | `/admin/contribuables` · `/{id}` | | Liste et fiche |
| PATCH | `/admin/contribuables/{id}` | recouvrement | Modification / désactivation |

## Agents et terrain

| Méthode | Route | Rôle | Description |
|---|---|---|---|
| GET | `/admin/agents` · `/{id}` | | Liste avec activité du jour ; fiche avec 30 jours d'activité |
| POST | `/admin/agents` | recouvrement | Création (matricule `AGT-0001` auto) |
| PATCH | `/admin/agents/{id}` | recouvrement | Modification, objectifs, plafond d'espèces, activation |
| POST | `/admin/agents/{id}/plaques` | recouvrement | Dotation en plaques |
| POST | `/admin/agents/{id}/reinitialiser` | recouvrement | Nouveau PIN |
| GET | `/admin/agents/{id}/services` | | Tournées de l'agent |
| GET | `/admin/services/{uuid}` | | Tournée : tracé GPS, étapes, encaissements |
| GET | `/admin/controles` | | Contrôles, constats, mises en demeure |

## Paiements et caisse

| Méthode | Route | Rôle | Description |
|---|---|---|---|
| GET | `/admin/paiements` | | Filtres `q, statut, operateur, canal, agent_id, quartier_id, etablissement_id, contribuable_id, du, au` · totaux en `meta` |
| GET | `/admin/paiements/{uuid}` | | Détail, lignes, périodes, notifications opérateur, historique |
| POST | `/admin/paiements/{uuid}/annuler` | receveur | `{ motif, remboursement? }` — libère les périodes payées |
| GET | `/admin/caisse/jour` | | `?date=` encaissements par agent et clôtures |
| GET | `/admin/clotures` | | `statut=a_verser|verse|ecart, agent_id, du, au` |
| PATCH | `/admin/clotures/{id}` | receveur | `{ montant_verse, observation }` (observation obligatoire en cas d'écart : `observation_requise`) |
| GET | `/admin/rapprochement` | | Relevé par opérateur et par jour, alertes (doubles paiements, montants incohérents) |
| GET | `/admin/webhooks` | | Notifications brutes des opérateurs |
| GET | `/recus/{numero}` | | Reçu (contribuable, agent ou bureau) |
| GET | `/recus/verifier/{numero}` | public | Authenticité d'un reçu |

## Relation usagers

| Méthode | Route | Rôle | Description |
|---|---|---|---|
| GET | `/admin/reclamations` | | `statut, type, q` · `meta.par_statut` |
| PATCH | `/admin/reclamations/{id}` | recouvrement | `{ statut, reponse }` — le contribuable est notifié |
| GET | `/admin/signalements` | | `statut, type, agent_id` |
| PATCH | `/admin/signalements/{id}` | recouvrement, superviseur | `{ statut, suite_donnee, agent_id }` |
| GET / POST | `/admin/notifications` | recouvrement (POST) | Historique ; diffusion `{ cible: tous|quartier|retardataires|contribuable, quartier_id, contribuable_id, titre, message, type, sms }` |
| GET / POST / PATCH / DELETE | `/admin/projets` | recouvrement (écriture) | Projets communaux affichés dans l'application |

## Journaux

| Méthode | Route | Description |
|---|---|---|
| GET | `/admin/audit` | `action` (préfixe), `acteur_type`, `cible_type`, `du`, `au` |
| GET | `/admin/sms` | `statut, objet, q` (les codes de connexion sont masqués) |

## Paramétrage et comptes (super_admin)

| Méthode | Route | Description |
|---|---|---|
| PATCH | `/admin/commune` | Identité, pénalités, frais, précision GPS, contacts, contour |
| POST / PATCH / DELETE | `/admin/quartiers` | `{ code, nom, contour: [[lat,lng],...] }` |
| POST / PATCH / DELETE | `/admin/marches` | `{ code, nom, quartier_id, lat, lng }` |
| POST / PATCH / DELETE | `/admin/taxes` | `{ code, libelle, tarif_mensuel, frequences[] }` — changement de tarif journalisé |
| POST / PATCH / DELETE | `/admin/categories` | `{ code, libelle, icone, au_marche, taxes: [{ taxe_id, frequence_defaut }] }` |
| POST / PATCH / DELETE | `/admin/activites` | `{ code, libelle, categorie_id }` |
| POST | `/admin/config/import` | Fichier `mairie.json` (multipart `fichier`) |
| GET / POST / PATCH | `/admin/administrateurs` | Comptes du bureau et rôles |
| PATCH | `/admin/profil` | (tout administrateur) nom, e-mail, téléphone, changement de code |

## CORS et Sanctum

Le site d'administration est une application séparée (Vite, port 5173 en développement). Il s'authentifie
par **jeton Bearer** : pas de cookie, donc pas de `SANCTUM_STATEFUL_DOMAINS` ni de `/sanctum/csrf-cookie`.

`config/cors.php` autorise `api/*` pour les origines listées dans `FRONT_URLS`
(toutes si la variable est vide) et expose `Content-Disposition` pour le nom des exports CSV.

```dotenv
FRONT_URLS=http://localhost:5173,http://front-taxe-collecte.test
```

Après modification : `php artisan config:clear`.

## Données de démonstration

```bash
php artisan migrate --seed                          # référentiels + comptes de test (ADM-001 / 1234)
php artisan db:seed --class=DonneesDemoSeeder       # 160 établissements, paiements, tournées… (refusé en production)
```
