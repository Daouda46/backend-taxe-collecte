<?php

namespace App\Services\Paiements;

use App\Models\Paiement;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Passerelle de développement : n'appelle aucun opérateur.
 * Le résultat se déclenche avec POST /api/v1/dev/paiements/{uuid}/simuler (hors production)
 * ou avec un webhook au format normalisé :
 *   { "reference_interne": "<uuid>", "reference_operateur": "WV…", "statut": "succes"|"echec", "montant": 15655, "motif": "…" }
 *   en-tête X-Signature: sha256=<HMAC-SHA256 du corps brut avec taxe.paiement.simulation.secret_webhook>.
 */
class PasserelleSimulation implements Passerelle
{
    public function demanderPaiement(Paiement $paiement): array
    {
        return [
            'reference_operateur' => $paiement->operateur->prefixeReference().strtoupper(Str::random(10)),
            'instructions' => $paiement->operateur->consigne(),
            'lien_paiement' => null,
            'donnees' => ['passerelle' => 'simulation'],
        ];
    }

    public function verifierStatut(Paiement $paiement): ResultatOperateur
    {
        return new ResultatOperateur(ResultatOperateur::EN_ATTENTE, $paiement->uuid);
    }

    public function lireNotification(Request $request): ResultatOperateur
    {
        $brut = $request->getContent();
        $p = json_decode($brut, true) ?: [];
        $statut = in_array($p['statut'] ?? null, [ResultatOperateur::SUCCES, ResultatOperateur::ECHEC], true) ? $p['statut'] : null;

        return new ResultatOperateur(
            statut: $statut,
            referenceInterne: $p['reference_interne'] ?? null,
            referenceOperateur: $p['reference_operateur'] ?? null,
            montant: isset($p['montant']) ? (int) $p['montant'] : null,
            motif: $p['motif'] ?? null,
            donnees: $p ?: ['brut' => mb_substr($brut, 0, 5000)],
            signatureValide: $this->signatureValide($brut, (string) $request->header('X-Signature')),
            evenement: $p['statut'] ?? null,
        );
    }

    public function notificationAuthentique(ResultatOperateur $notification, Paiement $paiement): bool
    {
        return (bool) $notification->signatureValide;
    }

    public function verifierApresNotification(): bool
    {
        return false;
    }

    public function estSimulation(): bool
    {
        return true;
    }

    private function signatureValide(string $corps, string $entete): bool
    {
        $secret = config('taxe.paiement.simulation.secret_webhook');
        if (! $secret) {
            return ! app()->isProduction();
        }

        return hash_equals('sha256='.hash_hmac('sha256', $corps, $secret), $entete);
    }
}
