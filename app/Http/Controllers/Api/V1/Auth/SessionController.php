<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\Auth\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SessionController extends Controller
{
    public function __construct(private readonly SessionService $sessions) {}

    /** GET /auth/me — profil connecté. Sert aussi à « garder la session vivante ». */
    public function moi(Request $request): JsonResponse
    {
        $u = $request->user();

        return response()->json([
            'profil' => SessionService::profil($u),
            'inactivite_max_minutes' => config('taxe.session.inactivite_minutes'),
            'compte' => SessionService::ressource($u),
        ]);
    }

    /** POST /auth/logout — une déconnexion d'agent termine son service en cours. */
    public function deconnecter(Request $request): JsonResponse
    {
        $u = $request->user();
        if ($u instanceof Agent && ($service = $u->serviceEnCours())) {
            $service->update(['fin' => now(), 'motif_fin' => 'deconnexion']);
        }
        $this->sessions->fermer($u->currentAccessToken());

        return response()->json(['message' => 'Vous êtes déconnecté.']);
    }
}
