<?php

/*
| CORS : autorise le site d'administration (Vue 3) à appeler l'API depuis un autre domaine / port.
| L'authentification se fait par jeton Bearer (Sanctum, en-tête Authorization) : aucun cookie n'est
| nécessaire, d'où supports_credentials = false.
|
| FRONT_URLS : origines autorisées, séparées par des virgules.
|   ex. FRONT_URLS=http://localhost:5173,https://admin.mairie-korhogo.ci
| Sans valeur, toutes les origines sont acceptées (pratique en développement uniquement).
*/

$origines = array_values(array_filter(array_map('trim', explode(',', (string) env('FRONT_URLS', '')))));

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $origines ?: ['*'],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    // Nom du fichier des exports CSV.
    'exposed_headers' => ['Content-Disposition', 'ETag'],
    'max_age' => 3600,
    'supports_credentials' => false,
];
