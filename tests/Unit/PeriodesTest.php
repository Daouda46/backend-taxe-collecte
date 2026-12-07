<?php

namespace Tests\Unit;

use App\Enums\Frequence;
use App\Services\Echeances\Periodes;
use App\Support\Geo;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** Reprend les règles de lib/services/periodes.dart et les tests Flutter. */
class PeriodesTest extends TestCase
{
    public function test_une_taxe_journaliere_ne_compte_pas_le_dimanche(): void
    {
        $dimanche = CarbonImmutable::parse('2026-11-29 15:00');
        $p = Periodes::courante(Frequence::Journaliere, $dimanche);

        $this->assertSame('J:2026-11-28', $p->cle);
        $this->assertSame(6, $p->debut->dayOfWeekIso); // samedi
    }

    public function test_apres_le_samedi_vient_le_lundi(): void
    {
        $samedi = Periodes::courante(Frequence::Journaliere, CarbonImmutable::parse('2026-11-28'));
        $this->assertSame('J:2026-11-30', Periodes::suivante($samedi, Frequence::Journaliere)->cle);
    }

    public function test_cles_des_periodes(): void
    {
        $d = CarbonImmutable::parse('2026-11-25 10:00'); // mercredi

        $this->assertSame('J:2026-11-25', Periodes::courante(Frequence::Journaliere, $d)->cle);
        $this->assertSame('S:2026-11-23', Periodes::courante(Frequence::Hebdomadaire, $d)->cle);
        $this->assertSame('M:2026-11', Periodes::courante(Frequence::Mensuelle, $d)->cle);
        $this->assertSame('T:2026-4', Periodes::courante(Frequence::Trimestrielle, $d)->cle);
        $this->assertSame('A:2026', Periodes::courante(Frequence::Annuelle, $d)->cle);
    }

    public function test_bornes_des_periodes(): void
    {
        $d = CarbonImmutable::parse('2026-02-11');

        $s = Periodes::courante(Frequence::Hebdomadaire, $d);
        $this->assertSame(['2026-02-09', '2026-02-15'], [$s->debut->toDateString(), $s->fin->toDateString()]);

        $m = Periodes::courante(Frequence::Mensuelle, $d);
        $this->assertSame(['2026-02-01', '2026-02-28'], [$m->debut->toDateString(), $m->fin->toDateString()]);

        $t = Periodes::courante(Frequence::Trimestrielle, $d);
        $this->assertSame(['2026-01-01', '2026-03-31'], [$t->debut->toDateString(), $t->fin->toDateString()]);

        $a = Periodes::courante(Frequence::Annuelle, $d);
        $this->assertSame(['2026-01-01', '2026-12-31'], [$a->debut->toDateString(), $a->fin->toDateString()]);
    }

    public function test_entre_saute_les_dimanches(): void
    {
        $periodes = Periodes::entre(
            Frequence::Journaliere,
            CarbonImmutable::parse('2026-11-23'), // lundi
            CarbonImmutable::parse('2026-11-30'), // lundi suivant
        );

        $this->assertCount(7, $periodes); // 6 jours + le lundi, sans le dimanche
        $this->assertNotContains('J:2026-11-29', array_map(fn ($p) => $p->cle, $periodes));
    }

    public function test_entre_avec_debut_apres_fin_est_vide(): void
    {
        $this->assertSame([], Periodes::entre(
            Frequence::Mensuelle, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-11-01'),
        ));
    }

    public function test_depuis_cle_retrouve_la_meme_periode(): void
    {
        $d = CarbonImmutable::parse('2026-08-19');
        foreach (Frequence::cases() as $f) {
            $p = Periodes::courante($f, $d);
            $q = Periodes::depuisCle($p->cle);
            $this->assertSame($p->debut->toDateString(), $q->debut->toDateString(), $p->cle);
            $this->assertSame($p->fin->toDateString(), $q->fin->toDateString(), $p->cle);
        }
    }

    public function test_montants_deduits_du_tarif_mensuel(): void
    {
        $this->assertSame(6000, Periodes::montant(6000, Frequence::Mensuelle));
        $this->assertSame(250, Periodes::montant(6000, Frequence::Journaliere));   // 230,77 arrondi à 250
        $this->assertSame(1400, Periodes::montant(6000, Frequence::Hebdomadaire)); // 1384,6 arrondi à 1400
        $this->assertSame(17650, Periodes::montant(6000, Frequence::Trimestrielle)); // 17 640 (remise 2 %) arrondi
        $this->assertSame(68400, Periodes::montant(6000, Frequence::Annuelle));    // remise 5 %
    }

    public function test_arrondi_au_multiple_de_25_superieur(): void
    {
        $this->assertSame(25, Periodes::arrondi(1));
        $this->assertSame(100, Periodes::arrondi(100));
        $this->assertSame(125, Periodes::arrondi(100.01));
    }

    public function test_libelles(): void
    {
        $this->assertSame('Mercredi 25 novembre', Periodes::libelle('J:2026-11-25'));
        $this->assertSame('Semaine du 23 novembre', Periodes::libelle('S:2026-11-23'));
        $this->assertSame('novembre 2026', Periodes::libelle('M:2026-11'));
        $this->assertSame('4e trimestre 2026', Periodes::libelle('T:2026-4'));
        $this->assertSame('Année 2026', Periodes::libelle('A:2026'));
        $this->assertSame('T4 2026', Periodes::libelleCourt('T:2026-4'));
    }

    public function test_point_dans_polygone(): void
    {
        $carre = [[0, 0], [0, 1], [1, 1], [1, 0]];
        $this->assertTrue(Geo::pointDansPolygone(0.5, 0.5, $carre));
        $this->assertFalse(Geo::pointDansPolygone(1.5, 0.5, $carre));
        $this->assertEqualsWithDelta(111195, Geo::distanceMetres(0, 0, 1, 0), 100);
    }
}
