<?php

/*
| Paramètres de l'application de collecte des taxes.
| Les paramètres métier propres à la mairie (pénalités, frais…) sont dans la table `communes`.
*/

return [

    // Commune servie par cette installation (une seule mairie pour l'instant).
    'commune_code' => env('TAXE_COMMUNE', 'KRG'),

    'session' => [
        // Le jeton expire après cette durée SANS activité (1 jour). Chaque appel à l'API la repousse.
        'inactivite_minutes' => (int) env('SESSION_INACTIVITE_MINUTES', 1440),

        // Pendant combien de jours un jeton expiré permet une reprise par simple code SMS.
        // Au-delà, il faut se reconnecter (téléphone, ou matricule + PIN).
        'reprise_jours' => (int) env('SESSION_REPRISE_JOURS', 30),
    ],

    'otp' => [
        'longueur' => (int) env('OTP_LONGUEUR', 4),
        'validite_minutes' => (int) env('OTP_VALIDITE_MINUTES', 5),
        'tentatives_max' => 5,
        'delai_renvoi_secondes' => (int) env('OTP_DELAI_RENVOI', 60),
        'envois_max_par_heure' => 5,

        // Code fixe pour les tests (ex. 1234). Ignoré en production.
        'code_test' => env('OTP_CODE_TEST'),

        // Renvoie le code dans la réponse de l'API (développement uniquement). Ignoré en production.
        'exposer' => (bool) env('OTP_EXPOSER', false),

        // Durée pour compléter l'inscription (contribuable) ou l'activation (agent, bureau).
        'inscription_minutes' => 15,
    ],

    'pin' => [
        // Blocage après N codes PIN faux, pendant M minutes.
        'tentatives_max' => 5,
        'blocage_minutes' => 15,
    ],

    'sms' => [
        // log : écrit le SMS dans la table sms_envoyes et le journal Laravel (pas d'envoi réel).
        'driver' => env('SMS_DRIVER', 'log'),
        'expediteur' => env('SMS_EXPEDITEUR', 'MAIRIE'),
    ],

    'paiement' => [
        // Mode par défaut de chaque opérateur :
        //   simulation : aucun appel réel ; le résultat se déclenche avec POST /api/v1/dev/paiements/{uuid}/simuler
        //                (hors production) ou un webhook au format normalisé signé (voir simulation.secret_webhook) ;
        //   direct     : appel de l'API de l'opérateur avec les identifiants ci-dessous.
        // Chaque opérateur peut être basculé séparément (WAVE_MODE=direct, MTN_MOMO_MODE=simulation…).
        'mode' => env('PAIEMENT_MODE', 'simulation'),

        // Un paiement sans réponse de l'opérateur passe en « échoué » après ce délai
        // (après une dernière vérification auprès de l'opérateur). Wave garde une session ouverte 30 min.
        'expiration_minutes' => (int) env('PAIEMENT_EXPIRATION_MINUTES', 35),

        // Délai d'attente des appels aux API des opérateurs (secondes).
        'delai_http' => (int) env('PAIEMENT_DELAI_HTTP', 30),

        // Page HTTPS de retour après un paiement par lien (Wave, Orange Money).
        'url_retour' => env('PAIEMENT_URL_RETOUR', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/paiement/retour'),

        // URL publique de l'API pour les notifications des opérateurs (HTTPS en production).
        'url_webhooks' => env('PAIEMENT_URL_WEBHOOKS', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/v1/webhooks'),

        'simulation' => [
            // Secret HMAC du webhook normalisé de simulation (en-tête X-Signature: sha256=<hex>).
            // Sans secret, les webhooks non signés sont acceptés hors production.
            'secret_webhook' => env('PAIEMENT_SIMULATION_SECRET'),
        ],

        'operateurs' => [
            // Wave Checkout API — https://docs.wave.com/checkout
            'wave' => [
                'mode' => env('WAVE_MODE'),
                'url' => env('WAVE_API_URL', 'https://api.wave.com'),
                'cle_api' => env('WAVE_API_KEY'),
                'secret_webhook' => env('WAVE_WEBHOOK_SECRET'),
                'url_succes' => env('WAVE_SUCCESS_URL'),
                'url_erreur' => env('WAVE_ERROR_URL'),
                // Oblige à payer depuis le compte Wave du numéro saisi.
                'restreindre_payeur' => (bool) env('WAVE_RESTREINDRE_PAYEUR', false),
            ],

            // MTN MoMo API, produit Collection (request to pay) — https://momodeveloper.mtn.com
            'mtn_momo' => [
                'mode' => env('MTN_MOMO_MODE'),
                'url' => env('MTN_MOMO_API_URL', 'https://sandbox.momodeveloper.mtn.com'),
                'environnement' => env('MTN_MOMO_TARGET_ENV', 'sandbox'),
                'cle_abonnement' => env('MTN_MOMO_SUBSCRIPTION_KEY'),
                'api_user' => env('MTN_MOMO_API_USER'),
                'api_key' => env('MTN_MOMO_API_KEY'),
                'devise' => env('MTN_MOMO_CURRENCY', 'XOF'),
                // Le rappel n'est envoyé que si l'hôte a été déclaré à la création de l'API user.
                'url_callback' => env('MTN_MOMO_CALLBACK_URL'),
            ],

            // Orange Money Web Payment — https://developer.orange.com/apis/om-webpay
            'orange_money' => [
                'mode' => env('ORANGE_MONEY_MODE'),
                'url' => env('ORANGE_MONEY_API_URL', 'https://api.orange.com'),
                // Segment pays de l'URL (« dev » en bac à sable). À confirmer par Orange CI à l'ouverture du compte.
                'pays' => env('ORANGE_MONEY_COUNTRY', 'ci'),
                'client_id' => env('ORANGE_MONEY_CLIENT_ID'),
                'client_secret' => env('ORANGE_MONEY_CLIENT_SECRET'),
                // Ou directement l'en-tête « Basic … » affiché sur developer.orange.com.
                'en_tete_autorisation' => env('ORANGE_MONEY_AUTH_HEADER'),
                'cle_marchand' => env('ORANGE_MONEY_MERCHANT_KEY'),
                // « OUV » en bac à sable.
                'devise' => env('ORANGE_MONEY_CURRENCY', 'XOF'),
            ],

            // Moov Money (Moov Africa CI) — API remise par Moov à la signature du contrat marchand.
            // Connecteur calqué sur l'interface « push USSD » de Moov Africa (pushWithPendingTransaction /
            // getTransactionStatus) : à valider avec la documentation Moov CI.
            'moov_money' => [
                'mode' => env('MOOV_MONEY_MODE'),
                'url' => env('MOOV_MONEY_API_URL'),
                'espace_noms' => env('MOOV_MONEY_NAMESPACE', 'http://api.merchant.tlc.com/'),
                'jeton' => env('MOOV_MONEY_TOKEN'),
                'frais' => (int) env('MOOV_MONEY_FEE', 0),
            ],
        ],
    ],

];
