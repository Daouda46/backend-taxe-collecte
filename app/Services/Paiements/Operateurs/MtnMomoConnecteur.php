<?php

namespace App\Services\Paiements\Operateurs;

use App\Models\Paiement;
use App\Services\Paiements\ErreurOperateur;
use App\Services\Paiements\ResultatOperateur;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * MTN MoMo — produit « Collection », request to pay (https://momodeveloper.mtn.com).
 *
 *  - POST /collection/token/ (Basic api_user:api_key + Ocp-Apim-Subscription-Key) → jeton valable 1 h ;
 *  - POST /collection/v1_0/requesttopay (X-Reference-Id = UUID v4 choisi par nous) → 202,
 *    le client reçoit un push USSD et saisit son code PIN ;
 *  - GET  /collection/v1_0/requesttopay/{X-Reference-Id} → PENDING | SUCCESSFUL | FAILED.
 *  - Le rappel (X-Callback-Url) n'est pas signé : on relit toujours le statut avant de confirmer.
 */
class MtnMomoConnecteur extends Connecteur
{
    protected function cle(): string
    {
        return 'mtn_momo';
    }

    public function verifierApresNotification(): bool
    {
        return true;
    }

    public function demanderPaiement(Paiement $paiement): array
    {
        // L'uuid du paiement sert de X-Reference-Id (MTN exige un UUID v4).
        $referenceId = Str::isUuid($paiement->uuid, 4) ? $paiement->uuid : (string) Str::uuid();
        $callback = $this->config('url_callback') ?: $this->urlWebhook('mtn_momo');

        $this->appeler('MTN MoMo (request to pay)', fn () => $this->client()
            ->withHeaders(array_filter([
                'X-Reference-Id' => $referenceId,
                // MTN n'accepte que des rappels HTTPS vers l'hôte déclaré.
                'X-Callback-Url' => str_starts_with($callback, 'https://') ? $callback : null,
            ]))
            ->post('/collection/v1_0/requesttopay', [
                'amount' => (string) $paiement->total,
                'currency' => $this->config('devise', 'XOF'),
                'externalId' => $paiement->uuid,
                'payer' => ['partyIdType' => 'MSISDN', 'partyId' => $this->msisdn($paiement->telephone_payeur)],
                'payerMessage' => mb_substr('Taxes '.$paiement->etablissement?->code, 0, 160),
                'payeeNote' => mb_substr('Paiement '.$paiement->uuid, 0, 160),
            ]));

        return [
            'reference_operateur' => $referenceId,
            'instructions' => $paiement->operateur->consigne(),
            'lien_paiement' => null,
            'donnees' => ['passerelle' => 'mtn_momo', 'reference_id' => $referenceId],
        ];
    }

    public function verifierStatut(Paiement $paiement): ResultatOperateur
    {
        $ref = $this->demande($paiement, 'reference_id') ?? $paiement->uuid;
        $r = $this->appeler('MTN MoMo (statut)', fn () => $this->client()->get('/collection/v1_0/requesttopay/'.rawurlencode($ref)));

        return $this->depuisStatut($r->json() ?? [], 'verification', $paiement->uuid);
    }

    public function lireNotification(Request $request): ResultatOperateur
    {
        $p = json_decode($request->getContent(), true) ?: [];

        // Non signé : sert uniquement à retrouver le paiement ; le statut est relu chez MTN.
        return new ResultatOperateur(
            statut: null,
            referenceInterne: $p['externalId'] ?? null,
            referenceOperateur: $p['financialTransactionId'] ?? null,
            donnees: $p,
            evenement: isset($p['status']) ? 'callback.'.strtolower((string) $p['status']) : 'callback',
        );
    }

    // ------------------------------------------------------------------

    private function depuisStatut(array $s, string $evenement, ?string $uuid = null): ResultatOperateur
    {
        $statut = match (strtoupper((string) ($s['status'] ?? ''))) {
            'SUCCESSFUL' => ResultatOperateur::SUCCES,
            'FAILED', 'REJECTED', 'TIMEOUT', 'EXPIRED' => ResultatOperateur::ECHEC,
            default => ResultatOperateur::EN_ATTENTE,
        };
        $raison = $s['reason'] ?? null;
        $raison = is_array($raison) ? ($raison['message'] ?? $raison['code'] ?? null) : $raison;

        return new ResultatOperateur(
            statut: $statut,
            referenceInterne: $s['externalId'] ?? $uuid,
            referenceOperateur: $s['financialTransactionId'] ?? null,
            montant: isset($s['amount']) ? (int) round((float) $s['amount']) : null,
            motif: $statut === ResultatOperateur::ECHEC ? $this->motif((string) $raison) : null,
            donnees: $s,
            evenement: $evenement,
        );
    }

    private function motif(string $raison): string
    {
        return match ($raison) {
            'NOT_ENOUGH_FUNDS' => 'Solde MTN MoMo insuffisant.',
            'APPROVAL_REJECTED' => 'Paiement refusé sur le téléphone.',
            'EXPIRED' => 'Demande MTN MoMo expirée sans validation.',
            'PAYER_NOT_FOUND' => 'Numéro MTN MoMo introuvable.',
            'PAYER_LIMIT_REACHED' => 'Plafond MTN MoMo du payeur atteint.',
            '' => 'Paiement MTN MoMo non abouti.',
            default => 'Paiement MTN MoMo non abouti ('.$raison.').',
        };
    }

    private function client()
    {
        return $this->http()
            ->baseUrl(rtrim((string) $this->config('url'), '/'))
            ->withToken($this->jeton())
            ->withHeaders([
                'X-Target-Environment' => $this->config('environnement', 'sandbox'),
                'Ocp-Apim-Subscription-Key' => $this->requis('cle_abonnement'),
            ]);
    }

    /** Jeton OAuth mis en cache (1 h chez MTN, renouvelé une minute avant). */
    private function jeton(): string
    {
        $user = $this->requis('api_user');
        $cle = 'mtn_momo.jeton.'.md5($user.$this->config('url'));

        if ($j = Cache::get($cle)) {
            return $j;
        }

        $r = $this->appeler('MTN MoMo (jeton)', fn () => $this->http()
            ->baseUrl(rtrim((string) $this->config('url'), '/'))
            ->withBasicAuth($user, $this->requis('api_key'))
            ->withHeaders(['Ocp-Apim-Subscription-Key' => $this->requis('cle_abonnement')])
            ->post('/collection/token/'));

        $jeton = $r->json('access_token') ?? throw new ErreurOperateur('MTN MoMo : jeton absent de la réponse.');
        Cache::put($cle, $jeton, max((int) $r->json('expires_in', 3600) - 60, 60));

        return $jeton;
    }
}
