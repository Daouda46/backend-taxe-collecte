<?php

namespace Tests\Feature\Api;

use App\Enums\Frequence;
use App\Models\Activite;
use App\Models\Commune;
use App\Models\Contribuable;
use App\Models\Etablissement;
use App\Models\Paiement;
use App\Models\Quartier;
use App\Models\Taxe;
use App\Models\WebhookOperateur;
use App\Services\Echeances\Periodes;
use Database\Seeders\ComptesTestSeeder;
use Database\Seeders\MairieSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as RequeteHttp;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Connecteurs directs (réponses des opérateurs simulées avec Http::fake).
 * Même situation que PaiementTest : 15 500 FCFA dus ; total Wave 15 655 (1 %), autres 15 733 (1,5 %).
 */
class OperateursPaiementTest extends TestCase
{
    use RefreshDatabase;

    private Etablissement $etab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-07 10:00');
        $this->seed([MairieSeeder::class, ComptesTestSeeder::class]);

        config([
            'taxe.paiement.mode' => 'direct',
            'taxe.paiement.url_webhooks' => 'https://api.mairie.test/api/v1/webhooks',
            'taxe.paiement.url_retour' => 'https://mairie.test/paiement/retour',
            'taxe.paiement.operateurs.wave' => [
                'url' => 'https://api.wave.com', 'cle_api' => 'wave_ci_prod_test', 'secret_webhook' => 'wave_ci_WHS_test',
                'restreindre_payeur' => true,
            ],
            'taxe.paiement.operateurs.mtn_momo' => [
                'url' => 'https://proxy.momoapi.mtn.com', 'environnement' => 'mtncotedivoire', 'cle_abonnement' => 'sub-key',
                'api_user' => 'api-user', 'api_key' => 'api-key', 'devise' => 'XOF',
            ],
            'taxe.paiement.operateurs.orange_money' => [
                'url' => 'https://api.orange.com', 'pays' => 'ci', 'client_id' => 'cid', 'client_secret' => 'csecret',
                'cle_marchand' => 'mkey', 'devise' => 'XOF',
            ],
            'taxe.paiement.operateurs.moov_money' => [
                'url' => 'https://moov.test/MerchantPaymentWS', 'espace_noms' => 'http://api.merchant.tlc.com/', 'jeton' => 'jeton-moov', 'frais' => 0,
            ],
        ]);

