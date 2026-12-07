-- =============================================================================
--  Collecte digitale des taxes communales — Base de données MySQL (Laragon)
--  Déduite de l'application Flutter « taxe_collecte » (mairie de Korhogo).
--
--  Utilisation :
--    mysql -u root < taxe_collecte.sql
--  ou HeidiSQL (Laragon) : Fichier > Exécuter un fichier SQL.
--
--  MySQL 8 / MariaDB 10.6+, moteur InnoDB, jeu de caractères utf8mb4.
--  Les montants sont en FCFA (entiers, pas de décimales).
--  Les coordonnées GPS sont en degrés décimaux (WGS84).
-- =============================================================================

CREATE DATABASE IF NOT EXISTS taxe_collecte
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE taxe_collecte;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- -----------------------------------------------------------------------------
-- 1. RÉFÉRENTIELS DE LA COMMUNE (paramétrage de la mairie)
-- -----------------------------------------------------------------------------

-- Commune (une seule pour l'instant : Korhogo, mais le modèle est multi-communes).
CREATE TABLE communes (
  id                           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code                         VARCHAR(20)  NOT NULL UNIQUE,            -- ex. KRG
  nom                          VARCHAR(120) NOT NULL,
  region                       VARCHAR(120) NOT NULL,
  maire                        VARCHAR(150) NOT NULL,
  receveur                     VARCHAR(150) NOT NULL,
  prefixe_recu                 VARCHAR(10)  NOT NULL,                   -- reçus : KRG-2026-000123
  prefixe_code                 VARCHAR(10)  NOT NULL,                   -- plaques : ETB-KRG-01001
  contour                      JSON         NOT NULL,                   -- [[lat,lng], ...]
  source_contour               VARCHAR(255) NULL,
  frais_a_charge_contribuable  TINYINT(1)   NOT NULL DEFAULT 1,
  taux_penalite                DECIMAL(5,4) NOT NULL DEFAULT 0.1000,    -- 10 %
  delai_penalite_jours         SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  precision_gps_max_recensement SMALLINT UNSIGNED NOT NULL DEFAULT 20,  -- mètres
  precision_gps_max_trace      SMALLINT UNSIGNED NOT NULL DEFAULT 50,   -- mètres
  telephone_service            VARCHAR(30)  NULL,
  code_ussd                    VARCHAR(30)  NULL,
  whatsapp                     VARCHAR(30)  NULL,
  actif                        TINYINT(1)   NOT NULL DEFAULT 1,
  created_at                   TIMESTAMP NULL,
  updated_at                   TIMESTAMP NULL
) ENGINE=InnoDB;

CREATE TABLE quartiers (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id  BIGINT UNSIGNED NOT NULL,
  code        VARCHAR(60)  NOT NULL,                 -- ex. haoussabougou
  nom         VARCHAR(120) NOT NULL,
  contour     JSON         NOT NULL,
  centre_lat  DECIMAL(10,7) NULL,
  centre_lng  DECIMAL(10,7) NULL,
  source      VARCHAR(255) NULL,
  created_at  TIMESTAMP NULL,
  updated_at  TIMESTAMP NULL,
  UNIQUE KEY uq_quartiers_commune_code (commune_id, code),
  CONSTRAINT fk_quartiers_commune FOREIGN KEY (commune_id) REFERENCES communes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE marches (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id  BIGINT UNSIGNED NOT NULL,
  quartier_id BIGINT UNSIGNED NOT NULL,
  code        VARCHAR(60)  NOT NULL,                 -- ex. m-grand-marche
  nom         VARCHAR(150) NOT NULL,
  lat         DECIMAL(10,7) NOT NULL,
  lng         DECIMAL(10,7) NOT NULL,
  created_at  TIMESTAMP NULL,
  updated_at  TIMESTAMP NULL,
  UNIQUE KEY uq_marches_commune_code (commune_id, code),
  CONSTRAINT fk_marches_commune  FOREIGN KEY (commune_id)  REFERENCES communes(id) ON DELETE CASCADE,
  CONSTRAINT fk_marches_quartier FOREIGN KEY (quartier_id) REFERENCES quartiers(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Taxes communales (DPM, TFPCA, ODP, PUB…). Tarif de référence mensuel.
CREATE TABLE taxes (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id    BIGINT UNSIGNED NOT NULL,
  code          VARCHAR(20)  NOT NULL,
  libelle       VARCHAR(150) NOT NULL,
  description   TEXT NULL,
  base_legale   VARCHAR(255) NULL,
  tarif_mensuel INT UNSIGNED NOT NULL,
  icone         VARCHAR(60)  NULL,
  actif         TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    TIMESTAMP NULL,
  updated_at    TIMESTAMP NULL,
  UNIQUE KEY uq_taxes_commune_code (commune_id, code),
  CONSTRAINT fk_taxes_commune FOREIGN KEY (commune_id) REFERENCES communes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Fréquences autorisées pour chaque taxe.
CREATE TABLE taxe_frequences (
  taxe_id    BIGINT UNSIGNED NOT NULL,
  frequence  ENUM('journaliere','hebdomadaire','mensuelle','trimestrielle','annuelle') NOT NULL,
  PRIMARY KEY (taxe_id, frequence),
  CONSTRAINT fk_taxe_frequences_taxe FOREIGN KEY (taxe_id) REFERENCES taxes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Catégories d'établissement (boutique, étal, atelier, maquis, kiosque…).
CREATE TABLE categories_etablissement (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id  BIGINT UNSIGNED NOT NULL,
  code        VARCHAR(60)  NOT NULL,
  libelle     VARCHAR(120) NOT NULL,
  icone       VARCHAR(60)  NULL,
  au_marche   TINYINT(1)   NOT NULL DEFAULT 0,
  actif       TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  TIMESTAMP NULL,
  updated_at  TIMESTAMP NULL,
  UNIQUE KEY uq_categories_commune_code (commune_id, code),
  CONSTRAINT fk_categories_commune FOREIGN KEY (commune_id) REFERENCES communes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Taxes appliquées par défaut à une catégorie, avec leur fréquence par défaut.
CREATE TABLE categorie_taxes (
  categorie_id      BIGINT UNSIGNED NOT NULL,
  taxe_id           BIGINT UNSIGNED NOT NULL,
  frequence_defaut  ENUM('journaliere','hebdomadaire','mensuelle','trimestrielle','annuelle') NOT NULL,
  PRIMARY KEY (categorie_id, taxe_id),
  CONSTRAINT fk_categorie_taxes_categorie FOREIGN KEY (categorie_id) REFERENCES categories_etablissement(id) ON DELETE CASCADE,
  CONSTRAINT fk_categorie_taxes_taxe      FOREIGN KEY (taxe_id)      REFERENCES taxes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Activités (ex. « Boutique de pagnes ») : donnent leur nom à l'établissement.
CREATE TABLE activites (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  categorie_id  BIGINT UNSIGNED NOT NULL,
  code          VARCHAR(120) NOT NULL UNIQUE,          -- ex. boutique.boutique-de-pagnes
  libelle       VARCHAR(150) NOT NULL,
  actif         TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    TIMESTAMP NULL,
  updated_at    TIMESTAMP NULL,
  CONSTRAINT fk_activites_categorie FOREIGN KEY (categorie_id) REFERENCES categories_etablissement(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- 2. UTILISATEURS : contribuables, agents, administrateurs
-- -----------------------------------------------------------------------------

CREATE TABLE contribuables (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id       BIGINT UNSIGNED NOT NULL,
  code             VARCHAR(20)  NOT NULL UNIQUE,         -- ex. CTB-0001
  nom              VARCHAR(100) NOT NULL,
  prenoms          VARCHAR(150) NOT NULL,
  telephone        VARCHAR(15)  NOT NULL UNIQUE,         -- normalisé sur 10 chiffres
  telephone_verifie_at TIMESTAMP NULL,                   -- confirmé par SMS à l'inscription
  cni              VARCHAR(30)  NULL,
  langue           VARCHAR(30)  NOT NULL DEFAULT 'Français',
  notif_push       TINYINT(1)   NOT NULL DEFAULT 1,
  notif_sms        TINYINT(1)   NOT NULL DEFAULT 1,
  fcm_token        VARCHAR(255) NULL,
  actif            TINYINT(1)   NOT NULL DEFAULT 1,
  derniere_connexion_at TIMESTAMP NULL,
  created_at       TIMESTAMP NULL,
  updated_at       TIMESTAMP NULL,
  deleted_at       TIMESTAMP NULL,
  CONSTRAINT fk_contribuables_commune FOREIGN KEY (commune_id) REFERENCES communes(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Codes de connexion envoyés par SMS (OTP).
CREATE TABLE otp_codes (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  telephone   VARCHAR(15)  NOT NULL,
  code_hash   VARCHAR(255) NOT NULL,
  objet       ENUM('connexion','inscription','changement_telephone') NOT NULL DEFAULT 'connexion',
  tentatives  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  expire_at   TIMESTAMP NOT NULL,
  utilise_at  TIMESTAMP NULL,
  ip          VARCHAR(45) NULL,
  created_at  TIMESTAMP NULL,
  updated_at  TIMESTAMP NULL,
  KEY idx_otp_telephone (telephone, expire_at)
) ENGINE=InnoDB;

CREATE TABLE agents (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id          BIGINT UNSIGNED NOT NULL,
  matricule           VARCHAR(20)  NOT NULL UNIQUE,     -- ex. AGT-0012
  nom                 VARCHAR(150) NOT NULL,
  telephone           VARCHAR(15)  NOT NULL,
  telephone_verifie_at TIMESTAMP NULL,                    -- confirmé par SMS à la première connexion
  pin_hash            VARCHAR(255) NOT NULL,
  fonction            VARCHAR(150) NOT NULL,
  objectif_controles  SMALLINT UNSIGNED NOT NULL DEFAULT 25,   -- par jour
  objectif_montant    INT UNSIGNED NOT NULL DEFAULT 60000,     -- FCFA par jour
  plaques_restantes   SMALLINT UNSIGNED NOT NULL DEFAULT 40,
  autorise_especes    TINYINT(1) NOT NULL DEFAULT 1,
  plafond_especes     INT UNSIGNED NOT NULL DEFAULT 150000,    -- FCFA par jour
  actif               TINYINT(1) NOT NULL DEFAULT 1,
  device_id           VARCHAR(100) NULL,                       -- téléphone autorisé
  derniere_connexion_at TIMESTAMP NULL,
  created_at          TIMESTAMP NULL,
  updated_at          TIMESTAMP NULL,
  deleted_at          TIMESTAMP NULL,
  CONSTRAINT fk_agents_commune FOREIGN KEY (commune_id) REFERENCES communes(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Secteur de l'agent : quartiers qui lui sont affectés.
CREATE TABLE agent_quartier (
  agent_id     BIGINT UNSIGNED NOT NULL,
  quartier_id  BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (agent_id, quartier_id),
  CONSTRAINT fk_agent_quartier_agent    FOREIGN KEY (agent_id)    REFERENCES agents(id) ON DELETE CASCADE,
  CONSTRAINT fk_agent_quartier_quartier FOREIGN KEY (quartier_id) REFERENCES quartiers(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Comptes du bureau de la mairie.
CREATE TABLE administrateurs (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id     BIGINT UNSIGNED NOT NULL,
  identifiant    VARCHAR(30)  NOT NULL UNIQUE,          -- ex. ADM-001
  nom            VARCHAR(150) NOT NULL,
  fonction       VARCHAR(150) NOT NULL,
  telephone      VARCHAR(15)  NULL,
  telephone_verifie_at TIMESTAMP NULL,
  email          VARCHAR(150) NULL UNIQUE,
  password       VARCHAR(255) NOT NULL,                 -- hash bcrypt du code / mot de passe
  role           ENUM('super_admin','recouvrement','receveur','superviseur','lecture') NOT NULL DEFAULT 'recouvrement',
  actif          TINYINT(1)   NOT NULL DEFAULT 1,
  derniere_connexion_at TIMESTAMP NULL,
  created_at     TIMESTAMP NULL,
  updated_at     TIMESTAMP NULL,
  deleted_at     TIMESTAMP NULL,
  CONSTRAINT fk_administrateurs_commune FOREIGN KEY (commune_id) REFERENCES communes(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Jetons d'API Laravel Sanctum (polymorphe : contribuable, agent, administrateur).
CREATE TABLE personal_access_tokens (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tokenable_type  VARCHAR(255) NOT NULL,
  tokenable_id    BIGINT UNSIGNED NOT NULL,
  name            TEXT NOT NULL,
  token           VARCHAR(64) NOT NULL UNIQUE,
  abilities       TEXT NULL,
  last_used_at    TIMESTAMP NULL,
  expires_at      TIMESTAMP NULL,
  created_at      TIMESTAMP NULL,
  updated_at      TIMESTAMP NULL,
  KEY idx_pat_tokenable (tokenable_type, tokenable_id),
  KEY idx_pat_expires (expires_at)
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- 3. ÉTABLISSEMENTS ET ASSUJETTISSEMENTS
-- -----------------------------------------------------------------------------

CREATE TABLE etablissements (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id            BIGINT UNSIGNED NOT NULL,
  code                  VARCHAR(30)  NOT NULL UNIQUE,   -- code de la plaque QR : ETB-KRG-01001
  activite_id           BIGINT UNSIGNED NOT NULL,       -- le nom affiché = libellé de l'activité
  quartier_id           BIGINT UNSIGNED NOT NULL,
  marche_id             BIGINT UNSIGNED NULL,
  emplacement           VARCHAR(255) NULL,              -- ex. Allée B – Étal n° 27
  lat                   DECIMAL(10,7) NOT NULL,
  lng                   DECIMAL(10,7) NOT NULL,
  precision_gps         DECIMAL(6,2)  NOT NULL DEFAULT 6,
  superficie            DECIMAL(8,2)  NOT NULL DEFAULT 4,   -- m²
  photo_facade          VARCHAR(255) NULL,
  contribuable_id       BIGINT UNSIGNED NULL,           -- null tant que non rattaché
  proprietaire_nom      VARCHAR(150) NOT NULL,
  proprietaire_tel      VARCHAR(15)  NOT NULL,
  origine               ENUM('recensement_agent','declaration_contribuable','import') NOT NULL DEFAULT 'recensement_agent',
  valide                TINYINT(1) NOT NULL DEFAULT 1,  -- 0 = en attente de validation
  valide_par_type       VARCHAR(30) NULL,               -- agent | administrateur
  valide_par_id         BIGINT UNSIGNED NULL,
  valide_at             TIMESTAMP NULL,
  motif_rejet           VARCHAR(255) NULL,
  ferme                 TINYINT(1) NOT NULL DEFAULT 0,
  ferme_depuis          DATE NULL,
  date_recensement      DATETIME NOT NULL,
  recense_par_agent_id  BIGINT UNSIGNED NULL,
  created_at            TIMESTAMP NULL,
  updated_at            TIMESTAMP NULL,
  deleted_at            TIMESTAMP NULL,
  KEY idx_etab_quartier (quartier_id, valide, ferme),
  KEY idx_etab_proprietaire_tel (proprietaire_tel),
  CONSTRAINT fk_etab_commune     FOREIGN KEY (commune_id)           REFERENCES communes(id) ON DELETE RESTRICT,
  CONSTRAINT fk_etab_activite    FOREIGN KEY (activite_id)          REFERENCES activites(id) ON DELETE RESTRICT,
  CONSTRAINT fk_etab_quartier    FOREIGN KEY (quartier_id)          REFERENCES quartiers(id) ON DELETE RESTRICT,
  CONSTRAINT fk_etab_marche      FOREIGN KEY (marche_id)            REFERENCES marches(id) ON DELETE SET NULL,
  CONSTRAINT fk_etab_contribuable FOREIGN KEY (contribuable_id)     REFERENCES contribuables(id) ON DELETE SET NULL,
  CONSTRAINT fk_etab_agent       FOREIGN KEY (recense_par_agent_id) REFERENCES agents(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Une taxe appliquée à un établissement, avec la fréquence choisie.
CREATE TABLE assujettissements (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  etablissement_id        BIGINT UNSIGNED NOT NULL,
  taxe_id                 BIGINT UNSIGNED NOT NULL,
  frequence               ENUM('journaliere','hebdomadaire','mensuelle','trimestrielle','annuelle') NOT NULL,
  date_debut              DATE NOT NULL,
  exonere                 TINYINT(1) NOT NULL DEFAULT 0,
  motif_exoneration       VARCHAR(255) NULL,
  frequence_a_venir       ENUM('journaliere','hebdomadaire','mensuelle','trimestrielle','annuelle') NULL,
  date_effet_changement   DATE NULL,
  actif                   TINYINT(1) NOT NULL DEFAULT 1,
  created_at              TIMESTAMP NULL,
  updated_at              TIMESTAMP NULL,
  UNIQUE KEY uq_assuj_etab_taxe (etablissement_id, taxe_id),
  CONSTRAINT fk_assuj_etab FOREIGN KEY (etablissement_id) REFERENCES etablissements(id) ON DELETE CASCADE,
  CONSTRAINT fk_assuj_taxe FOREIGN KEY (taxe_id)          REFERENCES taxes(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Historique des changements de fréquence (effectifs au début de la période suivante).
CREATE TABLE changements_frequence (
  id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  assujettissement_id  BIGINT UNSIGNED NOT NULL,
  ancienne_frequence   ENUM('journaliere','hebdomadaire','mensuelle','trimestrielle','annuelle') NOT NULL,
  nouvelle_frequence   ENUM('journaliere','hebdomadaire','mensuelle','trimestrielle','annuelle') NOT NULL,
  date_effet           DATE NOT NULL,
  statut               ENUM('programme','applique','annule') NOT NULL DEFAULT 'programme',
  demande_par_type     VARCHAR(30) NULL,
  demande_par_id       BIGINT UNSIGNED NULL,
  created_at           TIMESTAMP NULL,
  updated_at           TIMESTAMP NULL,
  CONSTRAINT fk_chgfreq_assuj FOREIGN KEY (assujettissement_id) REFERENCES assujettissements(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- 4. TOURNÉES DES AGENTS (suivi GPS)
-- -----------------------------------------------------------------------------

CREATE TABLE services_agent (
  id                     BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid                   CHAR(36) NOT NULL UNIQUE,      -- généré par le téléphone (hors connexion)
  agent_id               BIGINT UNSIGNED NOT NULL,
  debut                  DATETIME NOT NULL,
  fin                    DATETIME NULL,                 -- null = en cours
  source                 ENUM('GPS','Simulation') NOT NULL DEFAULT 'GPS',
  distance_m             DECIMAL(10,1) NOT NULL DEFAULT 0,
  nb_points              INT UNSIGNED NOT NULL DEFAULT 0,
  nb_points_hors_commune INT UNSIGNED NOT NULL DEFAULT 0,
  dernier_lat            DECIMAL(10,7) NULL,
  dernier_lng            DECIMAL(10,7) NULL,
  dernier_point_at       DATETIME NULL,
  motif_fin              ENUM('arret','deconnexion','automatique') NULL,
  created_at             TIMESTAMP NULL,
  updated_at             TIMESTAMP NULL,
  KEY idx_services_agent (agent_id, debut),
  CONSTRAINT fk_services_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE points_trace (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  service_agent_id   BIGINT UNSIGNED NOT NULL,
  lat                DECIMAL(10,7) NOT NULL,
  lng                DECIMAL(10,7) NOT NULL,
  precision_m        DECIMAL(6,2)  NOT NULL,
  dans_commune       TINYINT(1)    NOT NULL DEFAULT 1,
  enregistre_at      DATETIME(3)   NOT NULL,
  created_at         TIMESTAMP NULL,
  UNIQUE KEY uq_point_service_date (service_agent_id, enregistre_at),
  CONSTRAINT fk_points_service FOREIGN KEY (service_agent_id) REFERENCES services_agent(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- 5. PAIEMENTS, REÇUS, CAISSE
-- -----------------------------------------------------------------------------

-- Clôture de caisse journalière d'un agent.
CREATE TABLE clotures_caisse (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agent_id            BIGINT UNSIGNED NOT NULL,
  date_journee        DATE NOT NULL,
  cloture_at          DATETIME NOT NULL,
  total_especes       INT UNSIGNED NOT NULL DEFAULT 0,
  total_mobile_money  INT UNSIGNED NOT NULL DEFAULT 0,
  nb_recus            INT UNSIGNED NOT NULL DEFAULT 0,
  statut_versement    ENUM('a_verser','verse','ecart') NOT NULL DEFAULT 'a_verser',
  montant_verse       INT UNSIGNED NULL,
  verse_at            DATETIME NULL,
  recu_par_admin_id   BIGINT UNSIGNED NULL,
  observation         VARCHAR(255) NULL,
  created_at          TIMESTAMP NULL,
  updated_at          TIMESTAMP NULL,
  UNIQUE KEY uq_cloture_agent_jour (agent_id, date_journee),
  CONSTRAINT fk_cloture_agent FOREIGN KEY (agent_id)          REFERENCES agents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cloture_admin FOREIGN KEY (recu_par_admin_id) REFERENCES administrateurs(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE paiements (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid                  CHAR(36)    NOT NULL UNIQUE,    -- clé d'idempotence (envoyée par l'app)
  commune_id            BIGINT UNSIGNED NOT NULL,
  numero_recu           VARCHAR(30) NULL UNIQUE,        -- KRG-2026-004821, attribué à la confirmation
  reference_operateur   VARCHAR(60) NULL,               -- ex. WV8K2M...
  etablissement_id      BIGINT UNSIGNED NOT NULL,
  contribuable_id       BIGINT UNSIGNED NULL,
  agent_id              BIGINT UNSIGNED NULL,           -- encaissement assisté / espèces
  service_agent_id      BIGINT UNSIGNED NULL,
  cloture_caisse_id     BIGINT UNSIGNED NULL,
  operateur             ENUM('wave','orange_money','mtn_momo','moov_money','especes') NOT NULL,
  canal                 ENUM('Application','Agent','USSD','WhatsApp') NOT NULL DEFAULT 'Application',
  statut                ENUM('en_attente','confirme','echoue','annule','rembourse') NOT NULL DEFAULT 'en_attente',
  telephone_payeur      VARCHAR(15) NOT NULL,
  montant_taxes         INT UNSIGNED NOT NULL DEFAULT 0,
  penalites             INT UNSIGNED NOT NULL DEFAULT 0,
  frais                 INT UNSIGNED NOT NULL DEFAULT 0,
  total                 INT UNSIGNED NOT NULL DEFAULT 0,
  date_paiement         DATETIME NOT NULL,              -- heure de l'encaissement (côté téléphone si hors ligne)
  confirme_at           DATETIME NULL,
  synchronise           TINYINT(1) NOT NULL DEFAULT 1,  -- 0 = saisi hors connexion
  synchronise_at        DATETIME NULL,
  motif_echec           VARCHAR(255) NULL,
  lat                   DECIMAL(10,7) NULL,
  lng                   DECIMAL(10,7) NULL,
  donnees_operateur     JSON NULL,                      -- réponse brute de l'opérateur / agrégateur
  created_at            TIMESTAMP NULL,
  updated_at            TIMESTAMP NULL,
  KEY idx_paiements_etab (etablissement_id, date_paiement),
  KEY idx_paiements_contribuable (contribuable_id, date_paiement),
  KEY idx_paiements_agent (agent_id, date_paiement),
  KEY idx_paiements_statut (statut, date_paiement),
  KEY idx_paiements_ref_op (operateur, reference_operateur),
  CONSTRAINT fk_paiements_commune     FOREIGN KEY (commune_id)        REFERENCES communes(id) ON DELETE RESTRICT,
  CONSTRAINT fk_paiements_etab        FOREIGN KEY (etablissement_id)  REFERENCES etablissements(id) ON DELETE RESTRICT,
  CONSTRAINT fk_paiements_contribuable FOREIGN KEY (contribuable_id)  REFERENCES contribuables(id) ON DELETE SET NULL,
  CONSTRAINT fk_paiements_agent       FOREIGN KEY (agent_id)          REFERENCES agents(id) ON DELETE SET NULL,
  CONSTRAINT fk_paiements_service     FOREIGN KEY (service_agent_id)  REFERENCES services_agent(id) ON DELETE SET NULL,
  CONSTRAINT fk_paiements_cloture     FOREIGN KEY (cloture_caisse_id) REFERENCES clotures_caisse(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Détail d'un paiement : une ligne par taxe.
CREATE TABLE paiement_lignes (
  id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  paiement_id          BIGINT UNSIGNED NOT NULL,
  assujettissement_id  BIGINT UNSIGNED NOT NULL,
  taxe_id              BIGINT UNSIGNED NOT NULL,
  frequence            ENUM('journaliere','hebdomadaire','mensuelle','trimestrielle','annuelle') NOT NULL,
  nb_periodes          SMALLINT UNSIGNED NOT NULL,
  periodes             JSON NULL,                       -- [{cle, penalite}] figées à l'initiation
  montant_periode      INT UNSIGNED NOT NULL,
  montant              INT UNSIGNED NOT NULL,
  penalite             INT UNSIGNED NOT NULL DEFAULT 0,
  created_at           TIMESTAMP NULL,
  updated_at           TIMESTAMP NULL,
  CONSTRAINT fk_lignes_paiement FOREIGN KEY (paiement_id)         REFERENCES paiements(id) ON DELETE CASCADE,
  CONSTRAINT fk_lignes_assuj    FOREIGN KEY (assujettissement_id) REFERENCES assujettissements(id) ON DELETE RESTRICT,
  CONSTRAINT fk_lignes_taxe     FOREIGN KEY (taxe_id)             REFERENCES taxes(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Périodes payées : une ligne par période (J:2026-11-25, S:2026-11-23, M:2026-11, T:2026-4, A:2026).
-- L'unicité (assujettissement, période) interdit de payer deux fois la même période.
CREATE TABLE periodes_payees (
  id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  assujettissement_id  BIGINT UNSIGNED NOT NULL,
  paiement_ligne_id    BIGINT UNSIGNED NULL,           -- null si régularisation manuelle
  cle_periode          VARCHAR(15) NOT NULL,
  date_debut           DATE NOT NULL,
  date_fin             DATE NOT NULL,
  montant              INT UNSIGNED NOT NULL,
  penalite             INT UNSIGNED NOT NULL DEFAULT 0,
  created_at           TIMESTAMP NULL,
  updated_at           TIMESTAMP NULL,
  UNIQUE KEY uq_periode_assuj (assujettissement_id, cle_periode),
  KEY idx_periode_dates (date_debut, date_fin),
  CONSTRAINT fk_periodes_assuj FOREIGN KEY (assujettissement_id) REFERENCES assujettissements(id) ON DELETE CASCADE,
  CONSTRAINT fk_periodes_ligne FOREIGN KEY (paiement_ligne_id)   REFERENCES paiement_lignes(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Notifications reçues des opérateurs mobile money (webhooks), pour audit et rejeu.
CREATE TABLE webhooks_operateur (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  operateur          ENUM('wave','orange_money','mtn_momo','moov_money','agregateur') NOT NULL,
  reference          VARCHAR(100) NULL,
  paiement_id        BIGINT UNSIGNED NULL,
  evenement          VARCHAR(60) NULL,
  payload            JSON NOT NULL,
  signature_valide   TINYINT(1) NOT NULL DEFAULT 0,
  traite             TINYINT(1) NOT NULL DEFAULT 0,
  erreur             VARCHAR(255) NULL,
  recu_at            DATETIME NOT NULL,
  created_at         TIMESTAMP NULL,
  updated_at         TIMESTAMP NULL,
  KEY idx_webhooks_ref (operateur, reference),
  CONSTRAINT fk_webhooks_paiement FOREIGN KEY (paiement_id) REFERENCES paiements(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Compteurs pour les numéros séquentiels (reçus, plaques, réclamations…), par commune et par année.
CREATE TABLE sequences (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id  BIGINT UNSIGNED NOT NULL,
  type        VARCHAR(30) NOT NULL,                    -- recu | plaque | reclamation | attestation | signalement | contribuable
  annee       SMALLINT UNSIGNED NOT NULL DEFAULT 0,    -- 0 = sans remise à zéro annuelle
  valeur      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at  TIMESTAMP NULL,
  UNIQUE KEY uq_sequences (commune_id, type, annee),
  CONSTRAINT fk_sequences_commune FOREIGN KEY (commune_id) REFERENCES communes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- 6. CONTRÔLES, RÉCLAMATIONS, SIGNALEMENTS, ATTESTATIONS
-- -----------------------------------------------------------------------------

-- Contrôle d'un établissement par un agent (scan de plaque) ou constat d'infraction.
CREATE TABLE controles (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid              CHAR(36) NOT NULL UNIQUE,
  agent_id          BIGINT UNSIGNED NOT NULL,
  etablissement_id  BIGINT UNSIGNED NOT NULL,
  service_agent_id  BIGINT UNSIGNED NULL,
  date_controle     DATETIME NOT NULL,
  resultat          VARCHAR(60) NOT NULL,              -- À jour, À payer, En retard, Contrôlé, Constat…
  type_constat      ENUM('Non-paiement','Occupation non déclarée','Superficie supérieure à la déclaration',
                         'Refus de présenter le reçu','Établissement fermé','Autre infraction') NULL,
  montant_du        INT UNSIGNED NOT NULL DEFAULT 0,
  commentaire       TEXT NULL,
  mise_en_demeure   TINYINT(1) NOT NULL DEFAULT 0,
  echeance_demeure  DATE NULL,                          -- + 8 jours
  photo             VARCHAR(255) NULL,
  lat               DECIMAL(10,7) NULL,
  lng               DECIMAL(10,7) NULL,
  synchronise       TINYINT(1) NOT NULL DEFAULT 1,
  created_at        TIMESTAMP NULL,
  updated_at        TIMESTAMP NULL,
  KEY idx_controles_agent (agent_id, date_controle),
  KEY idx_controles_etab (etablissement_id, date_controle),
  CONSTRAINT fk_controles_agent   FOREIGN KEY (agent_id)         REFERENCES agents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_controles_etab    FOREIGN KEY (etablissement_id) REFERENCES etablissements(id) ON DELETE CASCADE,
  CONSTRAINT fk_controles_service FOREIGN KEY (service_agent_id) REFERENCES services_agent(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE reclamations (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  numero             VARCHAR(30) NOT NULL UNIQUE,       -- REC-2026-00088
  contribuable_id    BIGINT UNSIGNED NOT NULL,
  etablissement_id   BIGINT UNSIGNED NULL,
  paiement_id        BIGINT UNSIGNED NULL,
  type               ENUM('Montant contesté','Paiement débité mais non reçu','Demande d’exonération',
                          'Fermeture temporaire','Erreur sur mon établissement','Autre') NOT NULL,
  description        TEXT NOT NULL,
  piece_jointe       VARCHAR(255) NULL,
  statut             ENUM('En cours','Traitée','Rejetée') NOT NULL DEFAULT 'En cours',
  reponse            TEXT NULL,
  traite_par_admin_id BIGINT UNSIGNED NULL,
  traite_at          DATETIME NULL,
  created_at         TIMESTAMP NULL,
  updated_at         TIMESTAMP NULL,
  KEY idx_reclamations_statut (statut, created_at),
  CONSTRAINT fk_reclam_contribuable FOREIGN KEY (contribuable_id)    REFERENCES contribuables(id) ON DELETE CASCADE,
  CONSTRAINT fk_reclam_etab         FOREIGN KEY (etablissement_id)   REFERENCES etablissements(id) ON DELETE SET NULL,
  CONSTRAINT fk_reclam_paiement     FOREIGN KEY (paiement_id)        REFERENCES paiements(id) ON DELETE SET NULL,
  CONSTRAINT fk_reclam_admin        FOREIGN KEY (traite_par_admin_id) REFERENCES administrateurs(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Signalement d'abus (agent qui exige des espèces, faux ticket…).
CREATE TABLE signalements (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference           VARCHAR(30) NOT NULL UNIQUE,      -- SIG-xxxxxx
  contribuable_id     BIGINT UNSIGNED NULL,
  agent_id            BIGINT UNSIGNED NULL,             -- agent mis en cause, si identifié
  matricule_saisi     VARCHAR(30) NULL,
  type                ENUM('Agent qui exige des espèces','Ticket non officiel','Montant supérieur au tarif',
                           'Comportement inapproprié','Autre') NOT NULL,
  description         TEXT NOT NULL,
  statut              ENUM('Nouveau','En enquête','Clos') NOT NULL DEFAULT 'Nouveau',
  suite_donnee        TEXT NULL,
  traite_par_admin_id BIGINT UNSIGNED NULL,
  created_at          TIMESTAMP NULL,
  updated_at          TIMESTAMP NULL,
  CONSTRAINT fk_signal_contribuable FOREIGN KEY (contribuable_id)     REFERENCES contribuables(id) ON DELETE SET NULL,
  CONSTRAINT fk_signal_agent        FOREIGN KEY (agent_id)            REFERENCES agents(id) ON DELETE SET NULL,
  CONSTRAINT fk_signal_admin        FOREIGN KEY (traite_par_admin_id) REFERENCES administrateurs(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Attestation de régularité fiscale communale (QR vérifiable).
CREATE TABLE attestations (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  numero             VARCHAR(40) NOT NULL UNIQUE,       -- ATT-2026-0001-1206
  contribuable_id    BIGINT UNSIGNED NOT NULL,
  date_emission      DATETIME NOT NULL,
  valable_jusqu_au   DATE NOT NULL,                     -- fin du mois en cours
  code_verification  VARCHAR(64) NOT NULL UNIQUE,       -- contenu signé du QR
  etablissements     JSON NOT NULL,                     -- instantané : [{code, nom, quartier}]
  fichier_pdf        VARCHAR(255) NULL,
  revoquee           TINYINT(1) NOT NULL DEFAULT 0,
  created_at         TIMESTAMP NULL,
  updated_at         TIMESTAMP NULL,
  CONSTRAINT fk_attest_contribuable FOREIGN KEY (contribuable_id) REFERENCES contribuables(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- 7. COMMUNICATION ET TRANSPARENCE
-- -----------------------------------------------------------------------------

CREATE TABLE notifications_contribuables (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  contribuable_id  BIGINT UNSIGNED NULL,               -- null = diffusion à tous
  type             ENUM('bienvenue','paiement_confirme','echeance','retard','mise_en_demeure',
                        'reclamation','projet','information') NOT NULL DEFAULT 'information',
  titre            VARCHAR(150) NOT NULL,
  message          TEXT NOT NULL,
  icone            VARCHAR(60) NULL,
  couleur          VARCHAR(20) NULL,
  donnees          JSON NULL,                          -- ex. {paiement_id, etablissement_id}
  lu_at            DATETIME NULL,
  envoye_push_at   DATETIME NULL,
  envoye_sms_at    DATETIME NULL,
  created_at       TIMESTAMP NULL,
  updated_at       TIMESTAMP NULL,
  KEY idx_notif_contribuable (contribuable_id, lu_at),
  CONSTRAINT fk_notif_contribuable FOREIGN KEY (contribuable_id) REFERENCES contribuables(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Journal des SMS envoyés (OTP, reçus, rappels, information du propriétaire).
CREATE TABLE sms_envoyes (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  telephone    VARCHAR(15) NOT NULL,
  objet        VARCHAR(40) NOT NULL,                   -- otp | recu | rappel | recensement | mise_en_demeure
  message      TEXT NOT NULL,
  statut       ENUM('en_file','envoye','echoue') NOT NULL DEFAULT 'en_file',
  fournisseur_ref VARCHAR(100) NULL,
  erreur       VARCHAR(255) NULL,
  created_at   TIMESTAMP NULL,
  updated_at   TIMESTAMP NULL,
  KEY idx_sms_tel (telephone, created_at)
) ENGINE=InnoDB;

CREATE TABLE projets_communaux (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commune_id   BIGINT UNSIGNED NOT NULL,
  quartier_id  BIGINT UNSIGNED NULL,
  titre        VARCHAR(200) NOT NULL,
  description  TEXT NULL,
  lat          DECIMAL(10,7) NULL,
  lng          DECIMAL(10,7) NULL,
  budget       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  avancement   DECIMAL(5,4) NOT NULL DEFAULT 0,        -- 0 à 1
  part_taxes   DECIMAL(5,4) NOT NULL DEFAULT 0,        -- part financée par les recettes propres (0 à 1)
  statut       ENUM('Démarrage','En cours','Terminé','Suspendu') NOT NULL DEFAULT 'Démarrage',
  icone        VARCHAR(60) NULL,
  photo        VARCHAR(255) NULL,
  date_debut   DATE NULL,
  date_fin_prevue DATE NULL,
  publie       TINYINT(1) NOT NULL DEFAULT 1,
  created_at   TIMESTAMP NULL,
  updated_at   TIMESTAMP NULL,
  CONSTRAINT fk_projets_commune  FOREIGN KEY (commune_id)  REFERENCES communes(id) ON DELETE CASCADE,
  CONSTRAINT fk_projets_quartier FOREIGN KEY (quartier_id) REFERENCES quartiers(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- 8. TRAÇABILITÉ
-- -----------------------------------------------------------------------------

CREATE TABLE journal_audit (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  acteur_type  VARCHAR(30) NULL,                       -- contribuable | agent | administrateur | systeme
  acteur_id    BIGINT UNSIGNED NULL,
  action       VARCHAR(80) NOT NULL,                   -- ex. paiement.confirme, etablissement.valide
  cible_type   VARCHAR(60) NULL,
  cible_id     BIGINT UNSIGNED NULL,
  avant        JSON NULL,
  apres        JSON NULL,
  ip           VARCHAR(45) NULL,
  user_agent   VARCHAR(255) NULL,
  created_at   TIMESTAMP NULL,
  KEY idx_audit_cible (cible_type, cible_id),
  KEY idx_audit_acteur (acteur_type, acteur_id, created_at)
) ENGINE=InnoDB;

SET FOREIGN_KEY_CHECKS = 1;

-- =============================================================================
-- 9. DONNÉES DE DÉPART (commune de Korhogo + comptes de test)
--    Les codes PIN / mots de passe ci-dessous valent « 1234 » (hash bcrypt).
--    À CHANGER avant la mise en production.
-- =============================================================================

INSERT INTO communes (id, code, nom, region, maire, receveur, prefixe_recu, prefixe_code, contour, source_contour, created_at, updated_at)
VALUES (1, 'KRG', 'Korhogo', 'Poro', 'À renseigner', 'À renseigner', 'KRG', 'KRG', JSON_ARRAY(),
        'OpenStreetMap, relation 19449281 (décret n° 80-1078)', NOW(), NOW());

INSERT INTO sequences (commune_id, type, annee, valeur, updated_at) VALUES
  (1, 'recu',        YEAR(CURDATE()), 0, NOW()),
  (1, 'plaque',      0, 3000, NOW()),
  (1, 'reclamation', YEAR(CURDATE()), 0, NOW()),
  (1, 'contribuable',0, 0, NOW());

-- Hash bcrypt de « 1234 ».
SET @hash1234 = '$2y$12$sgGupiWownsIOS03CDB/E.Fs967E2yX38hg/GcZEmHmqfj0jJhEwa';

INSERT INTO administrateurs (commune_id, identifiant, nom, fonction, password, role, created_at, updated_at)
VALUES (1, 'ADM-001', 'Traoré Adama', 'Responsable du recouvrement – Mairie de Korhogo', @hash1234, 'super_admin', NOW(), NOW());

INSERT INTO agents (commune_id, matricule, nom, telephone, pin_hash, fonction, created_at, updated_at) VALUES
  (1, 'AGT-0012', 'Koné Ibrahim',       '0505121212', @hash1234, 'Agent collecteur – Secteur Nord', NOW(), NOW()),
  (1, 'AGT-0027', 'Silué Nanga Mariam', '0101272727', @hash1234, 'Agent collecteur – Secteur Sud',  NOW(), NOW());

INSERT INTO contribuables (commune_id, code, nom, prenoms, telephone, telephone_verifie_at, cni, created_at, updated_at)
VALUES (1, 'CTB-0001', 'Coulibaly', 'Awa', '0707070707', NOW(), 'CI002458791', NOW(), NOW());

-- Les quartiers, marchés, taxes, catégories et activités se chargent depuis
-- assets/config/mairie.json de l'application (seeder Laravel recommandé).
