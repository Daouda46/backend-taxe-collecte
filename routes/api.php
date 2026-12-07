<?php

use App\Http\Controllers\Api\V1\Admin;
use App\Http\Controllers\Api\V1\Agent\EtablissementController as AgentEtablissementController;
use App\Http\Controllers\Api\V1\Auth\AgentAuthController;
use App\Http\Controllers\Api\V1\Auth\ConfirmationController;
use App\Http\Controllers\Api\V1\Auth\ContribuableAuthController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\ConfigController;
use App\Http\Controllers\Api\V1\Contribuable\EtablissementController as ContribuableEtablissementController;
use App\Http\Controllers\Api\V1\Contribuable\FrequenceController;
use App\Http\Controllers\Api\V1\DevisController;
use App\Http\Controllers\Api\V1\Paiements\PaiementController;
use App\Http\Controllers\Api\V1\Paiements\RecuController;
use App\Http\Controllers\Api\V1\Paiements\SimulationController;
use App\Http\Controllers\Api\V1\Paiements\WebhookController;
use Illuminate\Support\Facades\Route;

/*
| API v1 — application mobile de collecte des taxes.
| Toutes les routes sont préfixées par /api/v1.
| Authentification : en-tête « Authorization: Bearer <jeton> ».
| Un jeton expire après 24 h sans activité (réponse 401, code « session_expiree ») :
| l'application envoie alors l'ancien jeton à /auth/reprise/otp puis /auth/reprise/verifier.
*/

