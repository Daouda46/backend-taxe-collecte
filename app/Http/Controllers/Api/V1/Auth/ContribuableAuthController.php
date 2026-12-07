<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\ErreurMetier;
use App\Http\Controllers\Controller;
use App\Models\Contribuable;
use App\Models\NotificationContribuable;
use App\Models\Sequence;
use App\Services\Auth\OtpService;
use App\Services\Auth\SessionService;
use App\Support\CommuneCourante;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Connexion du contribuable par numéro de téléphone + code SMS.
 * Le même parcours sert à la première connexion, à l'inscription
 * et à la reconnexion après 24 h d'inactivité.
 */
class ContribuableAuthController extends Controller
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly SessionService $sessions,
    ) {}

    /** POST /auth/contribuable/otp {telephone} */
    public function demanderCode(Request $request): JsonResponse
    {
        $telephone = $this->telephone($request);
        $code = $this->otp->envoyer($telephone, 'connexion', $request->ip());

        return response()->json([
            'message' => 'Un code de confirmation vous a été envoyé par SMS.',
            'telephone' => $telephone,
            'validite_minutes' => config('taxe.otp.validite_minutes'),
            'longueur_code' => config('taxe.otp.longueur'),
            'compte_existant' => Contribuable::where('telephone', $telephone)->exists(),
        ] + (OtpService::exposer() ? ['code_test' => $code] : []));
    }

    /** POST /auth/contribuable/verifier {telephone, code, appareil?} */
    public function verifier(Request $request): JsonResponse
    {
        $telephone = $this->telephone($request);
        $donnees = $request->validate(
            ['code' => ['required', 'string', 'max:10'], 'appareil' => ['nullable', 'string', 'max:100']],
            ['code.required' => 'Saisissez le code reçu par SMS.'],
        );

        $this->otp->verifier($telephone, $donnees['code']);

        $contribuable = Contribuable::where('telephone', $telephone)->first();
        if (! $contribuable) {
            return response()->json([
                'message' => 'Numéro confirmé. Indiquez votre nom et vos prénoms pour créer votre compte.',
                'nouveau_compte' => true,
                'jeton_inscription' => Crypt::encryptString(json_encode([
                    'telephone' => $telephone,
                    'expire' => now()->addMinutes(config('taxe.otp.inscription_minutes'))->timestamp,
                ])),
            ]);
        }

        return $this->connecter($contribuable, $donnees['appareil'] ?? null);
    }

    /** POST /auth/contribuable/inscription {jeton_inscription, nom, prenoms, appareil?} */
    public function inscrire(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'jeton_inscription' => ['required', 'string'],
            'nom' => ['required', 'string', 'max:100'],
            'prenoms' => ['required', 'string', 'max:150'],
            'appareil' => ['nullable', 'string', 'max:100'],
        ], [
            'nom.required' => 'Renseignez votre nom.',
            'prenoms.required' => 'Renseignez vos prénoms.',
        ]);

        try {
            $jeton = json_decode(Crypt::decryptString($donnees['jeton_inscription']), true);
        } catch (DecryptException) {
            throw new ErreurMetier('Inscription invalide. Recommencez la confirmation par SMS.', 'inscription_invalide');
        }
        if (($jeton['expire'] ?? 0) < now()->timestamp) {
            throw new ErreurMetier('Délai d’inscription dépassé. Recommencez la confirmation par SMS.', 'inscription_expiree');
        }

        $commune = CommuneCourante::get();
        $contribuable = DB::transaction(function () use ($jeton, $donnees, $commune) {
            $existant = Contribuable::where('telephone', $jeton['telephone'])->lockForUpdate()->first();
            if ($existant) {
                return $existant;
            }

            $numero = Sequence::suivante($commune->id, 'contribuable');
            $c = Contribuable::create([
                'commune_id' => $commune->id,
                'code' => 'CTB-'.str_pad((string) $numero, 4, '0', STR_PAD_LEFT),
                'nom' => trim($donnees['nom']),
                'prenoms' => trim($donnees['prenoms']),
                'telephone' => $jeton['telephone'],
                'telephone_verifie_at' => now(), // confirmé par le code SMS avant la création
            ]);

            NotificationContribuable::create([
                'contribuable_id' => $c->id,
                'type' => 'bienvenue',
                'titre' => "Bienvenue à la mairie de {$commune->nom}",
                'message' => 'Rattachez votre établissement en scannant le QR code de sa plaque, ou déclarez-le pour qu’un agent le valide.',
                'icone' => 'waving_hand',
                'couleur' => 'vert',
            ]);

            return $c;
        });

        return $this->connecter($contribuable, $donnees['appareil'] ?? null, 201);
    }

    private function connecter(Contribuable $c, ?string $appareil, int $statut = 200): JsonResponse
    {
        if ($c->actif === false) {
            throw new ErreurMetier('Compte désactivé. Contactez la mairie.', 'compte_desactive', 403);
        }

        $c->forceFill(['telephone_verifie_at' => $c->telephone_verifie_at ?? now()]);

        return response()->json($this->sessions->ouvrir($c, $appareil), $statut);
    }

    private function telephone(Request $request): string
    {
        $request->validate(
            ['telephone' => ['required', 'string', 'max:20']],
            ['telephone.required' => 'Saisissez votre numéro de téléphone.'],
        );
        $tel = Contribuable::normaliserTelephone($request->input('telephone'));
        if (strlen($tel) !== 10) {
            throw new ErreurMetier('Le numéro doit comporter 10 chiffres.', 'telephone_invalide');
        }

        return $tel;
    }
}
