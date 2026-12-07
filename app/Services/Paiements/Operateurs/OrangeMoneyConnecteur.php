<?php

namespace App\Services\Paiements\Operateurs;

use App\Models\Paiement;
use App\Services\Paiements\ErreurOperateur;
use App\Services\Paiements\ResultatOperateur;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Orange Money — Web Payment (https://developer.orange.com/apis/om-webpay).
 *
 *  - POST /oauth/v3/token (client credentials) → jeton d'accès ;
 *  - POST /orange-money-webpay/{pays}/v1/webpayment → pay_token, payment_url, notif_token ;
 *    le client ouvre payment_url, saisit son numéro et confirme avec son code secret ;
 *  - notification sur notif_url : { status: SUCCESS|FAILED, notif_token, txnid } ;
 *    authentifiée en comparant notif_token à celui reçu à la création ;
 *  - POST /orange-money-webpay/{pays}/v1/transactionstatus { order_id, amount, pay_token } pour relire le statut.
 */
class OrangeMoneyConnecteur extends Connecteur
{
    protected function cle(): string
    {
        return 'orange_money';
    }

    public function verifierApresNotification(): bool
    {
        // Le notif_token authentifie déjà la notification ; on relit quand même le statut (montant inclus).
        return true;
    }

    public function demanderPaiement(Paiement $paiement): array
    {
        // order_id : court et unique (l'uuid du paiement sans tirets, tronqué).
        $orderId = strtoupper(substr(str_replace('-', '', $paiement->uuid), 0, 24));
        $retour = (string) config('taxe.paiement.url_retour');

        $r = $this->appeler('Orange Money (webpayment)', fn () => $this->client()->post($this->chemin('webpayment'), [
            'merchant_key' => $this->requis('cle_marchand'),
            'currency' => $this->config('devise', 'XOF'),
            'order_id' => $orderId,
            'amount' => $paiement->total,
            'return_url' => $retour.'?statut=succes&paiement='.$paiement->uuid,
            'cancel_url' => $retour.'?statut=annule&paiement='.$paiement->uuid,
            'notif_url' => $this->urlWebhook('orange_money', ['ref' => $paiement->uuid]),
            'lang' => 'fr',
            'reference' => mb_substr('Mairie '.($paiement->commune?->nom ?? ''), 0, 30),
        ]));

        $d = $r->json() ?? [];
        if (empty($d['pay_token']) || empty($d['payment_url']) || empty($d['notif_token'])) {
            throw new ErreurOperateur('Orange Money : réponse inattendue.', ['reponse' => $d]);
        }

        return [
            'reference_operateur' => $d['pay_token'],
            'instructions' => 'Ouvrez le lien Orange Money, saisissez votre numéro puis votre code secret pour confirmer.',
            'lien_paiement' => $d['payment_url'],
            'donnees' => [
                'passerelle' => 'orange_money',
                'order_id' => $orderId,
                'pay_token' => $d['pay_token'],
                // Comparé à la notification ; jamais renvoyé à l'application (voir PaiementResource).
                'notif_token' => $d['notif_token'],
            ],
        ];
    }

    public function verifierStatut(Paiement $paiement): ResultatOperateur
    {
        $r = $this->appeler('Orange Money (statut)', fn () => $this->client()->post($this->chemin('transactionstatus'), [
            'order_id' => $this->demande($paiement, 'order_id'),
            'amount' => $paiement->total,
            'pay_token' => $this->demande($paiement, 'pay_token') ?? $paiement->reference_operateur,
        ]));
        $s = $r->json() ?? [];

        $statut = match (strtoupper((string) ($s['status'] ?? ''))) {
            'SUCCESS' => ResultatOperateur::SUCCES,
            'FAILED', 'EXPIRED' => ResultatOperateur::ECHEC,
            default => ResultatOperateur::EN_ATTENTE, // INITIATED, PENDING
        };

        return new ResultatOperateur(
            statut: $statut,
            referenceInterne: $paiement->uuid,
            referenceOperateur: $s['txnid'] ?? null,
            // transactionstatus ne renvoie pas le montant : il fait partie de la requête et est contrôlé par Orange.
            montant: $statut === ResultatOperateur::SUCCES ? $paiement->total : null,
            motif: match (strtoupper((string) ($s['status'] ?? ''))) {
                'EXPIRED' => 'Lien Orange Money expiré sans paiement.',
                'FAILED' => 'Paiement Orange Money refusé.',
                default => null,
            },
            donnees: $s,
            evenement: 'verification',
        );
    }

    public function lireNotification(Request $request): ResultatOperateur
    {
        $p = json_decode($request->getContent(), true) ?: $request->post();

        return new ResultatOperateur(
            statut: null, // relu avec transactionstatus
            referenceInterne: $request->query('ref'),
            referenceOperateur: $p['txnid'] ?? null,
            // Les jetons ne sont pas conservés dans le journal.
            donnees: array_diff_key($p, ['notif_token' => 1]) + ['notif_token_recu' => isset($p['notif_token'])],
            signatureValide: null, // contrôlée avec le notif_token du paiement
            evenement: isset($p['status']) ? 'notification.'.strtolower((string) $p['status']) : 'notification',
            jeton: isset($p['notif_token']) ? (string) $p['notif_token'] : null,
        );
    }

    public function notificationAuthentique(ResultatOperateur $notification, Paiement $paiement): bool
    {
        $attendu = (string) $this->demande($paiement, 'notif_token');

        return $attendu !== '' && is_string($notification->jeton) && hash_equals($attendu, $notification->jeton);
    }

    // ------------------------------------------------------------------

    private function chemin(string $ressource): string
    {
        return '/orange-money-webpay/'.$this->config('pays', 'ci').'/v1/'.$ressource;
    }

    private function client()
    {
        return $this->http()->baseUrl(rtrim((string) $this->config('url'), '/'))->withToken($this->jeton());
    }

    private function jeton(): string
    {
        $autorisation = $this->config('en_tete_autorisation')
            ?: ($this->config('client_id') ? 'Basic '.base64_encode($this->config('client_id').':'.$this->requis('client_secret')) : null)
            ?: throw new ErreurOperateur('Configuration manquante : ORANGE_MONEY_CLIENT_ID / ORANGE_MONEY_CLIENT_SECRET (ou ORANGE_MONEY_AUTH_HEADER).');
        $cle = 'orange_money.jeton.'.md5($autorisation);

        if ($j = Cache::get($cle)) {
            return $j;
        }

        $r = $this->appeler('Orange Money (jeton)', fn () => $this->http()
            ->baseUrl(rtrim((string) $this->config('url'), '/'))
            ->withHeaders(['Authorization' => $autorisation])
            ->asForm()
            ->post('/oauth/v3/token', ['grant_type' => 'client_credentials']));

        $jeton = $r->json('access_token') ?? throw new ErreurOperateur('Orange Money : jeton absent de la réponse.');
        Cache::put($cle, $jeton, max((int) $r->json('expires_in', 3600) - 60, 60));

        return $jeton;
    }
}
