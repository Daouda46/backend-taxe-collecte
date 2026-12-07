<?php

namespace App\Services\Sms;

use App\Models\SmsEnvoye;
use Illuminate\Support\Facades\Log;

/**
 * Envoi des SMS (codes de connexion, reçus, rappels).
 * Pilote « log » par défaut : le SMS est journalisé, pas envoyé.
 * Pour brancher un fournisseur réel, ajouter un cas dans transmettre().
 */
class SmsService
{
    public function envoyer(string $telephone, string $objet, string $message): SmsEnvoye
    {
        $sms = SmsEnvoye::create([
            'telephone' => $telephone,
            'objet' => $objet,
            'message' => $message,
            'statut' => 'en_file',
        ]);

        try {
            $reference = $this->transmettre($telephone, $message);
            $sms->update(['statut' => 'envoye', 'fournisseur_ref' => $reference]);
        } catch (\Throwable $e) {
            $sms->update(['statut' => 'echoue', 'erreur' => mb_substr($e->getMessage(), 0, 255)]);
            Log::error('Échec d’envoi SMS', ['telephone' => $telephone, 'erreur' => $e->getMessage()]);
        }

        return $sms;
    }

    protected function transmettre(string $telephone, string $message): ?string
    {
        return match (config('taxe.sms.driver')) {
            'log' => tap(null, fn () => Log::info("SMS vers $telephone : $message")),
            default => throw new \RuntimeException('Pilote SMS inconnu : '.config('taxe.sms.driver')),
        };
    }
}
