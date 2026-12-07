<?php

namespace Tests\Feature;

use App\Enums\Frequence;
use App\Enums\Operateur;
use App\Enums\StatutEtablissement;
use App\Models\Activite;
use App\Models\Assujettissement;
use App\Models\Commune;
use App\Models\Contribuable;
use App\Models\Etablissement;
use App\Models\Quartier;
use App\Models\Taxe;
use App\Services\Echeances\EcheanceService;
use App\Services\Echeances\Periodes;
use Carbon\CarbonImmutable;
use Database\Seeders\ComptesTestSeeder;
use Database\Seeders\MairieSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Scénario au lundi 7 décembre 2026, 10 h :
 *  - TFPCA (5 000 FCFA / mois) depuis le 1er septembre, septembre payé :
 *    octobre en retard (+ 10 % de pénalité, échu depuis plus de 30 jours),
 *    novembre en retard (sans pénalité), décembre à payer.
 *  - DPM journalier (6 000 / mois → 250 / jour) depuis le mardi 1er décembre,
 *    payé du 1er au 4 : samedi 5 en retard, lundi 7 à payer (dimanche 6 non taxable).
 */
class EcheanceServiceTest extends TestCase
{
    use RefreshDatabase;

    private EcheanceService $service;

    private Etablissement $etab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([MairieSeeder::class, ComptesTestSeeder::class]);

        $this->service = app(EcheanceService::class)->aLaDate(CarbonImmutable::parse('2026-12-07 10:00'));

        $commune = Commune::firstWhere('code', 'KRG');
        $this->etab = Etablissement::create([
            'commune_id' => $commune->id,
            'code' => 'ETB-KRG-09001',
            'activite_id' => Activite::firstWhere('code', 'boutique.alimentation-generale')->id,
            'quartier_id' => Quartier::firstWhere('code', 'commerce')->id,
            'lat' => 9.4585,
            'lng' => -5.6305,
            'contribuable_id' => Contribuable::firstWhere('telephone', '0707070707')->id,
            'proprietaire_nom' => 'Coulibaly Awa',
            'proprietaire_tel' => '0707070707',
            'date_recensement' => '2026-09-01 09:00',
        ]);

        $tfpca = $this->assujettir('TFPCA', Frequence::Mensuelle, '2026-09-01');
        $this->payer($tfpca, ['M:2026-09']);