        $this->etab = Etablissement::create([
            'commune_id' => Commune::firstWhere('code', 'KRG')->id,
            'code' => 'ETB-KRG-09001',
            'activite_id' => Activite::firstWhere('code', 'boutique.alimentation-generale')->id,
            'quartier_id' => Quartier::firstWhere('code', 'commerce')->id,
            'lat' => 9.4585, 'lng' => -5.6305,
            'contribuable_id' => Contribuable::firstWhere('telephone', '0707070707')->id,
            'proprietaire_nom' => 'Coulibaly Awa', 'proprietaire_tel' => '0707070707',
            'date_recensement' => '2026-09-01',
        ]);
        $a = $this->etab->assujettissements()->create([
            'taxe_id' => Taxe::firstWhere('code', 'TFPCA')->id, 'frequence' => Frequence::Mensuelle, 'date_debut' => '2026-09-01',
        ]);
        $p = Periodes::depuisCle('M:2026-09');
        $a->periodesPayees()->create(['cle_periode' => $p->cle, 'date_debut' => $p->debut, 'date_fin' => $p->fin, 'montant' => 5000]);
    }

    // ------------------------------------------------------------------

    private function payer(string $operateur)
    {
        $this->app['auth']->forgetGuards();
        $jeton = Contribuable::firstWhere('telephone', '0707070707')->createToken('t', ['contribuable'])->plainTextToken;

        return $this->withToken($jeton)->postJson('/api/v1/contribuable/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => $operateur,
        ]);
    }

    private function consulter(string $uuid)
    {
        $this->app['auth']->forgetGuards();
        $jeton = Contribuable::firstWhere('telephone', '0707070707')->createToken('t', ['contribuable'])->plainTextToken;

        return $this->withToken($jeton)->getJson("/api/v1/paiements/$uuid");
    }

    private function notifier(string $operateur, string $corps, array $entetes = [], string $methode = 'POST', string $query = '')
    {
        $this->app['auth']->forgetGuards();
        $serveur = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($entetes as $k => $v) {
            $serveur['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->withoutToken()->call($methode, "/api/v1/webhooks/$operateur$query", [], [], [], $serveur, $corps);
    }

    private function statut(string $uuid): string
    {
        return Paiement::firstWhere('uuid', $uuid)->statut->value;
    }

    // ----- Wave ------------------------------------------------------------

    private function sessionWave(string $uuid, array $plus = []): array
    {
        return $plus + [
            'id' => 'cos-18qq25rgr100a', 'amount' => '15655', 'currency' => 'XOF', 'client_reference' => $uuid,
            'checkout_status' => 'open', 'payment_status' => 'processing',
            'wave_launch_url' => 'https://pay.wave.com/c/cos-18qq25rgr100a?a=15655&c=XOF&m=Mairie',
            'when_expires' => '2026-12-07T10:30:00Z',
        ];
    }

    private function fakeWave(): void
    {
        Http::fake(['api.wave.com/v1/checkout/sessions' => fn (RequeteHttp $r) => Http::response($this->sessionWave($r['client_reference']))]);
    }

    private function evenementWave(string $type, array $session, ?int $horodatage = null, string $secret = 'wave_ci_WHS_test'): array
    {
        $corps = json_encode(['id' => 'EV_QvEZuDSQbLdI', 'type' => $type, 'data' => $session]);
        $t = $horodatage ?? now()->getTimestamp();

        return [$corps, ['Wave-Signature' => "t=$t,v1=".hash_hmac('sha256', $t.$corps, $secret)]];
    }

    public function test_wave_cree_une_session_checkout_et_renvoie_le_lien(): void
    {
        $this->fakeWave();

        $r = $this->payer('wave')->assertCreated()
            ->assertJsonPath('data.statut', 'en_attente')
            ->assertJsonPath('data.reference_operateur', 'cos-18qq25rgr100a')
            ->assertJsonPath('lien_paiement', 'https://pay.wave.com/c/cos-18qq25rgr100a?a=15655&c=XOF&m=Mairie');
        $uuid = $r->json('data.uuid');

        Http::assertSent(fn (RequeteHttp $q) => $q->url() === 'https://api.wave.com/v1/checkout/sessions'
            && $q->hasHeader('Authorization', 'Bearer wave_ci_prod_test')
            && $q->hasHeader('Idempotency-Key', $uuid)
            && $q['amount'] === '15655' && $q['currency'] === 'XOF' && $q['client_reference'] === $uuid
            && $q['restrict_payer_mobile'] === '+2250707070707'
            && str_starts_with($q['success_url'], 'https://mairie.test/paiement/retour'));
    }

    public function test_webhook_wave_signe_confirme_le_paiement(): void
    {
        $this->fakeWave();
        $uuid = $this->payer('wave')->json('data.uuid');

        [$corps, $entetes] = $this->evenementWave('checkout.session.completed', $this->sessionWave($uuid, [
            'checkout_status' => 'complete', 'payment_status' => 'succeeded', 'transaction_id' => 'TCN7HTQC5TJ5ULLCMS',
        ]));
        $this->notifier('wave', $corps, $entetes)->assertOk()->assertJson(['statut' => 'confirme']);

        $this->consulter($uuid)->assertJsonPath('data.statut', 'confirme')
            ->assertJsonPath('data.reference_operateur', 'TCN7HTQC5TJ5ULLCMS')
            ->assertJsonPath('data.numero_recu', 'KRG-2026-004821');

        // Wave renvoie parfois le même événement : pas de doublon.
        $this->notifier('wave', $corps, $entetes)->assertOk();
        $this->assertDatabaseCount('periodes_payees', 4);
    }

    public function test_webhook_wave_mal_signe_ou_trop_ancien_refuse(): void
    {
        $this->fakeWave();
        $uuid = $this->payer('wave')->json('data.uuid');
        $session = $this->sessionWave($uuid, ['payment_status' => 'succeeded', 'transaction_id' => 'T1']);

        [$corps, $entetes] = $this->evenementWave('checkout.session.completed', $session, secret: 'autre-secret');
        $this->notifier('wave', $corps, $entetes)->assertUnauthorized();

        [$corps, $entetes] = $this->evenementWave('checkout.session.completed', $session, now()->subMinutes(10)->getTimestamp());
        $this->notifier('wave', $corps, $entetes)->assertUnauthorized();

        $this->notifier('wave', $corps)->assertUnauthorized(); // sans en-tête

        $this->assertSame('en_attente', $this->statut($uuid));
        $this->assertDatabaseHas('webhooks_operateur', ['operateur' => 'wave', 'signature_valide' => false, 'evenement' => 'checkout.session.completed']);
    }

    public function test_webhook_wave_echec_et_montant_incoherent(): void
    {
        $this->fakeWave();
        $a = $this->payer('wave')->json('data.uuid');
        $b = $this->payer('wave')->json('data.uuid');

        [$corps, $entetes] = $this->evenementWave('checkout.session.payment_failed', $this->sessionWave($a, [
            'last_payment_error' => ['code' => 'insufficient-funds', 'message' => 'Solde insuffisant'],
        ]));
        $this->notifier('wave', $corps, $entetes)->assertOk()->assertJson(['statut' => 'echoue']);
        $this->assertSame('Solde insuffisant', Paiement::firstWhere('uuid', $a)->motif_echec);

        [$corps, $entetes] = $this->evenementWave('checkout.session.completed', $this->sessionWave($b, [
            'amount' => '100', 'payment_status' => 'succeeded',
        ]));
        $this->notifier('wave', $corps, $entetes)->assertOk()->assertJson(['statut' => 'en_attente']);
        $this->assertDatabaseHas('journal_audit', ['action' => 'paiement.montant_incoherent']);
    }

    public function test_expiration_verifie_d_abord_chez_wave(): void
    {
        $this->fakeWave();
        $uuid = $this->payer('wave')->json('data.uuid');

        Http::fake(['api.wave.com/v1/checkout/sessions/*' => Http::response($this->sessionWave($uuid, [
            'checkout_status' => 'complete', 'payment_status' => 'succeeded', 'transaction_id' => 'TLATE',
        ]))]);
        $this->travel(40)->minutes();
        $this->artisan('paiements:expirer')->expectsOutput('0 paiement(s) expiré(s).');

        $this->assertSame('confirme', $this->statut($uuid));
        Http::assertSent(fn (RequeteHttp $q) => $q->method() === 'GET' && $q->url() === 'https://api.wave.com/v1/checkout/sessions/cos-18qq25rgr100a');
    }

    // ----- MTN MoMo --------------------------------------------------------

    /** Réponses successives de GET requesttopay/{id}. */
    private array $statutsMtn = [];

    private function fakeMtn(array ...$statuts): void
    {
        $this->statutsMtn = $statuts;
        if ($this->mtnFake) {
            return;
        }
        $this->mtnFake = true;
        Http::fake([
            'proxy.momoapi.mtn.com/collection/token/' => Http::response(['access_token' => 'jeton-mtn', 'token_type' => 'access_token', 'expires_in' => 3600]),
            'proxy.momoapi.mtn.com/collection/v1_0/requesttopay' => Http::response('', 202),
            'proxy.momoapi.mtn.com/collection/v1_0/requesttopay/*' => fn () => Http::response(array_shift($this->statutsMtn) ?? ['status' => 'PENDING']),
        ]);
    }

    private bool $mtnFake = false;

    private function statutMtn(string $uuid, string $statut, array $plus = []): array
    {
        return $plus + [
            'amount' => '15733', 'currency' => 'XOF', 'externalId' => $uuid,
            'payer' => ['partyIdType' => 'MSISDN', 'partyId' => '2250707070707'], 'status' => $statut,
        ];
    }

    public function test_mtn_envoie_un_request_to_pay(): void
    {
        $this->fakeMtn();
        $uuid = $this->payer('mtn_momo')->assertCreated()->assertJsonPath('data.statut', 'en_attente')->json('data.uuid');

        Http::assertSent(fn (RequeteHttp $q) => $q->url() === 'https://proxy.momoapi.mtn.com/collection/token/'
            && $q->hasHeader('Authorization', 'Basic '.base64_encode('api-user:api-key'))
            && $q->hasHeader('Ocp-Apim-Subscription-Key', 'sub-key'));
        Http::assertSent(fn (RequeteHttp $q) => $q->url() === 'https://proxy.momoapi.mtn.com/collection/v1_0/requesttopay'
            && $q->hasHeader('Authorization', 'Bearer jeton-mtn')
            && $q->hasHeader('X-Reference-Id', $uuid)
            && $q->hasHeader('X-Target-Environment', 'mtncotedivoire')
            && $q->hasHeader('X-Callback-Url', 'https://api.mairie.test/api/v1/webhooks/mtn_momo')
            && $q['amount'] === '15733' && $q['currency'] === 'XOF' && $q['externalId'] === $uuid
            && $q['payer'] === ['partyIdType' => 'MSISDN', 'partyId' => '2250707070707']);
    }

    public function test_rappel_mtn_non_signe_est_toujours_reverifie(): void
    {
        $this->fakeMtn();
        $uuid = $this->payer('mtn_momo')->json('data.uuid');

        // Un faux rappel « SUCCESSFUL » alors que MTN répond encore PENDING : rien n'est confirmé.
        $this->fakeMtn($this->statutMtn($uuid, 'PENDING'), $this->statutMtn($uuid, 'SUCCESSFUL', ['financialTransactionId' => '363440463']));
        $faux = json_encode($this->statutMtn($uuid, 'SUCCESSFUL', ['financialTransactionId' => 'FAUX']));
        $this->notifier('mtn_momo', $faux, methode: 'PUT')->assertOk()->assertJson(['statut' => 'en_attente']);
        $this->assertSame('en_attente', $this->statut($uuid));

        // Vrai rappel : MTN confirme.
        $this->notifier('mtn_momo', $faux)->assertOk()->assertJson(['statut' => 'confirme']);
        $this->assertSame('363440463', Paiement::firstWhere('uuid', $uuid)->reference_operateur);
    }

    public function test_mtn_solde_insuffisant(): void
    {
        $this->fakeMtn();
        $uuid = $this->payer('mtn_momo')->json('data.uuid');
        $this->fakeMtn($this->statutMtn($uuid, 'FAILED', ['reason' => 'NOT_ENOUGH_FUNDS']));

        $this->notifier('mtn_momo', json_encode(['externalId' => $uuid, 'status' => 'FAILED']))->assertOk();
        $this->assertSame('echoue', $this->statut($uuid));
        $this->assertSame('Solde MTN MoMo insuffisant.', Paiement::firstWhere('uuid', $uuid)->motif_echec);
    }

    public function test_le_suivi_par_l_application_relit_le_statut_chez_l_operateur(): void
    {
        $this->fakeMtn();
        $uuid = $this->payer('mtn_momo')->json('data.uuid');
        $this->fakeMtn($this->statutMtn($uuid, 'SUCCESSFUL', ['financialTransactionId' => '99']));

        $this->consulter($uuid)->assertOk()->assertJsonPath('data.statut', 'confirme');
    }

    // ----- Orange Money ----------------------------------------------------

    private function fakeOrange(string $statut = 'INITIATED'): void
    {
        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::response(['token_type' => 'Bearer', 'access_token' => 'jeton-om', 'expires_in' => 7776000]),
            'api.orange.com/orange-money-webpay/ci/v1/webpayment' => Http::response([
                'status' => 201, 'message' => 'OK',
                'pay_token' => 'v1p8a0b6c4d2e0f',
                'payment_url' => 'https://webpayment.orange-money.com/payment/pay_token/v1p8a0b6c4d2e0f',
                'notif_token' => 'dd497bda3b250e536186fc0663f32f40',
            ], 201),
            'api.orange.com/orange-money-webpay/ci/v1/transactionstatus' => Http::response([
                'status' => $statut, 'order_id' => 'X', 'txnid' => 'MP201207.1000.A12345',
            ]),
        ]);
    }

    public function test_orange_money_webpayment_puis_notification_authentifiee(): void
    {
        $this->fakeOrange('SUCCESS');
        $uuid = $this->payer('orange_money')->assertCreated()
            ->assertJsonPath('lien_paiement', 'https://webpayment.orange-money.com/payment/pay_token/v1p8a0b6c4d2e0f')
            ->json('data.uuid');

        Http::assertSent(fn (RequeteHttp $q) => $q->url() === 'https://api.orange.com/oauth/v3/token'
            && $q->hasHeader('Authorization', 'Basic '.base64_encode('cid:csecret')) && $q['grant_type'] === 'client_credentials');
        Http::assertSent(fn (RequeteHttp $q) => $q->url() === 'https://api.orange.com/orange-money-webpay/ci/v1/webpayment'
            && $q['merchant_key'] === 'mkey' && $q['amount'] === 15733 && $q['currency'] === 'XOF'
            && $q['notif_url'] === "https://api.mairie.test/api/v1/webhooks/orange_money?ref=$uuid");

        // Mauvais notif_token : refusé.
        $this->notifier('orange_money', json_encode(['status' => 'SUCCESS', 'notif_token' => 'faux', 'txnid' => 'X']), query: "?ref=$uuid")
            ->assertUnauthorized();
        $this->assertSame('en_attente', $this->statut($uuid));

        $this->notifier('orange_money', json_encode([
            'status' => 'SUCCESS', 'notif_token' => 'dd497bda3b250e536186fc0663f32f40', 'txnid' => 'MP201207.1000.A12345',
        ]), query: "?ref=$uuid")->assertOk()->assertJson(['statut' => 'confirme']);

        $this->assertSame('MP201207.1000.A12345', Paiement::firstWhere('uuid', $uuid)->reference_operateur);
        Http::assertSent(fn (RequeteHttp $q) => str_ends_with($q->url(), '/transactionstatus') && $q['pay_token'] === 'v1p8a0b6c4d2e0f');
        // Le jeton n'est jamais écrit dans le journal des webhooks.
        $this->assertStringNotContainsString('dd497bda', json_encode(WebhookOperateur::pluck('payload')));
    }

    // ----- Moov Money ------------------------------------------------------

    private function reponseMoov(string $operation, string $statut, string $description = 'SUCCESS'): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><S:Envelope xmlns:S="http://schemas.xmlsoap.org/soap/envelope/"><S:Body>'
            ."<ns2:{$operation}Response xmlns:ns2=\"http://api.merchant.tlc.com/\"><return>"
            ."<description>$description</description><referenceid>20261207100000ABC</referenceid><status>$statut</status><transid>MV12345</transid>"
            ."</return></ns2:{$operation}Response></S:Body></S:Envelope>";
    }

    public function test_moov_push_ussd_puis_verification_planifiee(): void
    {
        Http::fake(['moov.test/*' => Http::sequence()
            ->push($this->reponseMoov('pushWithPendingTransaction', '0'))
            ->push($this->reponseMoov('getTransactionStatus', '100', 'PENDING'))
            ->push($this->reponseMoov('getTransactionStatus', '0'))]);

        $uuid = $this->payer('moov_money')->assertCreated()->assertJsonPath('data.reference_operateur', '20261207100000ABC')->json('data.uuid');
        Http::assertSent(fn (RequeteHttp $q) => str_contains($q->body(), '<api:pushWithPendingTransaction>')
            && str_contains($q->body(), '<token>jeton-moov</token>')
            && str_contains($q->body(), '<msisdn>2250707070707</msisdn>')
            && str_contains($q->body(), '<amount>15733</amount>')
            && str_contains($q->body(), "<externaldata1>$uuid</externaldata1>"));

        $this->travel(2)->minutes();
        $this->artisan('paiements:verifier')->expectsOutput('en_attente : 1');
        $this->artisan('paiements:verifier')->expectsOutput('confirme : 1');
        $this->assertSame('confirme', $this->statut($uuid));
        $this->assertSame('MV12345', Paiement::firstWhere('uuid', $uuid)->reference_operateur);
    }

    // ----- Commun ----------------------------------------------------------

    public function test_operateur_injoignable_a_l_initiation(): void
    {
        Http::fake(['api.wave.com/*' => Http::response(['code' => 'internal-server-error'], 500)]);

        $this->payer('wave')->assertStatus(502)->assertJsonPath('code', 'operateur_indisponible');
        $this->assertSame('echoue', Paiement::first()->statut->value);
    }

    public function test_un_operateur_peut_rester_en_simulation(): void
    {
        config(['taxe.paiement.operateurs.wave.mode' => 'simulation']);
        Http::fake();

        $this->payer('wave')->assertCreated()->assertJsonPath('lien_paiement', null);
        Http::assertNothingSent();
    }
}
