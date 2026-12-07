<?php

namespace App\Http\Middleware;

use App\Models\Administrateur;
use App\Models\Agent;
use App\Models\Contribuable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Réserve une route à un profil : ->middleware('profil:contribuable'),
 * 'profil:agent', 'profil:contribuable|agent' (l'un ou l'autre), 'profil:admin' ou 'profil:admin,receveur' (rôles du bureau).
 */
class VerifierProfil
{
    public function handle(Request $request, Closure $next, string $profil, string ...$roles): Response
    {
        $compte = $request->user();

        $autorise = false;
        foreach (explode('|', $profil) as $p) {
            $autorise = $autorise || match ($p) {
                'contribuable' => $compte instanceof Contribuable,
                'agent' => $compte instanceof Agent,
                'admin' => $compte instanceof Administrateur && ($roles === [] || $compte->aRole(...$roles)),
                default => false,
            };
        }

        if (! $autorise) {
            return response()->json(['message' => 'Accès refusé pour ce profil.', 'code' => 'acces_refuse'], 403);
        }
        if ($compte->actif === false) {
            return response()->json(['message' => 'Compte désactivé. Contactez la mairie.', 'code' => 'compte_desactive'], 403);
        }

        return $next($request);
    }
}
