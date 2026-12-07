<?php

namespace App\Services\Echeances;

use App\Models\Assujettissement;
use App\Models\Taxe;
use JsonSerializable;

/** Situation d'une taxe pour un établissement à une date donnée. */
final class EtatTaxe implements JsonSerializable
{
    /** @param list<Periode> $retards Périodes échues non payées, de la plus ancienne à la plus récente. */
    public function __construct(
        public readonly Assujettissement $assujettissement,
        public readonly Taxe $taxe,
        public readonly array $retards,
        public readonly Periode $courante,
        public readonly bool $courantePayee,
        public readonly int $montantPeriode,
        public readonly int $penalites,
        public readonly bool $nonEncoreDue,
    ) {}

    public function nbImpayes(): int
    {
        return count($this->retards) + ($this->courantePayee || $this->nonEncoreDue ? 0 : 1);
    }

    public function montantDu(): int
    {
        return $this->montantPeriode * $this->nbImpayes() + $this->penalites;
    }

    public function enRetard(): bool
    {
        return $this->retards !== [];
    }

    public function jsonSerialize(): array
    {
        return [
            'assujettissement_id' => $this->assujettissement->id,
            'taxe' => ['id' => $this->taxe->id, 'code' => $this->taxe->code, 'libelle' => $this->taxe->libelle],
            'frequence' => $this->assujettissement->frequence->value,
            'exonere' => (bool) $this->assujettissement->exonere,
            'montant_periode' => $this->montantPeriode,
            'courante' => $this->courante,
            'courante_payee' => $this->courantePayee,
            'retards' => $this->retards,
            'nb_impayes' => $this->nbImpayes(),
            'penalites' => $this->penalites,
            'montant_du' => $this->montantDu(),
            'en_retard' => $this->enRetard(),
            'non_encore_due' => $this->nonEncoreDue,
            'frequence_a_venir' => $this->assujettissement->frequence_a_venir?->value,
            'date_effet_changement' => $this->assujettissement->date_effet_changement?->toDateString(),
        ];
    }
}
