<?php

namespace App\Providers;

use App\Services\Auth\SessionService;
use App\Services\Paiements\Passerelles;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Connecteurs mobile money : un par opérateur, mode simulation ou direct (config taxe.paiement).
        $this->app->singleton(Passerelles::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Un jeton expire après 24 h sans activité (config taxe.session.inactivite_minutes).
        Sanctum::authenticateAccessTokensUsing([SessionService::class, 'jetonActif']);
    }
}
