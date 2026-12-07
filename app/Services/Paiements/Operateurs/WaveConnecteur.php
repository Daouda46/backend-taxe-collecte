<?php

namespace App\Services\Paiements\Operateurs;

use App\Models\Paiement;
use App\Services\Paiements\ErreurOperateur;
use App\Services\Paiements\ResultatOperateur;
use Illuminate\Http\Request;

/**
 * Wave — Checkout API (https://docs.wave.com/checkout).
 *
 *  - POST /v1/checkout/sessions crée une session ; le client ouvre wave_launch_url
 *    (navigateur externe ou application Wave, pas une webview) et valide dans Wave.
 *  - Une session reste ouverte 30 minutes.
 *  - Webhooks (https://docs.wave.com/webhook) : checkout.session.completed / checkout.session.payment_failed,
 *    signés par l'en-tête Wave-Signature « t=<horodatage>,v1=<hex> » = HMAC-SHA256(secret, t + corps brut).
 *    Wave renvoie pendant 3 jours en cas d'échec ; un événement peut arriver en double ou dans le désordre.
 */
class WaveConnecteur extends Connecteur
{
    /** Écart maximal accepté entre l'horodatage signé et l'heure du serveur. */
    private const TOLERANCE_SECONDES = 300;

    protected function cle(): string
    {
        return 'wave';
    }

    public function demanderPaiement(Paiement $paiement): array
    {
        $retour = (string) config('taxe.paiement.url_retour');
        $corps = array_filter([
            'amount' => (string) $paiement->total,
            'currency' => 'XOF',
            'client_reference' => $paiement->uuid,
            'success_url' => $this->config('url_succes') ?: $retour.'?statut=succes&paiement='.$paiement->uuid,
            'error_url' => $this->config('url_erreur') ?: $retour.'?statut=erreur&paiement='.$paiement->uuid,
            'restrict_payer_mobile' => $this->config('restreindre_payeur') ? '+'.$this->msisdn($paiement->telephone_payeur) : null,
        ]);

        $r = $this->appeler('Wave (création de session)', fn () => $this->client()
            ->withHeaders(['Idempotency-Key' => $paiement->uuid])
            ->post('/v1/checkout/sessions', $corps));

        $session = $r->json();
        if (empty($session['id']) || empty($session['wave_launch_url'])) {
            throw new ErreurOperateur('Wave : réponse inattendue.', ['reponse' => $session]);
        }

        return [
            'reference_operateur' => $session['id'],
            'instructions' => 'Ouvrez le lien Wave pour valider le paiement dans votre application Wave.',
            'lien_paiement' => $session['wave_launch_url'],
            'donnees' => [
                'passerelle' => 'wave',
                'session_id' => $session['id'],
                'expire_le' => $session['when_expires'] ?? null,
            ],
        ];
    }

    public function verifierStatut(Paiement $paiement): ResultatOperateur
    {
        $id = $this->demande($paiement, 'session_id') ?? $paiement->reference_operateur;
        $s = $this->appeler('Wave (statut)', fn () => $this->client()->get('/v1/checkout/sessions/'.rawurlencode((string) $id)))->json();

        return $this->depuisSession($s, 'verification');
    }

    public function lireNotification(Request $request): ResultatOperateur
    {
        $brut = $request->getContent();
        $evt = json_decode($brut, true) ?: [];
        $type = $evt['type'] ?? null;

        if (! $this->signatureValide($brut, (string) $request->header('Wave-Signature'))) {
            return ResultatOperateur::signatureInvalide($evt ?: ['brut' => mb_substr($brut, 0, 5000)], $type);
        }

        $session = $evt['data'] ?? [];

        return match ($type) {
            'checkout.session.completed', 'checkout.session.payment_failed' => $this->depuisSession($session, $type, $evt),
            // Autres événements (b2b, merchant…) : journalisés et ignorés.
            default => new ResultatOperateur(null, $session['client_reference'] ?? null, donnees: $evt, evenement: $type),
        };
    }

    // ------------------------------------------------------------------

    private function client()
    {
        return $this->http()
            ->baseUrl(rtrim((string) $this->config('url'), '/'))
            ->withToken($this->requis('cle_api'));
    }

    private function depuisSession(array $s, string $evenement, ?array $brut = null): ResultatOperateur
    {
        $statut = match (true) {
            ($s['payment_status'] ?? null) === 'succeeded' => ResultatOperateur::SUCCES,
            $evenement === 'checkout.session.payment_failed',
            ($s['payment_status'] ?? null) === 'cancelled',
            ($s['checkout_status'] ?? null) === 'expired' => ResultatOperateur::ECHEC,
            default => ResultatOperateur::EN_ATTENTE,
        };

        return new ResultatOperateur(
            statut: $statut,
            referenceInterne: $s['client_reference'] ?? null,
            referenceOperateur: $s['transaction_id'] ?? $s['id'] ?? null,
            montant: isset($s['amount']) ? (int) round((float) $s['amount']) : null,
            motif: $statut === ResultatOperateur::ECHEC
                ? ($s['last_payment_error']['message'] ?? (($s['checkout_status'] ?? null) === 'expired' ? 'Session Wave expirée.' : 'Paiement Wave non abouti.'))
                : null,
            donnees: $brut ?? $s,
            evenement: $evenement,
        );
    }

    private function signatureValide(string $corps, string $entete): bool
    {
        $secret = $this->config('secret_webhook');
        if (! $secret || $entete === '') {
            return false;
        }

        $horodatage = null;
        $signatures = [];
        foreach (explode(',', $entete) as $partie) {
            [$k, $v] = array_pad(explode('=', trim($partie), 2), 2, '');
            if ($k === 't') {
                $horodatage = $v;
            } elseif ($k === 'v1') {
                $signatures[] = $v;
            }
        }
        if (! ctype_digit((string) $horodatage) || abs(now()->getTimestamp() - (int) $horodatage) > self::TOLERANCE_SECONDES) {
            return false;
        }

        $attendue = hash_hmac('sha256', $horodatage.$corps, $secret);
        foreach ($signatures as $s) {
            if (hash_equals($attendue, $s)) {
                return true;
            }
        }

        return false;
    }
}