        $dpm = $this->assujettir('DPM', Frequence::Journaliere, '2026-12-01');
        $this->payer($dpm, ['J:2026-12-01', 'J:2026-12-02', 'J:2026-12-03', 'J:2026-12-04']);
    }

    private function assujettir(string $code, Frequence $f, string $debut): Assujettissement
    {
        return $this->etab->assujettissements()->create([
            'taxe_id' => Taxe::firstWhere('code', $code)->id,
            'frequence' => $f,
            'date_debut' => $debut,
        ]);
    }

    private function payer(Assujettissement $a, array $cles): void
    {
        foreach ($cles as $cle) {
            $p = Periodes::depuisCle($cle);
            $a->periodesPayees()->create([
                'cle_periode' => $cle,
                'date_debut' => $p->debut,
                'date_fin' => $p->fin,
                'montant' => Periodes::montant($a->taxe->tarif_mensuel, $a->frequence),
            ]);
        }
    }

    private function etab(): Etablissement
    {
        return Etablissement::avecEcheances()->findOrFail($this->etab->id);
    }

    private function assuj(string $code): Assujettissement
    {
        return $this->etab()->assujettissements->first(fn ($a) => $a->taxe->code === $code);
    }

    public function test_retards_penalites_et_montant_du(): void
    {
        $etats = collect($this->service->etatsTaxes($this->etab()))->keyBy(fn ($x) => $x->taxe->code);

        $tfpca = $etats['TFPCA'];
        $this->assertSame(['M:2026-10', 'M:2026-11'], array_map(fn ($p) => $p->cle, $tfpca->retards));
        $this->assertSame('M:2026-12', $tfpca->courante->cle);
        $this->assertFalse($tfpca->courantePayee);
        $this->assertSame(500, $tfpca->penalites); // 10 % d'octobre seulement
        $this->assertSame(15500, $tfpca->montantDu());

        $dpm = $etats['DPM'];
        $this->assertSame(['J:2026-12-05'], array_map(fn ($p) => $p->cle, $dpm->retards));
        $this->assertSame('J:2026-12-07', $dpm->courante->cle);
        $this->assertSame(500, $dpm->montantDu());

        $this->assertSame(16000, $this->service->montantDu($this->etab()));
        $this->assertSame(3, $this->service->nbPeriodesEnRetard($this->etab()));
        $this->assertSame(StatutEtablissement::EnRetard, $this->service->statut($this->etab()));
    }

    public function test_devis_par_defaut_avec_frais_wave(): void
    {
        $e = $this->etab();
        $selection = $this->service->selectionParDefaut($e);
        $this->assertEquals(['TFPCA' => 3, 'DPM' => 2], $selection);

        $devis = $this->service->devis($e, $selection, Operateur::Wave);
        $this->assertSame(15500, $devis->sousTotal()); // 3 × 5 000 + 2 × 250
        $this->assertSame(500, $devis->penalites());
        $this->assertSame(160, $devis->frais);        // 1 % de 16 000
        $this->assertSame(16160, $devis->total());
        $this->assertSame(5, $devis->nbPeriodes());

        $especes = $this->service->devis($e, $selection, Operateur::Especes);
        $this->assertSame(0, $especes->frais);
    }

    public function test_periodes_a_payer_retards_puis_courante_puis_avance(): void
    {
        $cles = array_map(fn ($p) => $p->cle, $this->service->periodesAPayer($this->assuj('TFPCA'), 5));

        $this->assertSame(['M:2026-10', 'M:2026-11', 'M:2026-12', 'M:2027-01', 'M:2027-02'], $cles);
    }

    public function test_un_etablissement_solde_est_a_jour(): void
    {
        $this->payer($this->assuj('TFPCA'), ['M:2026-10', 'M:2026-11', 'M:2026-12']);
        $this->payer($this->assuj('DPM'), ['J:2026-12-05', 'J:2026-12-07']);

        $e = $this->etab();
        $this->assertSame(0, $this->service->montantDu($e));
        $this->assertSame(StatutEtablissement::AJour, $this->service->statut($e));
        $this->assertSame('2026-12-08', $this->service->prochaineEcheance($e)->toDateString());
        $this->assertTrue($this->service->estEnRegle($e->contribuable));
        // Tout est payé : on propose une période d'avance sur la première taxe.
        $this->assertCount(1, $this->service->selectionParDefaut($e));
    }

    public function test_seulement_la_periode_courante_due_donne_a_payer(): void
    {
        $this->payer($this->assuj('TFPCA'), ['M:2026-10', 'M:2026-11']);
        $this->payer($this->assuj('DPM'), ['J:2026-12-05']);

        $this->assertSame(StatutEtablissement::APayer, $this->service->statut($this->etab()));
        // « En règle » = aucun retard, même si la période en cours reste à payer.
        $this->assertTrue($this->service->estEnRegle($this->etab()->contribuable));
    }

    public function test_ferme_ou_non_valide_ne_doit_rien(): void
    {
        $this->etab->update(['ferme' => true]);
        $this->assertSame(0, $this->service->montantDu($this->etab()));
        $this->assertSame(StatutEtablissement::Ferme, $this->service->statut($this->etab()));

        $this->etab->update(['ferme' => false, 'valide' => false]);
        $this->assertSame(0, $this->service->montantDu($this->etab()));
        $this->assertSame(StatutEtablissement::EnValidation, $this->service->statut($this->etab()));
    }

    public function test_une_taxe_exoneree_n_est_pas_due(): void
    {
        $this->assuj('TFPCA')->update(['exonere' => true]);

        $this->assertSame(500, $this->service->montantDu($this->etab())); // reste le DPM
        $this->assertArrayNotHasKey('TFPCA', $this->service->selectionParDefaut($this->etab()));
    }

    public function test_changement_de_frequence_refuse_en_cas_de_retard(): void
    {
        $erreur = $this->service->demanderChangementFrequence($this->assuj('TFPCA'), Frequence::Annuelle);

        $this->assertSame('Réglez d’abord vos 2 période(s) en retard.', $erreur);
    }

    public function test_changement_de_frequence_refuse_si_non_autorisee(): void
    {
        $erreur = $this->service->demanderChangementFrequence($this->assuj('TFPCA'), Frequence::Journaliere);

        $this->assertStringContainsString('n’est pas autorisée', $erreur);
    }

    public function test_changement_de_frequence_programme_puis_applique(): void
    {
        $this->payer($this->assuj('TFPCA'), ['M:2026-10', 'M:2026-11']);

        $this->assertNull($this->service->demanderChangementFrequence($this->assuj('TFPCA'), Frequence::Trimestrielle));
        $a = $this->assuj('TFPCA');
        $this->assertSame(Frequence::Trimestrielle, $a->frequence_a_venir);
        $this->assertSame('2027-01-01', $a->date_effet_changement->toDateString());
        $this->assertDatabaseHas('changements_frequence', ['assujettissement_id' => $a->id, 'statut' => 'programme']);

        // Avant la date d'effet : rien ne change.
        $this->assertSame(Frequence::Mensuelle, $this->service->etatTaxe($a)->assujettissement->frequence);

        // Le 5 janvier 2027 : la taxe devient trimestrielle à partir du 1er janvier.
        $etat = app(EcheanceService::class)->aLaDate(CarbonImmutable::parse('2027-01-05'))->etatTaxe($this->assuj('TFPCA'));
        $this->assertSame(Frequence::Trimestrielle, $etat->assujettissement->frequence);
        $this->assertSame('T:2027-1', $etat->courante->cle);
        $this->assertSame(14700, $etat->montantPeriode); // 5 000 × 3 × 0,98
        $this->assertSame([], $etat->retards);
        $this->assertDatabaseHas('changements_frequence', ['assujettissement_id' => $a->id, 'statut' => 'applique']);
    }

    public function test_anteriorite_journaliere_limitee_a_60_jours(): void
    {
        $a = $this->assuj('DPM');
        $a->update(['date_debut' => '2026-01-01']);
        $a->periodesPayees()->delete();

        $etat = $this->service->etatTaxe($this->assuj('DPM'));
        $premier = $etat->retards[0]->debut;
        $this->assertTrue($premier->greaterThanOrEqualTo(CarbonImmutable::parse('2026-10-08')));
    }
}