Route::prefix('v1')->group(function () {

    // ----- Public -----
    Route::get('config', ConfigController::class);
    Route::get('recus/verifier/{numero}', [RecuController::class, 'verifier'])->middleware('throttle:60,1');

    // Notifications des opérateurs mobile money (wave, mtn_momo, orange_money, moov_money).
    // MTN envoie son rappel en PUT ou POST selon les versions.
    Route::match(['post', 'put'], 'webhooks/{operateur}', WebhookController::class)->middleware('throttle:240,1');

    // Développement : simuler la réponse de l'opérateur.
    if (! app()->isProduction()) {
        Route::post('dev/paiements/{uuid}/simuler', SimulationController::class);
    }

    Route::prefix('auth')->middleware('throttle:30,1')->group(function () {
        Route::post('contribuable/otp', [ContribuableAuthController::class, 'demanderCode']);
        Route::post('contribuable/verifier', [ContribuableAuthController::class, 'verifier']);
        Route::post('contribuable/inscription', [ContribuableAuthController::class, 'inscrire']);
        Route::post('agent/login', [AgentAuthController::class, 'agent']);
        Route::post('admin/login', [AgentAuthController::class, 'admin']);

        // Activation d'un compte agent / bureau à la première connexion (code SMS).
        Route::post('activation/verifier', [ConfirmationController::class, 'activationVerifier']);
        Route::post('activation/renvoyer', [ConfirmationController::class, 'activationRenvoyer']);

        // Reprise après 24 h d'inactivité, tous profils (code SMS).
        Route::post('reprise/otp', [ConfirmationController::class, 'repriseCode']);
        Route::post('reprise/verifier', [ConfirmationController::class, 'repriseVerifier']);
    });

    // ----- Connecté (tous profils) -----
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('auth/me', [SessionController::class, 'moi']);
        Route::post('auth/logout', [SessionController::class, 'deconnecter']);

        Route::get('paiements/{uuid}', [PaiementController::class, 'show'])->middleware('profil:contribuable|agent');
        Route::get('recus/{numero}', [RecuController::class, 'show'])->middleware('profil:contribuable|agent|admin');

        // ----- Contribuable -----
        Route::prefix('contribuable')->middleware('profil:contribuable')->group(function () {
            Route::get('tableau-de-bord', [ContribuableEtablissementController::class, 'tableauDeBord']);
            Route::get('etablissements', [ContribuableEtablissementController::class, 'index']);
            Route::get('etablissements/{id}', [ContribuableEtablissementController::class, 'show'])->whereNumber('id');
            Route::patch('assujettissements/{id}/frequence', FrequenceController::class)->whereNumber('id');
            Route::post('devis', DevisController::class);
            Route::post('paiements', [PaiementController::class, 'store']);
            Route::get('paiements', [PaiementController::class, 'historique']);
        });

        // ----- Agent -----
        Route::prefix('agent')->middleware('profil:agent')->group(function () {
            Route::get('etablissements', [AgentEtablissementController::class, 'index']);
            Route::get('etablissements/code/{code}', [AgentEtablissementController::class, 'parCode']);
            Route::get('etablissements/{id}', [AgentEtablissementController::class, 'show'])->whereNumber('id');
            Route::post('devis', DevisController::class);
            Route::post('paiements', [PaiementController::class, 'store']);
        });
        // ----- Bureau de la mairie (site d'administration) -----
        // Lecture : tous les rôles du bureau. Écriture : selon le rôle (voir Administrateur::PERMISSIONS).
        Route::prefix('admin')->middleware('profil:admin')->group(function () {
            Route::get('tableau-de-bord', Admin\TableauDeBordController::class);
            Route::get('carte', [Admin\CarteController::class, 'index']);
            Route::get('referentiels', [Admin\ParametrageController::class, 'referentiels']);
            Route::patch('profil', [Admin\AdministrateurController::class, 'profil']);

            // Établissements
            Route::get('etablissements', [Admin\EtablissementController::class, 'index']);
            Route::get('etablissements/en-validation', [Admin\EtablissementController::class, 'enValidation']);
            Route::get('etablissements/{id}', [Admin\EtablissementController::class, 'show'])->whereNumber('id');
            Route::middleware('profil:admin,recouvrement')->group(function () {
                Route::post('etablissements', [Admin\EtablissementController::class, 'store']);
                Route::patch('etablissements/{id}', [Admin\EtablissementController::class, 'update'])->whereNumber('id');
                Route::delete('etablissements/{id}', [Admin\EtablissementController::class, 'destroy'])->whereNumber('id');
                Route::post('etablissements/{id}/valider', [Admin\EtablissementController::class, 'approuver'])->whereNumber('id');
                Route::post('etablissements/{id}/rejeter', [Admin\EtablissementController::class, 'rejeter'])->whereNumber('id');
                Route::patch('etablissements/{id}/fermeture', [Admin\EtablissementController::class, 'fermeture'])->whereNumber('id');
                Route::post('etablissements/{id}/taxes', [Admin\EtablissementController::class, 'ajouterTaxe'])->whereNumber('id');
                Route::patch('assujettissements/{id}', [Admin\EtablissementController::class, 'modifierAssujettissement'])->whereNumber('id');
            });

            // Contribuables
            Route::get('contribuables', [Admin\ContribuableController::class, 'index']);
            Route::get('contribuables/{id}', [Admin\ContribuableController::class, 'show'])->whereNumber('id');
            Route::patch('contribuables/{id}', [Admin\ContribuableController::class, 'update'])->whereNumber('id')->middleware('profil:admin,recouvrement');

            // Agents et suivi terrain
            Route::get('agents', [Admin\AgentController::class, 'index']);
            Route::get('agents/carte', [Admin\CarteController::class, 'agentsCarte']);
            Route::get('agents/{id}', [Admin\AgentController::class, 'show'])->whereNumber('id');
            Route::get('agents/{id}/services', [Admin\AgentController::class, 'services'])->whereNumber('id');
            Route::get('services/{uuid}', [Admin\AgentController::class, 'service']);
            Route::middleware('profil:admin,recouvrement')->group(function () {
                Route::post('agents', [Admin\AgentController::class, 'store']);
                Route::patch('agents/{id}', [Admin\AgentController::class, 'update'])->whereNumber('id');
                Route::post('agents/{id}/plaques', [Admin\AgentController::class, 'plaques'])->whereNumber('id');
                Route::post('agents/{id}/reinitialiser', [Admin\AgentController::class, 'reinitialiser'])->whereNumber('id');
            });
            Route::get('controles', [Admin\SuiviController::class, 'controles']);

            // Paiements, caisse, rapprochement
            Route::get('paiements', [Admin\PaiementController::class, 'index']);
            Route::get('paiements/{uuid}', [Admin\PaiementController::class, 'show']);
            Route::get('caisse/jour', [Admin\CaisseController::class, 'jour']);
            Route::get('clotures', [Admin\CaisseController::class, 'index']);
            Route::get('rapprochement', [Admin\PaiementController::class, 'rapprochement']);
            Route::get('webhooks', [Admin\PaiementController::class, 'webhooks']);
            Route::middleware('profil:admin,receveur')->group(function () {
                Route::post('paiements/{uuid}/annuler', [Admin\PaiementController::class, 'annuler']);
                Route::patch('clotures/{id}', [Admin\CaisseController::class, 'versement'])->whereNumber('id');
            });

            // Relation usager
            Route::get('reclamations', [Admin\SuiviController::class, 'reclamations']);
            Route::patch('reclamations/{id}', [Admin\SuiviController::class, 'traiterReclamation'])->whereNumber('id')->middleware('profil:admin,recouvrement');
            Route::get('signalements', [Admin\SuiviController::class, 'signalements']);
            Route::patch('signalements/{id}', [Admin\SuiviController::class, 'traiterSignalement'])->whereNumber('id')->middleware('profil:admin,recouvrement,superviseur');
            Route::get('notifications', [Admin\CommunicationController::class, 'notifications']);
            Route::post('notifications', [Admin\CommunicationController::class, 'diffuser'])->middleware('profil:admin,recouvrement');
            Route::get('projets', [Admin\CommunicationController::class, 'projets']);
            Route::middleware('profil:admin,recouvrement')->group(function () {
                Route::post('projets', [Admin\CommunicationController::class, 'creerProjet']);
                Route::patch('projets/{id}', [Admin\CommunicationController::class, 'modifierProjet'])->whereNumber('id');
                Route::delete('projets/{id}', [Admin\CommunicationController::class, 'supprimerProjet'])->whereNumber('id');
            });

            // Statistiques et exports
            Route::get('statistiques', [Admin\StatistiqueController::class, 'index']);
            Route::get('retardataires', [Admin\StatistiqueController::class, 'retardataires']);
            Route::get('exports/{type}', [Admin\StatistiqueController::class, 'export'])
                ->whereIn('type', ['paiements', 'etablissements', 'retardataires', 'clotures', 'contribuables', 'agents']);

            // Journaux
            Route::get('audit', [Admin\SuiviController::class, 'audit']);
            Route::get('sms', [Admin\SuiviController::class, 'sms']);

            // Paramétrage et comptes du bureau (super_admin)
            Route::middleware('profil:admin,super_admin')->group(function () {
                Route::patch('commune', [Admin\ParametrageController::class, 'modifierCommune']);
                Route::post('quartiers', [Admin\ParametrageController::class, 'creerQuartier']);
                Route::patch('quartiers/{id}', [Admin\ParametrageController::class, 'modifierQuartier'])->whereNumber('id');
                Route::delete('quartiers/{id}', [Admin\ParametrageController::class, 'supprimerQuartier'])->whereNumber('id');
                Route::post('marches', [Admin\ParametrageController::class, 'creerMarche']);
                Route::patch('marches/{id}', [Admin\ParametrageController::class, 'modifierMarche'])->whereNumber('id');
                Route::delete('marches/{id}', [Admin\ParametrageController::class, 'supprimerMarche'])->whereNumber('id');
                Route::post('taxes', [Admin\ParametrageController::class, 'creerTaxe']);
                Route::patch('taxes/{id}', [Admin\ParametrageController::class, 'modifierTaxe'])->whereNumber('id');
                Route::delete('taxes/{id}', [Admin\ParametrageController::class, 'supprimerTaxe'])->whereNumber('id');
                Route::post('categories', [Admin\ParametrageController::class, 'creerCategorie']);
                Route::patch('categories/{id}', [Admin\ParametrageController::class, 'modifierCategorie'])->whereNumber('id');
                Route::delete('categories/{id}', [Admin\ParametrageController::class, 'supprimerCategorie'])->whereNumber('id');
                Route::post('activites', [Admin\ParametrageController::class, 'creerActivite']);
                Route::patch('activites/{id}', [Admin\ParametrageController::class, 'modifierActivite'])->whereNumber('id');
                Route::delete('activites/{id}', [Admin\ParametrageController::class, 'supprimerActivite'])->whereNumber('id');
                Route::post('config/import', [Admin\ParametrageController::class, 'importer']);

                Route::get('administrateurs', [Admin\AdministrateurController::class, 'index']);
                Route::post('administrateurs', [Admin\AdministrateurController::class, 'store']);
                Route::patch('administrateurs/{id}', [Admin\AdministrateurController::class, 'update'])->whereNumber('id');
            });
        });
    });
});
