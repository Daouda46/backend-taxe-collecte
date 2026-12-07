<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\ErreurMetier;
use App\Http\Controllers\Controller;
use App\Models\Administrateur;
use App\Models\Agent;
use App\Services\Auth\OtpService;
use App\Services\Auth\SessionService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Confirmations par SMS communes à tous les profils :
 *  - reprise après 24 h d'inactivité (contribuable, agent, bureau) ;
 *  - activation d'un compte agent / bureau à la première connexion.
 */
class ConfirmationController extends Controller
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly SessionService $sessions,
    ) {}

    // ------------------------------------------------------------------
    // Reprise après expiration (401 « session_expiree »)
    // ------------------------------------------------------------------

    /** POST /auth/reprise/otp {ancien_jeton} — envoie un code au numéro du compte. */
    public function repriseCode(Request $request): JsonResponse
    {
        $compte = $this->compteDeReprise($request);
        $code = $this->otp->envoyer($compte->telephone, 'connexion', $request->ip());

        return response()->json([
            'message' => 'Un code de confirmation vous a été envoyé par SMS.',
            'telephone_masque' => SessionService::masquer($compte->telephone),
            'profil' => SessionService::profil($compte),
            'longueur_code' => config('taxe.otp.longueur'),
        ] + (OtpService::exposer() ? ['code_test' => $code] : []));
    }

    /** POST /auth/reprise/verifier {ancien_jeton, code} — nouvelle session. */
    public function repriseVerifier(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:10']], ['code.required' => 'Saisissez le code reçu par SMS.']);
        $ancien = SessionService::jetonExpire((string) $request->input('ancien_jeton'));
        $compte = $this->compteDeReprise($request);

        $this->otp->verifier($compte->telephone, $request->input('code'));
        $appareil = $ancien->name;
        $ancien->delete();

        return response()->json($this->sessions->ouvrir($compte, $appareil));
    }

    // ------------------------------------------------------------------
    // Activation d'un compte agent / bureau (première connexion)
    // ------------------------------------------------------------------

    /** Prépare l'activation : envoie le code et renvoie le jeton d'activation (réponse 202). */
    public function demarrerActivation(Agent|Administrateur $compte, ?string $appareil, ?string $ip): JsonResponse
    {
        $code = $this->otp->envoyer($compte->telephone, 'inscription', $ip);

        return response()->json([
            'message' => 'Première connexion : confirmez votre numéro avec le code reçu par SMS.',
            'activation_requise' => true,
            'jeton_activation' => Crypt::encryptString(json_encode([
                'type' => $compte::class,
                'id' => $compte->getKey(),
                'appareil' => $appareil,
                'expire' => now()->addMinutes(config('taxe.otp.inscription_minutes'))->timestamp,
            ])),
            'telephone_masque' => SessionService::masquer($compte->telephone),
            'longueur_code' => config('taxe.otp.longueur'),
        ] + (OtpService::exposer() ? ['code_test' => $code] : []), 202);
    }

    /** POST /auth/activation/renvoyer {jeton_activation} */
    public function activationRenvoyer(Request $request): JsonResponse
    {
        [$compte] = $this->activation($request);
        $code = $this->otp->envoyer($compte->telephone, 'inscription', $request->ip());

        return response()->json([
            'message' => 'Nouveau code envoyé par SMS.',
            'telephone_masque' => SessionService::masquer($compte->telephone),
        ] + (OtpService::exposer() ? ['code_test' => $code] : []));
    }

    /** POST /auth/activation/verifier {jeton_activation, code} */
    public function activationVerifier(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:10']], ['code.required' => 'Saisissez le code reçu par SMS.']);
        [$compte, $appareil] = $this->activation($request);

        $this->otp->verifier($compte->telephone, $request->input('code'));
        $compte->forceFill(['telephone_verifie_at' => now()])->save();

        return response()->json(
            ['message' => 'Numéro confirmé, votre compte est activé.'] + $this->sessions->ouvrir($compte, $appareil),
        );
    }

    // ------------------------------------------------------------------

    private function compteDeReprise(Request $request): Model
    {
        $request->validate(['ancien_jeton' => ['required', 'string']]);
        $jeton = SessionService::jetonExpire($request->input('ancien_jeton'));
        $compte = $jeton?->tokenable;

        if (! $compte || ! $compte->telephone) {
            throw new ErreurMetier('Reprise impossible. Reconnectez-vous.', 'reprise_impossible', 401);
        }
        if ($compte->actif === false) {
            throw new ErreurMetier('Compte désactivé. Contactez la mairie.', 'compte_desactive', 403);
        }

        return $compte;
    }

    /** @return array{0: Agent|Administrateur, 1: ?string} */
    private function activation(Request $request): array
    {
        $request->validate(['jeton_activation' => ['required', 'string']]);
        try {
            $d = json_decode(Crypt::decryptString($request->input('jeton_activation')), true);
        } catch (DecryptException) {
            throw new ErreurMetier('Activation invalide. Reconnectez-vous.', 'activation_invalide');
        }
        if (($d['expire'] ?? 0) < now()->timestamp || ! in_array($d['type'] ?? null, [Agent::class, Administrateur::class], true)) {
            throw new ErreurMetier('Délai d’activation dépassé. Reconnectez-vous.', 'activation_expiree');
        }

        return [$d['type']::findOrFail($d['id']), $d['appareil'] ?? null];
    }
}
