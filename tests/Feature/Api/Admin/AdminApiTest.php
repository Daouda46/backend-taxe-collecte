<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\Frequence;
use App\Models\Activite;
use App\Models\Administrateur;
use App\Models\Agent;
use App\Models\ClotureCaisse;
use App\Models\Commune;
use App\Models\Contribuable;
use App\Models\Etablissement;
use App\Models\JournalAudit;
use App\Models\NotificationContribuable;
use App\Models\Paiement;
use App\Models\PeriodePayee;
use App\Models\Quartier;
use App\Models\Reclamation;
use App\Models\ServiceAgent;
use App\Models\Taxe;
use App\Services\Echeances\Periodes;
use Database\Seeders\ComptesTestSeeder;
use Database\Seeders\MairieSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Site d'administration (bureau). Lundi 7 décembre 2026 :
 * ETB-KRG-09001 (commerce, Awa) : TFPCA 5 000/mois depuis septembre, septembre payé → en retard, 15 500 dus.
 */
class AdminApiTest extends TestCase
{
    use RefreshDatabase;

    private Etablissement $etab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-07 10:00');
        $this->seed([MairieSeeder::class, ComptesTestSeeder::class]);

        $this->etab = $this->etablissement('ETB-KRG-09001', 'commerce', Contribuable::firstWhere('telephone', '0707070707')->id);
        $a = $this->etab->assujettissements()->create([
            'taxe_id' => Taxe::firstWhere('code', 'TFPCA')->id, 'frequence' => Frequence::Mensuelle, 'date_debut' => '2026-09-01',
        ]);
        $p = Periodes::depuisCle('M:2026-09');
        $a->periodesPayees()->create(['cle_periode' => $p->cle, 'date_debut' => $p->debut, 'date_fin' => $p->fin, 'montant' => 5000]);
    }

    private function etablissement(string $code, string $quartier, ?int $contribuable, bool $valide = true): Etablissement
    {
        return Etablissement::create([
            'commune_id' => Commune::firstWhere('code', 'KRG')->id,
            'code' => $code,
            'activite_id' => Activite::firstWhere('code', 'boutique.alimentation-generale')->id,
            'quartier_id' => Quartier::firstWhere('code', $quartier)->id,
            'lat' => 9.4585, 'lng' => -5.6305,
            'contribuable_id' => $contribuable,
            'proprietaire_nom' => 'Coulibaly Awa', 'proprietaire_tel' => '0707070707',
            'origine' => $valide ? 'recensement_agent' : 'declaration_contribuable',
            'valide' => $valide,
            'date_recensement' => now(),
        ]);
    }

    private function admin(string $role = 'super_admin'): static
    {
        $this->app['auth']->forgetGuards();
        $a = Administrateur::firstWhere('identifiant', 'ADM-001');
        $a->update(['role' => $role]);

        return $this->withToken($a->createToken('t', ['admin'])->plainTextToken);
    }

    // ------------------------------------------------------------------

    public function test_connexion_du_bureau_et_permissions(): void
    {
        $r = $this->postJson('/api/v1/auth/admin/login', ['identifiant' => 'adm-001', 'code' => '1234'])
            ->assertOk()->assertJsonPath('profil', 'admin')->assertJsonPath('compte.role', 'super_admin');
        $this->assertContains('parametrage', $r->json('compte.permissions'));

        $this->admin('receveur')->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonPath('compte.permissions', ['caisse']);
    }

    public function test_les_routes_admin_sont_reservees_au_bureau(): void
    {
        $jeton = Agent::firstWhere('matricule', 'AGT-0012')->createToken('t', ['agent'])->plainTextToken;
        $this->withToken($jeton)->getJson('/api/v1/admin/tableau-de-bord')->assertForbidden()->assertJson(['code' => 'acces_refuse']);
        $this->app['auth']->forgetGuards();
        $this->withToken('')->getJson('/api/v1/admin/tableau-de-bord')->assertUnauthorized();
    }

    public function test_un_role_lecture_ne_peut_pas_modifier(): void
    {
        $this->admin('lecture')->getJson('/api/v1/admin/etablissements')->assertOk();
        $this->admin('lecture')->postJson("/api/v1/admin/etablissements/{$this->etab->id}/rejeter", ['motif' => 'x'])->assertForbidden();
        $this->admin('recouvrement')->patchJson('/api/v1/admin/commune', ['taux_penalite' => 0.2])->assertForbidden();
        $this->admin('recouvrement')->getJson('/api/v1/admin/administrateurs')->assertForbidden();
    }

    public function test_tableau_de_bord(): void
    {
        $this->etablissement('ETB-KRG-09002', 'soba', null, false);

        $this->admin()->getJson('/api/v1/admin/tableau-de-bord')
            ->assertOk()
            ->assertJsonPath('etablissements.total', 2)
            ->assertJsonPath('etablissements.par_statut.en_retard', 1)
            ->assertJsonPath('etablissements.par_statut.en_validation', 1)
            ->assertJsonPath('etablissements.montant_total_du', 15500)
            ->assertJsonPath('a_traiter.validations', 1)
            ->assertJsonPath('agents.actifs', 2)
            ->assertJsonCount(12, 'evolution');
    }

    public function test_liste_filtree_et_fiche_d_un_etablissement(): void
    {
        $this->etablissement('ETB-KRG-09002', 'soba', null);

        $this->admin()->getJson('/api/v1/admin/etablissements?statut=en_retard')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.par_statut.en_retard', 1)
            ->assertJsonPath('data.0.code', 'ETB-KRG-09001')
            ->assertJsonPath('data.0.montant_du', 15500);

        $this->admin()->getJson('/api/v1/admin/etablissements?q=09002')->assertJsonPath('meta.total', 1);

        $this->admin()->getJson("/api/v1/admin/etablissements/{$this->etab->id}")
            ->assertOk()
            ->assertJsonPath('data.contribuable.nom', 'Awa Coulibaly')
            ->assertJsonPath('data.assujettissements.0.taxe.code', 'TFPCA')
            ->assertJsonPath('data.taxes.0.penalites', 500);
    }

    public function test_creation_par_le_bureau_avec_taxes_par_defaut(): void
    {
        $r = $this->admin('recouvrement')->postJson('/api/v1/admin/etablissements', [
            'activite_id' => Activite::firstWhere('code', 'boutique.alimentation-generale')->id,
            'quartier_id' => Quartier::firstWhere('code', 'commerce')->id,
            'lat' => 9.4585, 'lng' => -5.6305,
            'proprietaire_nom' => 'Ouattara Daouda', 'proprietaire_tel' => '+225 07 08 09 10 11',
        ])->assertCreated()->assertJsonPath('data.valide', true)->assertJsonPath('data.proprietaire.telephone', '0708091011');

        $this->assertMatchesRegularExpression('/^ETB-KRG-\d{5}$/', $r->json('data.code'));
        $this->assertNotEmpty($r->json('data.assujettissements'));

        // Hors de la commune : refusé.
        $this->admin()->postJson('/api/v1/admin/etablissements', [
            'activite_id' => Activite::first()->id, 'quartier_id' => Quartier::first()->id,
            'lat' => 5.35, 'lng' => -4.0, 'proprietaire_nom' => 'X', 'proprietaire_tel' => '0101010101',
        ])->assertStatus(422)->assertJson(['code' => 'hors_commune']);
    }

    public function test_validation_et_rejet_des_declarations(): void
    {
        $a = $this->etablissement('ETB-KRG-09010', 'koko', Contribuable::first()->id, false);
        $b = $this->etablissement('ETB-KRG-09011', 'koko', Contribuable::first()->id, false);

        $this->admin()->getJson('/api/v1/admin/etablissements/en-validation')->assertJsonPath('meta.total', 2);

        $this->admin()->postJson("/api/v1/admin/etablissements/{$a->id}/valider")->assertOk()->assertJsonPath('data.valide', true);
        $this->admin()->postJson("/api/v1/admin/etablissements/{$b->id}/rejeter", [])->assertStatus(422);
        $this->admin()->postJson("/api/v1/admin/etablissements/{$b->id}/rejeter", ['motif' => 'Doublon'])->assertOk();

        $this->assertSoftDeleted($b);
        $this->assertSame(2, NotificationContribuable::where('contribuable_id', Contribuable::first()->id)->count());
        $this->assertTrue(JournalAudit::where('action', 'etablissement.validation')->exists());
        $this->admin()->getJson('/api/v1/admin/etablissements/en-validation')->assertJsonPath('meta.total', 0);
    }

    public function test_exoneration_d_une_taxe(): void
    {
        $a = $this->etab->assujettissements()->first();
        $this->admin()->patchJson("/api/v1/admin/assujettissements/{$a->id}", ['exonere' => true])
            ->assertStatus(422)->assertJsonValidationErrors('motif_exoneration');

        $this->admin()->patchJson("/api/v1/admin/assujettissements/{$a->id}", ['exonere' => true, 'motif_exoneration' => 'Personne handicapée'])
            ->assertOk()->assertJsonPath('data.statut', 'a_jour')->assertJsonPath('data.montant_du', 0);
        $this->assertTrue(JournalAudit::where('action', 'assujettissement.exoneration')->exists());
    }

    public function test_gestion_des_agents(): void
    {
        $r = $this->admin('recouvrement')->postJson('/api/v1/admin/agents', [
            'nom' => 'Yéo Salif', 'telephone' => '0707123456', 'pin' => '4321',
            'quartiers' => [Quartier::firstWhere('code', 'koko')->id],
        ])->assertCreated()->assertJsonPath('data.matricule', 'AGT-0028')->assertJsonPath('data.quartiers.0.code', 'koko');
        $id = $r->json('data.id');
        $this->assertTrue(Hash::check('4321', Agent::find($id)->pin_hash));

        $this->admin()->postJson("/api/v1/admin/agents/$id/plaques", ['nombre' => 10])->assertOk()->assertJsonPath('data.plaques_restantes', 50);
        $this->admin()->patchJson("/api/v1/admin/agents/$id", ['actif' => false, 'plafond_especes' => 50000])
            ->assertOk()->assertJsonPath('data.actif', false)->assertJsonPath('data.plafond_especes', 50000);

        $this->admin()->getJson('/api/v1/admin/agents')->assertOk()->assertJsonCount(3, 'data');
        $this->admin()->getJson("/api/v1/admin/agents/$id")->assertOk()->assertJsonCount(30, 'data.trente_jours.par_jour');
    }

    public function test_carte_des_agents_et_trace_d_une_tournee(): void
    {
        $agent = Agent::firstWhere('matricule', 'AGT-0012');
        $s = ServiceAgent::create([
            'agent_id' => $agent->id, 'debut' => now()->subHour(), 'dernier_lat' => 9.459, 'dernier_lng' => -5.631,
            'dernier_point_at' => now(), 'nb_points' => 2,
        ]);
        $s->points()->create(['lat' => 9.458, 'lng' => -5.630, 'precision_m' => 5, 'enregistre_at' => now()->subMinutes(30)]);
        $s->points()->create(['lat' => 9.459, 'lng' => -5.631, 'precision_m' => 5, 'enregistre_at' => now()]);

        $this->admin()->getJson('/api/v1/admin/agents/carte')
            ->assertOk()->assertJsonPath('meta.en_service', 1)->assertJsonPath('meta.hors_service', 1);

        $this->admin()->getJson("/api/v1/admin/services/{$s->uuid}")
            ->assertOk()->assertJsonCount(2, 'data.points')->assertJsonPath('data.agent.matricule', 'AGT-0012');

        $this->admin()->getJson('/api/v1/admin/carte')
            ->assertOk()
            ->assertJsonPath('commune.nom', 'Korhogo')
            ->assertJsonCount(16, 'quartiers')
            ->assertJsonCount(1, 'etablissements')
            ->assertJsonPath('etablissements.0.statut', 'en_retard')
            ->assertJsonCount(2, 'agents');
    }

    public function test_paiements_annulation_et_caisse(): void
    {
        // Encaissement en espèces par l'agent : 2 mois.
        $this->app['auth']->forgetGuards();
        $agent = Agent::firstWhere('matricule', 'AGT-0012');
        $uuid = $this->withToken($agent->createToken('t', ['agent'])->plainTextToken)->postJson('/api/v1/agent/paiements', [
            'uuid' => (string) Str::uuid(), 'etablissement_id' => $this->etab->id, 'operateur' => 'especes', 'selection' => ['TFPCA' => 2],
        ])->assertCreated()->json('data.uuid');
        $this->assertSame(3, PeriodePayee::count());

        $this->admin()->getJson('/api/v1/admin/paiements?operateur=especes')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('meta.total_confirme', 10500);

        $this->admin()->getJson('/api/v1/admin/caisse/jour')
            ->assertOk()->assertJsonPath('totaux.especes', 10500);

        // Le receveur annule : les périodes redeviennent dues.
        $this->admin('recouvrement')->postJson("/api/v1/admin/paiements/$uuid/annuler", ['motif' => 'Erreur'])->assertForbidden();
        $this->admin('receveur')->postJson("/api/v1/admin/paiements/$uuid/annuler", ['motif' => 'Erreur de saisie'])
            ->assertOk()->assertJsonPath('data.statut', 'annule')->assertJsonPath('data.annulation.periodes_liberees', 2);
        $this->assertSame(1, PeriodePayee::count());
        $this->admin('receveur')->postJson("/api/v1/admin/paiements/$uuid/annuler", ['motif' => 'Encore'])
            ->assertStatus(422)->assertJson(['code' => 'annulation_impossible']);

        // Versement d'une clôture : écart → observation obligatoire.
        $c = ClotureCaisse::create(['agent_id' => $agent->id, 'date_journee' => today(), 'cloture_at' => now(), 'total_especes' => 20000]);
        $this->admin('receveur')->patchJson("/api/v1/admin/clotures/{$c->id}", ['montant_verse' => 19000])
            ->assertStatus(422)->assertJson(['code' => 'observation_requise', 'ecart' => 1000]);
        $this->admin('receveur')->patchJson("/api/v1/admin/clotures/{$c->id}", ['montant_verse' => 19000, 'observation' => 'Billet manquant'])
            ->assertOk()->assertJsonPath('data.statut_versement', 'ecart')->assertJsonPath('data.ecart', 1000);
        $this->admin()->getJson('/api/v1/admin/clotures')->assertOk()->assertJsonPath('meta.ecart.montant', 1000);
    }

    public function test_reclamations_et_notifications(): void
    {
        $r = Reclamation::create([
            'numero' => 'REC-2026-00089', 'contribuable_id' => Contribuable::first()->id,
            'type' => 'Montant contesté', 'description' => 'Trop cher',
        ]);
        $this->admin()->getJson('/api/v1/admin/reclamations')->assertOk()->assertJsonPath('meta.par_statut.En cours', 1);
        $this->admin()->patchJson("/api/v1/admin/reclamations/{$r->id}", ['statut' => 'Traitée'])->assertStatus(422);
        $this->admin()->patchJson("/api/v1/admin/reclamations/{$r->id}", ['statut' => 'Traitée', 'reponse' => 'Tarif conforme à la délibération.'])
            ->assertOk()->assertJsonPath('data.statut', 'Traitée');

        $this->admin()->postJson('/api/v1/admin/notifications', [
            'cible' => 'quartier', 'quartier_id' => Quartier::firstWhere('code', 'commerce')->id,
            'titre' => 'Rappel', 'message' => 'Échéance le 31.', 'sms' => true,
        ])->assertCreated()->assertJsonPath('data.nb_destinataires', 1)->assertJsonPath('data.nb_sms', 1);

        $this->admin()->postJson('/api/v1/admin/notifications', ['cible' => 'retardataires', 'titre' => 'Retard', 'message' => 'Régularisez.'])
            ->assertCreated()->assertJsonPath('data.nb_destinataires', 1);
        $this->admin()->getJson('/api/v1/admin/notifications')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_statistiques_retardataires_et_export(): void
    {
        $this->admin()->getJson('/api/v1/admin/statistiques')
            ->assertOk()->assertJsonCount(16, 'par_quartier')->assertJsonPath('resume.nb_en_retard', 1);
        $this->admin()->getJson('/api/v1/admin/retardataires')->assertOk()->assertJsonPath('meta.montant_total', 15500);

        $r = $this->admin()->get('/api/v1/admin/exports/etablissements')->assertOk();
        $this->assertStringContainsString('ETB-KRG-09001', $r->streamedContent());
        $this->assertStringContainsString('text/csv', $r->headers->get('Content-Type'));
    }

    public function test_parametrage_des_taxes_et_de_la_commune(): void
    {
        $taxe = Taxe::firstWhere('code', 'TFPCA');
        $this->admin()->patchJson("/api/v1/admin/taxes/{$taxe->id}", ['tarif_mensuel' => 6000])
            ->assertOk()->assertJsonPath('data.tarif_mensuel', 6000);
        $this->assertTrue(JournalAudit::where('action', 'parametrage.taxe.tarif')->exists());

        // La fréquence mensuelle est utilisée par ETB-KRG-09001 : on ne peut pas la retirer.
        $this->admin()->patchJson("/api/v1/admin/taxes/{$taxe->id}", ['frequences' => ['annuelle']])
            ->assertStatus(422)->assertJson(['code' => 'frequence_utilisee']);
        $this->admin()->deleteJson("/api/v1/admin/taxes/{$taxe->id}")->assertStatus(422);

        $this->admin()->postJson('/api/v1/admin/taxes', [
            'code' => 'TPUB', 'libelle' => 'Taxe de publicité', 'tarif_mensuel' => 2000, 'frequences' => ['mensuelle', 'annuelle'],
        ])->assertCreated()->assertJsonPath('data.tarifs.annuelle', 22800);

        $this->admin()->patchJson('/api/v1/admin/commune', ['taux_penalite' => 0.05, 'telephone_service' => '27 36 86 00 00'])
            ->assertOk()->assertJsonPath('data.taux_penalite', 0.05);

        $this->admin()->getJson('/api/v1/admin/referentiels')
            ->assertOk()->assertJsonCount(16, 'quartiers')->assertJsonCount(6, 'taxes')->assertJsonCount(5, 'frequences');
    }

    public function test_comptes_du_bureau(): void
    {
        $r = $this->admin()->postJson('/api/v1/admin/administrateurs', [
            'identifiant' => 'adm-002', 'nom' => 'Soro Fatou', 'code' => 'secret1', 'role' => 'receveur',
        ])->assertCreated()->assertJsonPath('data.identifiant', 'ADM-002');

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/admin/login', ['identifiant' => 'ADM-002', 'code' => 'secret1'])->assertOk();

        // On ne peut pas se retirer ses propres droits.
        $moi = Administrateur::firstWhere('identifiant', 'ADM-001');
        $this->admin()->patchJson("/api/v1/admin/administrateurs/{$moi->id}", ['role' => 'lecture'])
            ->assertStatus(422)->assertJson(['code' => 'action_interdite']);
    }

    public function test_recu_consultable_par_le_bureau(): void
    {
        $p = Paiement::create([
            'commune_id' => Commune::first()->id, 'numero_recu' => 'KRG-2026-004900', 'etablissement_id' => $this->etab->id,
            'operateur' => 'wave', 'statut' => 'confirme', 'telephone_payeur' => '0707070707', 'total' => 5050,
            'date_paiement' => now(),
        ]);
        $this->admin()->getJson('/api/v1/recus/KRG-2026-004900')->assertOk()->assertJsonPath('data.total', 5050);
        $this->admin()->getJson("/api/v1/admin/paiements/{$p->uuid}")->assertOk()->assertJsonPath('data.numero_recu', 'KRG-2026-004900');
    }
}
