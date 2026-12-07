<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\ErreurMetier;
use App\Http\Controllers\Controller;
use App\Models\Administrateur;
use App\Models\Agent;
use App\Services\Auth\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Connexion des agents (matricule + PIN) et du bureau (identifiant + code).
 * Première connexion : le numéro de téléphone est confirmé par SMS (activation du compte).
 * Après 24 h d'inactivité : reprise par code SMS (ConfirmationController).
 */
class AgentAuthController extends Controller
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly ConfirmationController $confirmation,
    ) {}

    /** POST /auth/agent/login {matricule, pin, appareil?} */
    public function agent(Request $request): JsonResponse
    {
        $d = $request->validate([
            'matricule' => ['required', 'string', 'max:20'],
            'pin' => ['required', 'string', 'max:10'],
            'appareil' => ['nullable', 'string', 'max:100'],
        ], ['matricule.required' => 'Saisissez votre matricule.', 'pin.required' => 'Saisissez votre PIN.']);

        $matricule = strtoupper(trim($d['matricule']));
        $agent = Agent::where('matricule', $matricule)->first();
        $this->verifier("agent:$matricule", $agent?->pin_hash, $d['pin'], 'Matricule ou PIN incorrect.');
        $this->actif($agent);

        if ($agent->telephone_verifie_at === null) {
            return $this->confirmation->demarrerActivation($agent, $d['appareil'] ?? null, $request->ip());
        }

        return response()->json($this->sessions->ouvrir($agent, $d['appareil'] ?? null));
    }

    /** POST /auth/admin/login {identifiant, code, appareil?} */
    public function admin(Request $request): JsonResponse
    {
        $d = $request->validate([
            'identifiant' => ['required', 'string', 'max:30'],
            'code' => ['required', 'string', 'max:100'],
            'appareil' => ['nullable', 'string', 'max:100'],
        ], ['identifiant.required' => 'Saisissez votre identifiant.', 'code.required' => 'Saisissez votre code.']);

        $identifiant = strtoupper(trim($d['identifiant']));
        $admin = Administrateur::where('identifiant', $identifiant)->first();
        $this->verifier("admin:$identifiant", $admin?->password, $d['code'], 'Identifiant ou code incorrect.');
        $this->actif($admin);

        if ($admin->telephone && $admin->telephone_verifie_at === null) {
            return $this->confirmation->demarrerActivation($admin, $d['appareil'] ?? 'bureau', $request->ip());
        }

        return response()->json($this->sessions->ouvrir($admin, $d['appareil'] ?? 'bureau'));
    }

    private function verifier(string $cle, ?string $hash, string $saisi, string $messageErreur): void
    {
        $cle = 'pin:'.$cle;
        $max = config('taxe.pin.tentatives_max');

        if (RateLimiter::tooManyAttempts($cle, $max)) {
            $minutes = (int) ceil(RateLimiter::availableIn($cle) / 60);
            throw new ErreurMetier("Trop d’essais. Réessayez dans $minutes minute(s).", 'compte_bloque', 429);
        }

        if (! $hash || ! Hash::check($saisi, $hash)) {
            RateLimiter::hit($cle, config('taxe.pin.blocage_minutes') * 60);
            $restants = max($max - RateLimiter::attempts($cle), 0);
            throw new ErreurMetier($messageErreur, 'identifiants_incorrects', 422, ['essais_restants' => $restants]);
        }

        RateLimiter::clear($cle);
    }

    private function actif(Agent|Administrateur $compte): void
    {
        if ($compte->actif === false) {
            throw new ErreurMetier('Compte désactivé. Contactez la mairie.', 'compte_desactive', 403);
        }
    }
}
