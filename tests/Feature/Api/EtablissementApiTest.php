<?php

namespace Tests\Feature\Api;

use App\Enums\Frequence;
use App\Models\Activite;
use App\Models\Agent;
use App\Models\Commune;
use App\Models\Contribuable;
use App\Models\Etablissement;
use App\Models\Quartier;
use App\Models\Taxe;
use App\Services\Echeances\Periodes;
use Database\Seeders\ComptesTestSeeder;
use Database\Seeders\MairieSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Même scénario que EcheanceServiceTest, vu à travers l'API (lundi 7 décembre 2026). */
class EtablissementApiTest extends TestCase
{
    use RefreshDatabase;

    private Etablissement $etab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-07 10:00');
        $this->seed([MairieSeeder::class, ComptesTestSeeder::class]);

        $this->etab = $this->creerEtablissement('ETB-KRG-09001', 'commerce', Contribuable::firstWhere('telephone', '0707070707')->id);
        $tfpca = $this->etab->assujettissements()->create([
            'taxe_id' => Taxe::firstWhere('code', 'TFPCA')->id, 'frequence' => Frequence::Mensuelle, 'date_debut' => '2026-09-01',
        ]);
        $p = Periodes::depuisCle('M:2026-09');
        $tfpca->periodesPayees()->create(['cle_periode' => $p->cle, 'date_debut' => $p->debut, 'date_fin' => $p->fin, 'montant' => 5000]);

