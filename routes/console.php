<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tâches planifiées (lancer « php artisan schedule:work » en développement,
// ou une tâche cron « php artisan schedule:run » chaque minute en production).
// Relit chez l'opérateur les paiements en attente (notification perdue), puis expire les trop anciens.
Schedule::command('paiements:verifier')->everyTwoMinutes()->withoutOverlapping();
Schedule::command('paiements:expirer')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=720')->daily();
