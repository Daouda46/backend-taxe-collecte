<?php

namespace App\Services\Echeances;

use App\Enums\Frequence;
use App\Enums\Operateur;
use App\Enums\StatutEtablissement;
use App\Models\Assujettissement;
use App\Models\ChangementFrequence;
use App\Models\Commune;
use App\Models\Contribuable;
use App\Models\Etablissement;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Calcul des échéances, du montant dû, des pénalités et des devis.
 * Portage fidèle de la logique de lib/services/app_state.dart.
 *
 * Pour éviter les requêtes en boucle, charger les établissements avec
 * Etablissement::avecEcheances() (commune, activité, taxes, périodes payées).
 */
class EcheanceService
{
    /** Antériorité maximale affichée pour une taxe journalière. */
    public const ANTERIORITE_JOURNALIERE_JOURS = 60;

    /** Valeurs par défaut si la commune n'est pas chargée. */
    public const TAUX_PENALITE = 0.10;

    public const DELAI_PENALITE_JOURS = 30;

    private ?CarbonImmutable $maintenantFixe = null;

    /** Fige la date de calcul (tests, recalcul historique). */
    public function aLaDate(CarbonInterface $date): static
    {
        $clone = clone $this;
        $clone->maintenantFixe = CarbonImmutable::instance($date);

        return $clone;
    }

    public function maintenant(): CarbonImmutable
    {
        return $this->maintenantFixe ?? CarbonImmutable::now();
    }

    // ---------------------------------------------------------------------
    // Changement de fréquence
    // ---------------------------------------------------------------------

    /** Applique un changement de fréquence lorsque sa date d'effet est atteinte. */
    public function appliquerChangement(Assujettissement $a): bool
    {
        $f = $a->frequence_a_venir;
        $d = $a->date_effet_changement;
        if ($f === null || $d === null || $this->maintenant()->lessThan($d->copy()->startOfDay())) {
            return false;
        }

        $a->frequence = $f;
        $a->date_debut = $d;
        $a->frequence_a_venir = null;
        $a->date_effet_changement = null;
        if ($a->exists) {
            $a->save();
            ChangementFrequence::query()
                ->where('assujettissement_id', $a->id)
                ->where('statut', 'programme')
                ->update(['statut' => 'applique', 'updated_at' => now()]);
        }

        return true;
    }