        // Un établissement à jour dans le secteur Sud, et un d'un autre contribuable dans le Nord.
        $this->creerEtablissement('ETB-KRG-09002', 'soba', null);
        $this->creerEtablissement('ETB-KRG-09003', 'koko', null);
    }

    private function creerEtablissement(string $code, string $quartier, ?int $contribuableId): Etablissement
    {
        return Etablissement::create([
            'commune_id' => Commune::firstWhere('code', 'KRG')->id,
            'code' => $code,
            'activite_id' => Activite::firstWhere('code', 'boutique.alimentation-generale')->id,
            'quartier_id' => Quartier::firstWhere('code', $quartier)->id,
            'lat' => 9.4585, 'lng' => -5.6305,
            'contribuable_id' => $contribuableId,
            'proprietaire_nom' => 'Test', 'proprietaire_tel' => '0101010101',
            'date_recensement' => now(),
        ]);
    }

    private function jetonContribuable(string $tel = '0707070707'): string
    {
        return Contribuable::firstWhere('telephone', $tel)->createToken('test', ['contribuable'])->plainTextToken;
    }

    private function jetonAgent(string $matricule): string
    {
        return Agent::firstWhere('matricule', $matricule)->createToken('test', ['agent'])->plainTextToken;
    }

    public function test_config_publique_au_format_de_l_application(): void
    {
        $r = $this->getJson('/api/v1/config')
            ->assertOk()
            ->assertJsonCount(16, 'quartiers')
            ->assertJsonCount(5, 'taxes')
            ->assertJsonCount(38, 'activites')
            ->assertJsonPath('commune.nom', 'Korhogo')
            ->assertJsonPath('taxes.0.code', 'DPM')
            ->assertJsonPath('taxes.0.tarifs.journaliere', 250);

        $this->getJson('/api/v1/config', ['If-None-Match' => $r->headers->get('ETag')])->assertStatus(304);
    }

    public function test_tableau_de_bord_et_etablissements_du_contribuable(): void
    {
        $jeton = $this->jetonContribuable();

        $this->nouvelleRequete()->withToken($jeton)->getJson('/api/v1/contribuable/tableau-de-bord')
            ->assertOk()
            ->assertJson(['montant_total_du' => 15500, 'nb_etablissements' => 1, 'nb_en_retard' => 1, 'en_regle' => false])
            ->assertJsonPath('etablissements.0.statut', 'en_retard')
            ->assertJsonPath('etablissements.0.nom', 'Alimentation générale');

        $this->nouvelleRequete()->withToken($jeton)->getJson("/api/v1/contribuable/etablissements/{$this->etab->id}")
            ->assertOk()
            ->assertJsonPath('data.code', 'ETB-KRG-09001')
            ->assertJsonPath('data.taxes.0.retards.0.cle', 'M:2026-10')
            ->assertJsonPath('data.taxes.0.penalites', 500)
            ->assertJsonPath('data.prochaine_echeance', '2026-12-31');
    }

    public function test_un_contribuable_ne_voit_pas_l_etablissement_d_un_autre(): void
    {
        $autre = Etablissement::firstWhere('code', 'ETB-KRG-09003');
        $this->nouvelleRequete()->withToken($this->jetonContribuable())->getJson("/api/v1/contribuable/etablissements/{$autre->id}")
            ->assertNotFound()->assertJson(['code' => 'introuvable']);
    }

    public function test_devis_recalcule_par_le_serveur(): void
    {
        $this->nouvelleRequete()->withToken($this->jetonContribuable())->postJson('/api/v1/contribuable/devis', [
            'etablissement_id' => $this->etab->id,
            'operateur' => 'orange_money',
        ])->assertOk()
            ->assertJsonPath('data.selection.TFPCA', 3)
            ->assertJsonPath('data.sous_total', 15000)
            ->assertJsonPath('data.penalites', 500)
            ->assertJsonPath('data.frais', 233) // 1,5 % de 15 500
            ->assertJsonPath('data.total', 15733);

        // Paiement d'avance : 5 mois.
        $this->nouvelleRequete()->withToken($this->jetonContribuable())->postJson('/api/v1/contribuable/devis', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'wave', 'selection' => ['TFPCA' => 5],
        ])->assertOk()->assertJsonPath('data.lignes.0.periodes.4.cle', 'M:2027-02');
    }

    public function test_especes_reservees_aux_agents(): void
    {
        $this->nouvelleRequete()->withToken($this->jetonContribuable())->postJson('/api/v1/contribuable/devis', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'especes',
        ])->assertStatus(422)->assertJson(['code' => 'especes_agent_uniquement']);

        $this->nouvelleRequete()->withToken($this->jetonAgent('AGT-0012'))->postJson('/api/v1/agent/devis', [
            'etablissement_id' => $this->etab->id, 'operateur' => 'especes',
        ])->assertOk()->assertJsonPath('data.frais', 0)->assertJsonPath('data.total', 15500);
    }

    public function test_changement_de_frequence_refuse_avec_retard(): void
    {
        $a = $this->etab->assujettissements()->first();
        $this->nouvelleRequete()->withToken($this->jetonContribuable())
            ->patchJson("/api/v1/contribuable/assujettissements/{$a->id}/frequence", ['frequence' => 'annuelle'])
            ->assertStatus(422)->assertJson(['code' => 'changement_frequence_refuse']);
    }

    public function test_l_agent_voit_son_secteur_trie_par_priorite(): void
    {
        $nord = $this->jetonAgent('AGT-0012'); // commerce, koko…
        $this->nouvelleRequete()->withToken($nord)->getJson('/api/v1/agent/etablissements')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', 'ETB-KRG-09001') // en retard d'abord
            ->assertJsonPath('meta.par_statut.en_retard', 1);

        $this->nouvelleRequete()->withToken($nord)->getJson('/api/v1/agent/etablissements?statut=en_retard')->assertJsonCount(1, 'data');

        $this->nouvelleRequete()->withToken($this->jetonAgent('AGT-0027'))->getJson('/api/v1/agent/etablissements')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'ETB-KRG-09002');
    }

    public function test_scan_de_plaque(): void
    {
        $this->nouvelleRequete()->withToken($this->jetonAgent('AGT-0027'))->getJson('/api/v1/agent/etablissements/code/etb-krg-09001')
            ->assertOk()->assertJsonPath('data.montant_du', 15500);

        $this->nouvelleRequete()->withToken($this->jetonAgent('AGT-0027'))->getJson('/api/v1/agent/etablissements/code/ETB-KRG-99999')
            ->assertNotFound();
    }

    /** Oublie l'utilisateur mémorisé entre deux requêtes du même test (comme deux vrais appels HTTP). */
    private function nouvelleRequete(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }
}
