<?php

namespace Tests\Feature\Api;

use App\Models\Administrateur;
use App\Models\Agent;
use App\Models\Contribuable;
use App\Models\ServiceAgent;
use Database\Seeders\ComptesTestSeeder;
use Database\Seeders\MairieSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([MairieSeeder::class, ComptesTestSeeder::class]);
        config(['taxe.otp.code_test' => '1234']);
    }

    // ------------------------------------------------------------------
    // Contribuable
    // ------------------------------------------------------------------

    private function connecterContribuable(string $tel = '07 07 07 07 07'): string
    {
        $this->postJson('/api/v1/auth/contribuable/otp', ['telephone' => $tel])->assertOk();

        return $this->postJson('/api/v1/auth/contribuable/verifier', ['telephone' => $tel, 'code' => '1234'])
            ->assertOk()->json('jeton');
    }

    public function test_connexion_d_un_contribuable_existant_par_sms(): void
    {
        $this->postJson('/api/v1/auth/contribuable/otp', ['telephone' => '+225 07 07 07 07 07'])
            ->assertOk()
            ->assertJson(['telephone' => '0707070707', 'compte_existant' => true])
            ->assertJsonMissingPath('code_test');

        $this->assertDatabaseHas('sms_envoyes', ['telephone' => '0707070707', 'objet' => 'otp', 'statut' => 'envoye']);

        $r = $this->postJson('/api/v1/auth/contribuable/verifier', ['telephone' => '0707070707', 'code' => '1234'])
            ->assertOk()
            ->assertJsonPath('profil', 'contribuable')
            ->assertJsonPath('compte.nom_complet', 'Awa Coulibaly')
            ->assertJsonPath('inactivite_max_minutes', 1440);

        $this->nouvelleRequete()->withToken($r->json('jeton'))->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonPath('compte.telephone', '0707070707');
    }

    public function test_la_creation_d_un_compte_contribuable_exige_le_code_sms(): void
    {
        $this->postJson('/api/v1/auth/contribuable/otp', ['telephone' => '0102030405'])
            ->assertOk()->assertJson(['compte_existant' => false]);

        // Sans code valide, pas de jeton d'inscription.
        $this->postJson('/api/v1/auth/contribuable/verifier', ['telephone' => '0102030405', 'code' => '9999'])
            ->assertStatus(422)->assertJsonMissingPath('jeton_inscription');
        $this->postJson('/api/v1/auth/contribuable/inscription', ['jeton_inscription' => 'faux', 'nom' => 'X', 'prenoms' => 'Y'])
            ->assertStatus(422)->assertJson(['code' => 'inscription_invalide']);

        $jeton = $this->postJson('/api/v1/auth/contribuable/verifier', ['telephone' => '0102030405', 'code' => '1234'])
            ->assertOk()->assertJson(['nouveau_compte' => true])->json('jeton_inscription');

        $this->postJson('/api/v1/auth/contribuable/inscription', ['jeton_inscription' => $jeton, 'nom' => 'Soro', 'prenoms' => 'Seydou'])
            ->assertCreated()
            ->assertJsonPath('compte.code', 'CTB-0002')
            ->assertJsonStructure(['jeton']);

        $c = Contribuable::firstWhere('telephone', '0102030405');
        $this->assertNotNull($c->telephone_verifie_at);
        $this->assertDatabaseHas('notifications_contribuables', ['contribuable_id' => $c->id, 'type' => 'bienvenue']);
    }

    public function test_code_faux_puis_blocage(): void
    {
        $this->postJson('/api/v1/auth/contribuable/otp', ['telephone' => '0707070707']);

        $this->postJson('/api/v1/auth/contribuable/verifier', ['telephone' => '0707070707', 'code' => '0000'])
            ->assertStatus(422)->assertJson(['code' => 'otp_incorrect', 'essais_restants' => 4]);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/auth/contribuable/verifier', ['telephone' => '0707070707', 'code' => '0000']);
        }
        $this->postJson('/api/v1/auth/contribuable/verifier', ['telephone' => '0707070707', 'code' => '1234'])
            ->assertStatus(422)->assertJson(['code' => 'otp_bloque']);
    }

    public function test_code_expire(): void
    {
        $this->postJson('/api/v1/auth/contribuable/otp', ['telephone' => '0707070707']);
        $this->travel(6)->minutes();

        $this->postJson('/api/v1/auth/contribuable/verifier', ['telephone' => '0707070707', 'code' => '1234'])
            ->assertStatus(422)->assertJson(['code' => 'otp_expire']);
    }

    public function test_renvoi_de_code_trop_rapide(): void
    {
        $this->postJson('/api/v1/auth/contribuable/otp', ['telephone' => '0707070707'])->assertOk();
        $this->postJson('/api/v1/auth/contribuable/otp', ['telephone' => '0707070707'])
            ->assertStatus(429)->assertJson(['code' => 'otp_trop_rapide']);

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/contribuable/otp', ['telephone' => '0707070707'])->assertOk();
    }

    public function test_numero_invalide(): void
    {
        $this->postJson('/api/v1/auth/contribuable/otp', ['telephone' => '0707'])
            ->assertStatus(422)->assertJson(['code' => 'telephone_invalide']);
    }

    // ------------------------------------------------------------------
    // Session : 24 h d'inactivité, reprise par SMS
    // ------------------------------------------------------------------

    public function test_la_session_reste_active_tant_que_l_application_est_utilisee(): void
    {
        $jeton = $this->connecterContribuable();

        foreach (range(1, 3) as $i) {
            $this->travel(20)->hours();
            $this->nouvelleRequete()->withToken($jeton)->getJson('/api/v1/auth/me')->assertOk();
        }
    }

    public function test_contribuable_apres_24_h_d_inactivite_reprise_par_sms(): void
    {
        $jeton = $this->connecterContribuable();
        $this->travel(24)->hours();
        $this->travel(1)->minutes();

        $this->nouvelleRequete()->withToken($jeton)->getJson('/api/v1/contribuable/etablissements')
            ->assertStatus(401)
            ->assertJson(['code' => 'session_expiree', 'profil' => 'contribuable', 'reprise' => 'sms']);

        // Le jeton reste refusé ensuite.
        $this->nouvelleRequete()->withToken($jeton)->getJson('/api/v1/auth/me')
            ->assertStatus(401)->assertJson(['code' => 'session_expiree']);

        // Reprise : l'app envoie l'ancien jeton, le code part au numéro du compte.
        $this->postJson('/api/v1/auth/reprise/otp', ['ancien_jeton' => $jeton])
            ->assertOk()->assertJson(['telephone_masque' => '07 •• •• •• 07', 'profil' => 'contribuable']);

        $this->postJson('/api/v1/auth/reprise/verifier', ['ancien_jeton' => $jeton, 'code' => '0000'])
            ->assertStatus(422)->assertJson(['code' => 'otp_incorrect']);

        $nouveau = $this->postJson('/api/v1/auth/reprise/verifier', ['ancien_jeton' => $jeton, 'code' => '1234'])
            ->assertOk()->assertJsonPath('profil', 'contribuable')->json('jeton');

        $this->nouvelleRequete()->withToken($nouveau)->getJson('/api/v1/contribuable/etablissements')->assertOk();
        // L'ancien jeton ne sert plus à rien.
        $this->postJson('/api/v1/auth/reprise/otp', ['ancien_jeton' => $jeton])
            ->assertStatus(401)->assertJson(['code' => 'reprise_impossible']);
    }

    public function test_reprise_refusee_avec_un_jeton_encore_valide_ou_inconnu(): void
    {
        $jeton = $this->connecterContribuable();

        $this->postJson('/api/v1/auth/reprise/otp', ['ancien_jeton' => $jeton])
            ->assertStatus(401)->assertJson(['code' => 'reprise_impossible']);
        $this->postJson('/api/v1/auth/reprise/otp', ['ancien_jeton' => '99|inconnu'])
            ->assertStatus(401)->assertJson(['code' => 'reprise_impossible']);
    }

    public function test_reprise_impossible_apres_30_jours(): void
    {
        $jeton = $this->connecterContribuable();
        $this->travel(25)->hours();
        $this->nouvelleRequete()->withToken($jeton)->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->travel(31)->days();
        $this->postJson('/api/v1/auth/reprise/otp', ['ancien_jeton' => $jeton])
            ->assertStatus(401)->assertJson(['code' => 'reprise_impossible']);
    }

    public function test_jeton_absent_ou_invalide(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401)->assertJson(['code' => 'non_authentifie']);
        $this->nouvelleRequete()->withToken('1|faux')->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    // ------------------------------------------------------------------
    // Agent et bureau
    // ------------------------------------------------------------------

    /** Première connexion complète d'un agent : PIN puis code SMS. */
    private function connecterAgent(string $matricule = 'AGT-0012'): string
    {
        $r = $this->postJson('/api/v1/auth/agent/login', ['matricule' => $matricule, 'pin' => '1234']);
        if ($r->status() === 202) {
            $r = $this->postJson('/api/v1/auth/activation/verifier', ['jeton_activation' => $r->json('jeton_activation'), 'code' => '1234']);
        }

        return $r->assertOk()->json('jeton');
    }

    public function test_premiere_connexion_agent_le_numero_est_confirme_par_sms(): void
    {
        $r = $this->postJson('/api/v1/auth/agent/login', ['matricule' => 'agt-0012', 'pin' => '1234'])
            ->assertStatus(202)
            ->assertJson(['activation_requise' => true, 'telephone_masque' => '05 •• •• •• 12'])
            ->assertJsonMissingPath('jeton');
        $this->assertDatabaseHas('sms_envoyes', ['telephone' => '0505121212', 'objet' => 'otp']);

        $this->postJson('/api/v1/auth/activation/verifier', ['jeton_activation' => $r->json('jeton_activation'), 'code' => '0000'])
            ->assertStatus(422)->assertJson(['code' => 'otp_incorrect']);

        $this->postJson('/api/v1/auth/activation/verifier', ['jeton_activation' => $r->json('jeton_activation'), 'code' => '1234'])
            ->assertOk()
            ->assertJsonPath('profil', 'agent')
            ->assertJsonCount(8, 'compte.quartiers');

        $this->assertNotNull(Agent::firstWhere('matricule', 'AGT-0012')->telephone_verifie_at);

        // Connexions suivantes : le PIN suffit.
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/agent/login', ['matricule' => 'AGT-0012', 'pin' => '1234'])
            ->assertOk()->assertJsonStructure(['jeton']);
    }

    public function test_activation_expiree_et_renvoi_de_code(): void
    {
        $r = $this->postJson('/api/v1/auth/agent/login', ['matricule' => 'AGT-0012', 'pin' => '1234'])->assertStatus(202);

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/activation/renvoyer', ['jeton_activation' => $r->json('jeton_activation')])->assertOk();

        $this->travel(16)->minutes();
        $this->postJson('/api/v1/auth/activation/verifier', ['jeton_activation' => $r->json('jeton_activation'), 'code' => '1234'])
            ->assertStatus(422)->assertJson(['code' => 'activation_expiree']);
    }

    public function test_numero_d_agent_modifie_nouvelle_confirmation_obligatoire(): void
    {
        $this->connecterAgent();
        $agent = Agent::firstWhere('matricule', 'AGT-0012');
        $this->assertNotNull($agent->telephone_verifie_at);

        $agent->update(['telephone' => '0505999999']);
        $this->assertNull($agent->fresh()->telephone_verifie_at);

        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/agent/login', ['matricule' => 'AGT-0012', 'pin' => '1234'])
            ->assertStatus(202)->assertJson(['telephone_masque' => '05 •• •• •• 99']);
    }

    public function test_agent_apres_24_h_d_inactivite_reprise_par_sms(): void
    {
        $jeton = $this->connecterAgent();
        $this->nouvelleRequete()->withToken($jeton)->getJson('/api/v1/agent/etablissements')->assertOk();

        $this->travel(25)->hours();
        $this->nouvelleRequete()->withToken($jeton)->getJson('/api/v1/agent/etablissements')
            ->assertStatus(401)
            ->assertJson(['code' => 'session_expiree', 'profil' => 'agent', 'reprise' => 'sms']);

        $this->postJson('/api/v1/auth/reprise/otp', ['ancien_jeton' => $jeton])
            ->assertOk()->assertJson(['telephone_masque' => '05 •• •• •• 12', 'profil' => 'agent']);
        $nouveau = $this->postJson('/api/v1/auth/reprise/verifier', ['ancien_jeton' => $jeton, 'code' => '1234'])
            ->assertOk()->assertJsonPath('profil', 'agent')->json('jeton');

        $this->nouvelleRequete()->withToken($nouveau)->getJson('/api/v1/agent/etablissements')->assertOk();
    }

    public function test_pin_faux_et_blocage(): void
    {
        $this->postJson('/api/v1/auth/agent/login', ['matricule' => 'AGT-0012', 'pin' => '0000'])
            ->assertStatus(422)->assertJson(['code' => 'identifiants_incorrects', 'essais_restants' => 4]);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/auth/agent/login', ['matricule' => 'AGT-0012', 'pin' => '0000']);
        }
        $this->postJson('/api/v1/auth/agent/login', ['matricule' => 'AGT-0012', 'pin' => '1234'])
            ->assertStatus(429)->assertJson(['code' => 'compte_bloque']);
    }

    public function test_connexion_bureau_avec_activation_si_un_numero_est_renseigne(): void
    {
        // Sans numéro : connexion directe.
        $this->postJson('/api/v1/auth/admin/login', ['identifiant' => 'ADM-001', 'code' => '1234'])
            ->assertOk()->assertJsonPath('profil', 'admin')->assertJsonPath('compte.role', 'super_admin');

        Administrateur::firstWhere('identifiant', 'ADM-001')->update(['telephone' => '0708080808']);
        $this->travel(2)->minutes();
        $r = $this->postJson('/api/v1/auth/admin/login', ['identifiant' => 'ADM-001', 'code' => '1234'])->assertStatus(202);
        $this->postJson('/api/v1/auth/activation/verifier', ['jeton_activation' => $r->json('jeton_activation'), 'code' => '1234'])
            ->assertOk()->assertJsonPath('profil', 'admin');
    }

    public function test_un_profil_ne_peut_pas_utiliser_les_routes_d_un_autre(): void
    {
        $jetonAgent = $this->connecterAgent();
        $this->nouvelleRequete()->withToken($jetonAgent)->getJson('/api/v1/contribuable/etablissements')
            ->assertForbidden()->assertJson(['code' => 'acces_refuse']);
    }

    public function test_deconnexion_d_un_agent_termine_son_service(): void
    {
        $jeton = $this->connecterAgent();
        $agent = Agent::firstWhere('matricule', 'AGT-0012');
        $service = ServiceAgent::create(['agent_id' => $agent->id, 'debut' => now(), 'source' => 'GPS']);

        $this->nouvelleRequete()->withToken($jeton)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertNotNull($service->fresh()->fin);
        $this->assertSame('deconnexion', $service->fresh()->motif_fin);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    /** Oublie l'utilisateur mémorisé entre deux requêtes du même test (comme deux vrais appels HTTP). */
    private function nouvelleRequete(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }
}
