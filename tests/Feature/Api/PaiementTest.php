<?php

namespace Tests\Feature\Api;

use App\Enums\Frequence;
use App\Models\Activite;
use App\Models\Agent;
use App\Models\ClotureCaisse;
use App\Models\Commune;
use App\Models\Contribuable;
use App\Models\Etablissement;
use App\Models\NotificationContribuable;
use App\Models\Paiement;
use App\Models\PeriodePayee;
use App\Models\Quartier;
use App\Models\Taxe;
use App\Services\Echeances\Periodes;
use Database\Seeders\ComptesTestSeeder;
use Database\Seeders\MairieSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lundi 7 décembre 2026 : TFPCA (5 000 / mois) depuis septembre, septembre payé.
 * Dû : octobre (+500 de pénalité), novembre, décembre = 15 500 FCFA.
 */
class PaiementTest extends TestCase
{
    use RefreshDatabase;

    private Etablissement $etab;

    private const SECRET = 'secret-wave-test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-07 10:00');
        $this->seed([MairieSeeder::class, ComptesTestSeeder::class]);
        config(['taxe.paiement.simulation.secret_webhook' => self::SECRET]);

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

    private function contribuable(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken(Contribuable::firstWhere('telephone', '0707070707')->createToken('t', ['contribuable'])->plainTextToken);
    }

    private function agent(string $matricule = 'AGT-0012'): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken(Agent::firstWhere('matricule', $matricule)->createToken('t', ['agent'])->plainTextToken);
    }

    private function webhook(array $donnees, ?string $secret = self::SECRET, string $operateur = 'wave')
    {
        $corps = json_encode($donnees);
        $this->app['auth']->forgetGuards();

        return $this->withoutToken()->call('POST', "/api/v1/webhooks/$operateur", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SIGNATURE' => 'sha256='.hash_hmac('sha256', $corps, $secret ?? 'mauvais'),
        ], $corps);
    }

    private function payerWave(): array
    {
        return $this->contribuable()->postJson('/api/v1/contribuable/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'wave',
        ])->assertCreated()->json();
    }

    private function montantDu(): int
    {
        return $this->contribuable()->getJson("/api/v1/contribuable/etablissements/{$this->etab->id}")->json('data.montant_du');
    }

    // ------------------------------------------------------------------

    public function test_paiement_wave_en_attente_puis_confirme_par_webhook(): void
    {
        $r = $this->payerWave();
        $this->assertSame('en_attente', $r['data']['statut']);
        $this->assertNull($r['data']['numero_recu']);
        $this->assertSame(15655, $r['data']['total']); // 15 500 + 1 % Wave
        $this->assertSame(['M:2026-10', 'M:2026-11', 'M:2026-12'], array_column($r['data']['lignes'][0]['periodes'], 'cle'));
        $this->assertStringContainsString('Wave', $r['instructions']);

        // Rien n'est payé tant que l'opérateur n'a pas confirmé.
        $this->assertSame(15500, $this->montantDu());

        $this->webhook([
            'reference_interne' => $r['data']['uuid'], 'reference_operateur' => 'WV123', 'statut' => 'succes', 'montant' => 15655,
        ])->assertOk()->assertJson(['statut' => 'confirme']);

        $p = $this->contribuable()->getJson("/api/v1/paiements/{$r['data']['uuid']}")->assertOk();
        $p->assertJsonPath('data.statut', 'confirme')
            ->assertJsonPath('data.numero_recu', 'KRG-2026-004821')
            ->assertJsonPath('data.reference_operateur', 'WV123');

        $this->assertSame(0, $this->montantDu());
        $this->assertSame(3, PeriodePayee::whereNotNull('paiement_ligne_id')->count());
        $this->assertDatabaseHas('notifications_contribuables', ['type' => 'paiement_confirme']);
        $this->assertDatabaseHas('sms_envoyes', ['objet' => 'recu', 'telephone' => '0707070707']);
        $this->assertDatabaseHas('webhooks_operateur', ['operateur' => 'wave', 'signature_valide' => true, 'traite' => true]);
    }

    public function test_un_webhook_rejoue_ne_cree_pas_de_doublon(): void
    {
        $uuid = $this->payerWave()['data']['uuid'];
        $donnees = ['reference_interne' => $uuid, 'statut' => 'succes', 'montant' => 15655];

        $this->webhook($donnees)->assertOk();
        $this->webhook($donnees)->assertOk();

        $this->assertSame('KRG-2026-004821', Paiement::firstWhere('uuid', $uuid)->numero_recu);
        $this->assertSame(1, NotificationContribuable::where('type', 'paiement_confirme')->count());
        $this->assertSame(3, PeriodePayee::whereNotNull('paiement_ligne_id')->count());
    }

    public function test_webhook_mal_signe_refuse(): void
    {
        $uuid = $this->payerWave()['data']['uuid'];

        $this->webhook(['reference_interne' => $uuid, 'statut' => 'succes', 'montant' => 15655], 'mauvais-secret')
            ->assertStatus(401);
        $this->assertSame('en_attente', Paiement::firstWhere('uuid', $uuid)->statut->value);
        $this->assertDatabaseHas('webhooks_operateur', ['signature_valide' => false]);
    }

    public function test_montant_incoherent_ne_confirme_pas(): void
    {
        $uuid = $this->payerWave()['data']['uuid'];

        $this->webhook(['reference_interne' => $uuid, 'statut' => 'succes', 'montant' => 100])->assertOk();
        $this->assertSame('en_attente', Paiement::firstWhere('uuid', $uuid)->statut->value);
        $this->assertDatabaseHas('journal_audit', ['action' => 'paiement.montant_incoherent']);
    }

    public function test_echec_de_l_operateur(): void
    {
        $uuid = $this->payerWave()['data']['uuid'];

        $this->webhook(['reference_interne' => $uuid, 'statut' => 'echec', 'motif' => 'Solde insuffisant'])->assertOk();

        $p = Paiement::firstWhere('uuid', $uuid);
        $this->assertSame('echoue', $p->statut->value);
        $this->assertSame('Solde insuffisant', $p->motif_echec);
        $this->assertNull($p->numero_recu);
        $this->assertSame(15500, $this->montantDu());
    }

    public function test_meme_uuid_renvoye_pas_de_double_paiement(): void
    {
        $uuid = (string) Str::uuid();
        $corps = ['uuid' => $uuid, 'etablissement_id' => $this->etab->id, 'operateur' => 'orange_money'];

        $this->contribuable()->postJson('/api/v1/contribuable/paiements', $corps)->assertCreated();
        $this->contribuable()->postJson('/api/v1/contribuable/paiements', $corps)
            ->assertOk()->assertJson(['deja_enregistre' => true]);

        $this->assertSame(1, Paiement::count());
    }

    public function test_deux_paiements_simultanes_des_memes_periodes(): void
    {
        $a = $this->payerWave()['data'];
        $b = $this->contribuable()->postJson('/api/v1/contribuable/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'orange_money',
        ])->assertCreated()->json('data');

        $this->webhook(['reference_interne' => $a['uuid'], 'statut' => 'succes', 'montant' => $a['total']])->assertOk();
        $this->webhook(['reference_interne' => $b['uuid'], 'statut' => 'succes', 'montant' => $b['total']], self::SECRET, 'orange_money')->assertOk();

        // Les périodes ne sont enregistrées qu'une fois ; le second paiement est signalé pour remboursement.
        $this->assertSame(3, PeriodePayee::whereNotNull('paiement_ligne_id')->count());
        $this->assertSame(['M:2026-10', 'M:2026-11', 'M:2026-12'],
            Paiement::firstWhere('uuid', $b['uuid'])->donnees_operateur['periodes_deja_payees']);
        $this->assertDatabaseHas('journal_audit', ['action' => 'paiement.double_paiement']);
    }

    public function test_encaissement_especes_par_un_agent(): void
    {
        $r = $this->agent()->postJson('/api/v1/agent/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'especes', 'selection' => ['TFPCA' => 2],
        ])->assertCreated();

        $r->assertJsonPath('data.statut', 'confirme')
            ->assertJsonPath('data.numero_recu', 'KRG-2026-004821')
            ->assertJsonPath('data.canal', 'Agent')
            ->assertJsonPath('data.frais', 0)
            ->assertJsonPath('data.total', 10500); // octobre + pénalité, novembre

        $this->assertSame(5000, $this->montantDu()); // reste décembre
        $this->assertSame(Agent::firstWhere('matricule', 'AGT-0012')->id, Paiement::first()->agent_id);
    }

    public function test_plafond_d_especes_et_caisse_cloturee(): void
    {
        Agent::where('matricule', 'AGT-0012')->update(['plafond_especes' => 10000]);
        $this->agent()->postJson('/api/v1/agent/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'especes',
        ])->assertStatus(422)->assertJson(['code' => 'plafond_especes', 'reste_autorise' => 10000]);

        Agent::where('matricule', 'AGT-0012')->update(['plafond_especes' => 150000]);
        ClotureCaisse::create(['agent_id' => Agent::firstWhere('matricule', 'AGT-0012')->id, 'date_journee' => today(), 'cloture_at' => now()]);
        $this->agent()->postJson('/api/v1/agent/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'especes',
        ])->assertStatus(422)->assertJson(['code' => 'caisse_cloturee']);

        Agent::where('matricule', 'AGT-0027')->update(['autorise_especes' => false]);
        $this->agent('AGT-0027')->postJson('/api/v1/agent/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'especes',
        ])->assertForbidden()->assertJson(['code' => 'especes_non_autorisees']);
    }

    public function test_un_contribuable_ne_peut_pas_payer_en_especes_ni_antidater(): void
    {
        $this->contribuable()->postJson('/api/v1/contribuable/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'especes',
        ])->assertStatus(422)->assertJson(['code' => 'especes_agent_uniquement']);

        $this->contribuable()->postJson('/api/v1/contribuable/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'wave', 'date' => '2026-12-01',
        ])->assertStatus(422);
    }

    public function test_verification_publique_d_un_recu(): void
    {
        $uuid = $this->payerWave()['data']['uuid'];
        $this->webhook(['reference_interne' => $uuid, 'statut' => 'succes', 'montant' => 15655]);

        $this->app['auth']->forgetGuards();
        $this->withoutToken()->getJson('/api/v1/recus/verifier/krg-2026-004821')
            ->assertOk()->assertJson(['authentique' => true, 'total' => 15655, 'etablissement' => ['code' => 'ETB-KRG-09001']]);

        $this->getJson('/api/v1/recus/verifier/KRG-2026-999999')
            ->assertNotFound()->assertJson(['authentique' => false]);
    }

    public function test_paiement_sans_reponse_expire_apres_15_minutes(): void
    {
        config(['taxe.paiement.expiration_minutes' => 15]);
        $uuid = $this->payerWave()['data']['uuid'];

        $this->travel(10)->minutes();
        $this->artisan('paiements:expirer')->assertSuccessful();
        $this->assertSame('en_attente', Paiement::firstWhere('uuid', $uuid)->statut->value);

        $this->travel(6)->minutes();
        $this->artisan('paiements:expirer')->expectsOutput('1 paiement(s) expiré(s).');
        $this->assertSame('echoue', Paiement::firstWhere('uuid', $uuid)->statut->value);
    }

    public function test_simulation_de_l_operateur_en_developpement(): void
    {
        $uuid = $this->payerWave()['data']['uuid'];

        $this->postJson("/api/v1/dev/paiements/$uuid/simuler", ['resultat' => 'succes'])
            ->assertOk()->assertJsonPath('data.statut', 'confirme');
    }

    public function test_historique_avec_totaux_par_mois(): void
    {
        $uuid = $this->payerWave()['data']['uuid'];
        $this->webhook(['reference_interne' => $uuid, 'statut' => 'succes', 'montant' => 15655]);
        $this->payerWave(); // second paiement resté en attente

        $this->contribuable()->getJson('/api/v1/contribuable/paiements')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total_confirme', 15655)
            ->assertJsonPath('meta.par_mois.0', ['mois' => '2026-12', 'nb' => 1, 'total' => 15655]);
    }

    public function test_un_contribuable_ne_voit_pas_le_paiement_d_un_autre(): void
    {
        $uuid = $this->agent()->postJson('/api/v1/agent/paiements', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'especes',
        ])->json('data.uuid');

        $autre = Contribuable::create(['commune_id' => $this->etab->commune_id, 'code' => 'CTB-0099', 'nom' => 'X', 'prenoms' => 'Y', 'telephone' => '0102030405']);
        $this->app['auth']->forgetGuards();
        $this->withToken($autre->createToken('t', ['contribuable'])->plainTextToken)
            ->getJson("/api/v1/paiements/$uuid")->assertNotFound();
    }
}