    /**
     * Le changement de fréquence prend effet au début du mois suivant
     * (trimestre suivant, ou 1er janvier pour l'annuel), et seulement
     * si l'établissement n'a pas de retard sur cette taxe.
     *
     * @return string|null message d'erreur, ou null si accepté
     */
    public function demanderChangementFrequence(Assujettissement $a, Frequence $f, ?Model $demandeur = null): ?string
    {
        $taxe = $a->taxe;
        if (! $taxe->autorise($f)) {
            return "La fréquence « {$f->libelle()} » n’est pas autorisée pour la taxe {$taxe->libelle}.";
        }

        $etat = $this->etatTaxe($a);
        if ($etat->enRetard()) {
            return 'Réglez d’abord vos '.count($etat->retards).' période(s) en retard.';
        }

        if ($f === $a->frequence) {
            $a->frequence_a_venir = null;
            $a->date_effet_changement = null;
            if ($a->exists) {
                $a->save();
                $a->changementsFrequence()->where('statut', 'programme')->update(['statut' => 'annule']);
            }

            return null;
        }

        $now = $this->maintenant();
        $effet = $now->startOfMonth()->addMonthNoOverflow();
        if ($f === Frequence::Trimestrielle) {
            $q = intdiv($now->month - 1, 3) + 1;
            $effet = $now->setDate($now->year, $q * 3, 1)->addMonthNoOverflow()->startOfDay();
        } elseif ($f === Frequence::Annuelle) {
            $effet = $now->setDate($now->year + 1, 1, 1)->startOfDay();
        }

        $ancienne = $a->frequence;
        $a->frequence_a_venir = $f;
        $a->date_effet_changement = $effet;
        if ($a->exists) {
            $a->save();
            $a->changementsFrequence()->where('statut', 'programme')->update(['statut' => 'annule']);
            $a->changementsFrequence()->create([
                'ancienne_frequence' => $ancienne,
                'nouvelle_frequence' => $f,
                'date_effet' => $effet,
                'statut' => 'programme',
                'demande_par_type' => $demandeur ? strtolower(class_basename($demandeur)) : null,
                'demande_par_id' => $demandeur?->getKey(),
            ]);
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // État d'une taxe
    // ---------------------------------------------------------------------

    public function etatTaxe(Assujettissement $a): EtatTaxe
    {
        $this->appliquerChangement($a);

        $now = $this->maintenant();
        $taxe = $a->taxe;
        $mp = Periodes::montant($taxe->tarif_mensuel, $a->frequence);
        $courante = Periodes::courante($a->frequence, $now);
        $dateDebut = CarbonImmutable::instance($a->date_debut)->startOfDay();
        $nonEncoreDue = $a->exonere || $dateDebut->greaterThan($now);

        if ($nonEncoreDue) {
            return new EtatTaxe($a, $taxe, [], $courante, true, $mp, 0, true);
        }

        // Pour le journalier, on limite l'antériorité affichée à 60 jours.
        $limite = $a->frequence === Frequence::Journaliere
            ? Periodes::jour($now)->subDays(self::ANTERIORITE_JOURNALIERE_JOURS)
            : $dateDebut;
        $debut = $dateDebut->greaterThan($limite) ? $dateDebut : $limite;

        $payees = $a->clesPayees();
        $retards = [];
        $penalites = 0;
        $commune = $this->commune($a);
        foreach (Periodes::entre($a->frequence, $debut, $now) as $p) {
            if ($p->cle !== $courante->cle && ! isset($payees[$p->cle])) {
                $retards[] = $p;
                $penalites += $this->penalite($p, $mp, $commune);
            }
        }

        return new EtatTaxe(
            $a, $taxe, $retards, $courante, isset($payees[$courante->cle]), $mp, $penalites, false,
        );
    }

    /** Pénalité (10 % par défaut) sur une période échue depuis plus de 30 jours. */
    public function penalite(Periode $p, int $montantPeriode, ?Commune $commune = null): int
    {
        $taux = $commune?->taux_penalite ?? self::TAUX_PENALITE;
        $delai = $commune?->delai_penalite_jours ?? self::DELAI_PENALITE_JOURS;
        // Même calcul que Dart : nombre de jours entiers écoulés depuis le dernier jour (00:00).
        $retard = (int) floor($p->fin->diffInSeconds($this->maintenant(), false) / 86400);

        return $retard > $delai ? (int) round($montantPeriode * $taux) : 0;
    }

    // ---------------------------------------------------------------------
    // Établissement
    // ---------------------------------------------------------------------

    /** @return list<EtatTaxe> */
    public function etatsTaxes(Etablissement $e): array
    {
        return $e->assujettissements
            ->filter(fn (Assujettissement $a) => $a->actif ?? true)
            ->map(fn (Assujettissement $a) => $this->etatTaxe($a->setRelation('etablissement', $e)))
            ->values()
            ->all();
    }

    public function montantDu(Etablissement $e): int
    {
        if ($e->ferme || ! $e->valide) {
            return 0;
        }

        return array_sum(array_map(fn (EtatTaxe $x) => $x->montantDu(), $this->etatsTaxes($e)));
    }

    public function nbPeriodesEnRetard(Etablissement $e): int
    {
        return array_sum(array_map(fn (EtatTaxe $x) => count($x->retards), $this->etatsTaxes($e)));
    }

    public function statut(Etablissement $e): StatutEtablissement
    {
        if (! $e->valide) {
            return StatutEtablissement::EnValidation;
        }
        if ($e->ferme) {
            return StatutEtablissement::Ferme;
        }
        $etats = $this->etatsTaxes($e);
        foreach ($etats as $x) {
            if ($x->enRetard()) {
                return StatutEtablissement::EnRetard;
            }
        }
        foreach ($etats as $x) {
            if ($x->nbImpayes() > 0) {
                return StatutEtablissement::APayer;
            }
        }

        return StatutEtablissement::AJour;
    }

    /** Prochaine date limite (fin de la première période non payée). */
    public function prochaineEcheance(Etablissement $e): ?CarbonImmutable
    {
        $res = null;
        foreach ($this->etatsTaxes($e) as $x) {
            if ($x->nonEncoreDue) {
                continue;
            }
            $p = $x->courantePayee
                ? Periodes::suivante($x->courante, $x->assujettissement->frequence)
                : $x->courante;
            if ($res === null || $p->fin->lessThan($res)) {
                $res = $p->fin;
            }
        }

        return $res;
    }

    /**
     * Les $n prochaines périodes à payer : d'abord les retards (plus anciens en premier),
     * puis la période en cours, puis les périodes futures (paiement d'avance).
     *
     * @return list<Periode>
     */
    public function periodesAPayer(Assujettissement $a, int $n): array
    {
        $etat = $this->etatTaxe($a);
        $res = $etat->retards;
        $p = $etat->courante;
        $dateDebut = CarbonImmutable::instance($a->date_debut)->startOfDay();
        if ($etat->nonEncoreDue && $dateDebut->greaterThan($this->maintenant())) {
            $p = Periodes::courante($a->frequence, $dateDebut);
        }

        $payees = $a->clesPayees();
        for ($garde = 0; count($res) < $n && $garde < 1000; $garde++) {
            if (! isset($payees[$p->cle])) {
                $res[] = $p;
            }
            $p = Periodes::suivante($p, $a->frequence);
        }

        return array_slice($res, 0, $n);
    }

    /**
     * Sélection proposée par défaut : toutes les périodes dues de chaque taxe,
     * ou une période de la première taxe non exonérée si tout est à jour.
     *
     * @return array<string,int> code de la taxe => nombre de périodes
     */
    public function selectionParDefaut(Etablissement $e): array
    {
        $res = [];
        $etats = $this->etatsTaxes($e);
        foreach ($etats as $x) {
            if ($x->nbImpayes() > 0) {
                $res[$x->taxe->code] = $x->nbImpayes();
            }
        }
        if ($res === []) {
            foreach ($etats as $x) {
                if (! $x->assujettissement->exonere) {
                    $res[$x->taxe->code] = 1;
                    break;
                }
            }
        }

        return $res;
    }

    /**
     * Calcule le devis. Le montant est TOUJOURS recalculé ici : on ne fait jamais
     * confiance au montant envoyé par le téléphone.
     *
     * @param  array<string,int>  $selection  code de la taxe => nombre de périodes
     */
    public function devis(Etablissement $e, array $selection, Operateur $operateur): Devis
    {
        $commune = $e->commune;
        $lignes = [];
        foreach ($e->assujettissements as $a) {
            $a->setRelation('etablissement', $e);
            $n = (int) ($selection[$a->taxe->code] ?? 0);
            if ($n <= 0 || $a->exonere) {
                continue;
            }
            $mp = Periodes::montant($a->taxe->tarif_mensuel, $a->frequence);
            $periodes = $this->periodesAPayer($a, $n);
            $parPeriode = [];
            foreach ($periodes as $p) {
                $parPeriode[$p->cle] = $this->penalite($p, $mp, $commune);
            }
            $lignes[] = new LigneDevis(
                $a, $a->frequence, $periodes, $mp, $mp * count($periodes), array_sum($parPeriode), $parPeriode,
            );
        }

        $base = array_sum(array_map(fn (LigneDevis $l) => $l->montant + $l->penalite, $lignes));
        $fraisALaCharge = $commune?->frais_a_charge_contribuable ?? true;
        $frais = $fraisALaCharge ? (int) round($base * $operateur->tauxFrais()) : 0;

        return new Devis($lignes, $frais, $operateur);
    }

    // ---------------------------------------------------------------------
    // Contribuable
    // ---------------------------------------------------------------------

    /** Vrai si tous les établissements validés et ouverts du contribuable sont sans retard. */
    public function estEnRegle(Contribuable $c): bool
    {
        $etabs = $c->etablissements()->avecEcheances()->actifs()->get();

        return $etabs->isNotEmpty()
            && $etabs->every(fn (Etablissement $e) => $this->nbPeriodesEnRetard($e) === 0);
    }

    /** Résumé utilisé par les écrans « Mes établissements » et la tournée de l'agent. */
    public function resume(Etablissement $e): array
    {
        return [
            'statut' => $this->statut($e)->value,
            'statut_libelle' => $this->statut($e)->libelle(),
            'montant_du' => $this->montantDu($e),
            'nb_periodes_en_retard' => $this->nbPeriodesEnRetard($e),
            'prochaine_echeance' => $this->prochaineEcheance($e)?->toDateString(),
            'taxes' => $this->etatsTaxes($e),
        ];
    }

    private function commune(Assujettissement $a): ?Commune
    {
        return $a->relationLoaded('etablissement') ? $a->etablissement?->commune : null;
    }
}
