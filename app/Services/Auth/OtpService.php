<?php

namespace App\Services\Auth;

use App\Exceptions\ErreurMetier;
use App\Models\OtpCode;
use App\Services\Sms\SmsService;
use App\Support\CommuneCourante;
use Illuminate\Support\Facades\Hash;

/** Codes de confirmation envoyés par SMS. */
class OtpService
{
    public function __construct(private readonly SmsService $sms) {}

    /** Génère et envoie un code. Renvoie le code en clair (pour l'exposer en développement). */
    public function envoyer(string $telephone, string $objet = 'connexion', ?string $ip = null): string
    {
        $cfg = config('taxe.otp');

        $dernier = OtpCode::where('telephone', $telephone)->latest('id')->first();
        if ($dernier && $dernier->created_at->gt(now()->subSeconds($cfg['delai_renvoi_secondes']))) {
            $attente = $cfg['delai_renvoi_secondes'] - (int) $dernier->created_at->diffInSeconds(now(), true);
            throw new ErreurMetier(
                "Patientez $attente secondes avant de demander un nouveau code.",
                'otp_trop_rapide', 429, ['attente_secondes' => max($attente, 1)],
            );
        }
        $envoisHeure = OtpCode::where('telephone', $telephone)->where('created_at', '>', now()->subHour())->count();
        if ($envoisHeure >= $cfg['envois_max_par_heure']) {
            throw new ErreurMetier('Trop de codes demandés. Réessayez dans une heure.', 'otp_trop_de_demandes', 429);
        }

        $code = $this->generer($cfg['longueur']);
        OtpCode::create([
            'telephone' => $telephone,
            'code_hash' => Hash::make($code),
            'objet' => $objet,
            'expire_at' => now()->addMinutes($cfg['validite_minutes']),
            'ip' => $ip,
        ]);

        $commune = CommuneCourante::get()->nom;
        $this->sms->envoyer(
            $telephone,
            'otp',
            "Mairie de $commune : votre code de confirmation est $code. Il est valable {$cfg['validite_minutes']} minutes. Ne le communiquez à personne.",
        );

        return $code;
    }

    /** Vérifie le code ; lève une ErreurMetier s'il est faux, expiré ou épuisé. */
    public function verifier(string $telephone, string $code): void
    {
        $otp = OtpCode::where('telephone', $telephone)->whereNull('utilise_at')->latest('id')->first();

        if (! $otp || $otp->expire_at->isPast()) {
            throw new ErreurMetier('Code expiré. Demandez un nouveau code.', 'otp_expire');
        }
        if ($otp->tentatives >= config('taxe.otp.tentatives_max')) {
            throw new ErreurMetier('Trop d’essais. Demandez un nouveau code.', 'otp_bloque');
        }

        $otp->increment('tentatives');
        if (! Hash::check($code, $otp->code_hash)) {
            $restants = config('taxe.otp.tentatives_max') - $otp->tentatives;
            throw new ErreurMetier(
                $restants > 0 ? "Code incorrect. Il vous reste $restants essai(s)." : 'Code incorrect. Demandez un nouveau code.',
                'otp_incorrect', 422, ['essais_restants' => max($restants, 0)],
            );
        }

        $otp->update(['utilise_at' => now()]);
    }

    private function generer(int $longueur): string
    {
        $fixe = config('taxe.otp.code_test');
        if ($fixe && ! app()->isProduction()) {
            return (string) $fixe;
        }

        return str_pad((string) random_int(0, 10 ** $longueur - 1), $longueur, '0', STR_PAD_LEFT);
    }

    public static function exposer(): bool
    {
        return config('taxe.otp.exposer') && ! app()->isProduction();
    }
}
