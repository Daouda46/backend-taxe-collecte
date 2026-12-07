<?php

use App\Http\Middleware\VerifierProfil;
use App\Services\Auth\SessionService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'profil' => VerifierProfil::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // L'API répond toujours en JSON.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // 401 : session expirée (24 h d'inactivité) ou jeton absent / invalide.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $profil = $request->attributes->get(SessionService::ATTRIBUT_EXPIREE);

            return response()->json([
                'message' => SessionService::messageExpiration($profil),
                'code' => $profil ? 'session_expiree' : 'non_authentifie',
                'profil' => $profil,
                'reprise' => $profil ? 'sms' : null,
            ], 401);
        });

        // 404 en français.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $e->getPrevious() instanceof ModelNotFoundException ? 'Élément introuvable.' : 'Adresse inconnue.',
                    'code' => 'introuvable',
                ], 404);
            }
        });
    })->create();
