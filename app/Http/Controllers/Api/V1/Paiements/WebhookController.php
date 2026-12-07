<?php

namespace App\Http\Controllers\Api\V1\Paiements;

use App\Enums\Operateur;
use App\Http\Controllers\Controller;
use App\Models\Paiement;
use App\Models\WebhookOperateur;
use App\Services\Paiements\ErreurOperateur;
use App\Services\Paiements\PaiementService;
use App\Services\Paiements\Passerelles;
use App\Services\Paiements\ResultatOperateur;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST|PUT /webhooks/{operateur} — notification de Wave, MTN MoMo, Orange Money ou Moov Money,
 * dans le format natif de l'opérateur (lu par son connecteur) :
 *  - wave         : événement Checkout signé (en-tête Wave-Signature) ;
 *  - mtn_momo     : rappel du request to pay (non signé → statut relu chez MTN) ;
 *  - orange_money : { status, notif_token, txnid } sur notif_url?ref=<uuid> (jeton comparé, statut relu) ;
 *  - moov_money   : rappel éventuel (statut relu chez Moov).
 * En simulation, format normalisé signé par X-Signature (voir PasserelleSimulation).
 *
 * Tout webhook est journalisé (webhooks_operateur). On répond 200 dès qu'il est traité ou ignoré
 * pour éviter les renvois inutiles ; 401 si l'authenticité n'est pas établie.
 */
class WebhookController extends Controller
{
    public function __invoke(Request $request, string $operateur, Passerelles $passerelles, PaiementService $paiements): JsonResponse
    {
        $op = Operateur::tryFrom($operateur);
        abort_unless($op?->estMobileMoney(), 404);

        $passerelle = $passerelles->pour($op);
        $n = $passerelle->lireNotification($request);

        $journal = WebhookOperateur::create([
            'operateur' => $op->value,
            'reference' => mb_substr((string) ($n->referenceInterne ?? $n->referenceOperateur), 0, 100) ?: null,
            'evenement' => $n->evenement ? mb_substr($n->evenement, 0, 60) : null,
            'payload' => $n->donnees ?: ['vide' => true],
            'signature_valide' => (bool) $n->signatureValide,
            'recu_at' => now(),
        ]);

        if ($n->signatureValide === false) {
            $journal->update(['erreur' => 'Signature invalide']);

            return response()->json(['message' => 'Signature invalide.'], 401);
        }

        $paiement = $this->trouver($op, $n);
        if (! $paiement) {
            $journal->update(['erreur' => 'Paiement inconnu', 'traite' => true]);

            return response()->json(['message' => 'Paiement inconnu.'], $n->signatureValide === null ? 401 : 200);
        }
        $journal->update(['paiement_id' => $paiement->id]);

        if (! $passerelle->notificationAuthentique($n, $paiement)) {
            $journal->update(['signature_valide' => false, 'erreur' => 'Jeton de notification invalide']);

            return response()->json(['message' => 'Notification non authentifiée.'], 401);
        }
        $journal->update(['signature_valide' => true]);

        $resultat = $n;
        if ($passerelle->verifierApresNotification()) {
            try {
                $resultat = $passerelle->verifierStatut($paiement);
            } catch (ErreurOperateur $e) {
                report($e);
                // La commande paiements:verifier réessaiera.
                $journal->update(['erreur' => mb_substr('Vérification impossible : '.$e->getMessage(), 0, 255), 'traite' => true]);

                return response()->json(['message' => 'Reçu, vérification reportée.']);
            }
        }

        $issue = $paiements->appliquer($paiement, $resultat);
        $journal->update([
            'traite' => true,
            'erreur' => match ($issue) {
                'montant_incoherent' => 'Montant différent : '.($resultat->montant ?? '?').' au lieu de '.$paiement->total,
                'ignore' => $resultat->statut === null ? 'Événement ignoré' : null,
                default => null,
            },
        ]);

        return response()->json([
            'message' => $issue === 'montant_incoherent' ? 'Montant incohérent, paiement non confirmé.' : 'OK',
            'statut' => $paiement->fresh()->statut->value,
        ]);
    }

    private function trouver(Operateur $op, ResultatOperateur $n): ?Paiement
    {
        $q = Paiement::where('operateur', $op);
        if ($n->referenceInterne) {
            return (clone $q)->where('uuid', $n->referenceInterne)->first();
        }
        if ($n->referenceOperateur) {
            return (clone $q)->where('reference_operateur', $n->referenceOperateur)->first();
        }

        return null;
    }
}
