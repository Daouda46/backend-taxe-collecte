<?php

namespace App\Services\Auth;

use App\Http\Resources\AdministrateurResource;
use App\Http\Resources\AgentResource;
use App\Http\Resources\ContribuableResource;
use App\Models\Administrateur;
use App\Models\Agent;
use App\Models\Contribuable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

/**
 * Jetons d'API. Un jeton reste valide tant que l'application l'utilise ;
 * après 24 h (config taxe.session.inactivite_minutes) sans aucun appel, il expire.
 * Le jeton expiré est conservé quelques jours : il permet à l'application de
 * demander un code SMS de reprise sans ressaisir l'identifiant (tous profils).
 */
class SessionService
{
    public const ATTRIBUT_EXPIREE = 'session_expiree';

    /** Crée un jeton ; remplace l'éventuel jeton du même appareil. */
    public function ouvrir(Model $compte, ?string $appareil = null): array
    {
        $profil = self::profil($compte);
        $nom = mb_substr($appareil ?: 'mobile', 0, 100);

        $compte->tokens()->where('name', $nom)->delete();
        $jeton = $compte->createToken($nom, [$profil]);
        $compte->forceFill(['derniere_connexion_at' => now()])->save();

        return [
            'jeton' => $jeton->plainTextToken,
            'type' => 'Bearer',
            'profil' => $profil,
            'inactivite_max_minutes' => config('taxe.session.inactivite_minutes'),
            'compte' => self::ressource($compte),
        ];
    }

    public function fermer(PersonalAccessToken|TransientToken|null $jeton): void
    {
        if ($jeton instanceof PersonalAccessToken) {
            $jeton->delete();
        }
    }

    /** Appelé par Sanctum à chaque requête, AVANT la mise à jour de last_used_at. */
    public static function jetonActif(PersonalAccessToken $jeton, bool $valide): bool
    {
        if (! $valide) {
            if ($jeton->expires_at?->isPast()) {
                request()->attributes->set(self::ATTRIBUT_EXPIREE, self::profil($jeton->tokenable));
            }

            return false;
        }

        $derniereActivite = $jeton->last_used_at ?? $jeton->created_at;
        if ($derniereActivite->lt(now()->subMinutes(config('taxe.session.inactivite_minutes')))) {
            // On n'efface pas le jeton : il sert à la reprise par SMS.
            $jeton->forceFill(['expires_at' => now()])->save();
            request()->attributes->set(self::ATTRIBUT_EXPIREE, self::profil($jeton->tokenable));

            return false;
        }

        return true;
    }

    /** Jeton expiré par inactivité, utilisable pour une reprise par SMS. */
    public static function jetonExpire(string $jetonEnClair): ?PersonalAccessToken
    {
        $jeton = PersonalAccessToken::findToken($jetonEnClair);
        $limite = now()->subDays(config('taxe.session.reprise_jours'));

        if (! $jeton || ! $jeton->expires_at?->isPast() || $jeton->expires_at->lt($limite) || ! $jeton->tokenable) {
            return null;
        }

        return $jeton;
    }

    public static function profil(?Model $compte): string
    {
        return match (true) {
            $compte instanceof Contribuable => 'contribuable',
            $compte instanceof Agent => 'agent',
            $compte instanceof Administrateur => 'admin',
            default => 'inconnu',
        };
    }

    public static function ressource(Model $compte): JsonResource
    {
        return match (true) {
            $compte instanceof Contribuable => new ContribuableResource($compte),
            $compte instanceof Agent => new AgentResource($compte->loadMissing('quartiers')),
            $compte instanceof Administrateur => new AdministrateurResource($compte),
        };
    }

    /** « 0707070707 » → « 07 •• •• •• 07 » */
    public static function masquer(?string $telephone): ?string
    {
        if (! $telephone || strlen($telephone) < 4) {
            return $telephone;
        }

        return substr($telephone, 0, 2).' •• •• •• '.substr($telephone, -2);
    }

    /** Message à afficher quand la session a expiré. */
    public static function messageExpiration(?string $profil): string
    {
        return $profil
            ? 'Votre session a expiré après 24 h d’inactivité. Confirmez avec le code que nous allons vous envoyer par SMS.'
            : 'Session invalide. Reconnectez-vous.';
    }
}
