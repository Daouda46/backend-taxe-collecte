<?php

namespace App\Services\Echeances;

use App\Enums\Frequence;
use App\Models\Assujettissement;
use JsonSerializable;

/** Une ligne de devis : une taxe, les périodes à payer, le montant et la pénalité. */
final class LigneDevis implements JsonSerializable
{
    /**
     * @param  list<Periode>  $periodes
     * @param  array<string,int>  $penaliteParPeriode  clé de période => pénalité
     */
    public function __construct(
        public readonly Assujettissement $assujettissement,
        public readonly Frequence $frequence,
        public readonly array $periodes,
        public readonly int $montantPeriode,
        public readonly int $montant,
        public readonly int $penalite,
        public readonly array $penaliteParPeriode = [],
    ) {}

    public function nbPeriodes(): int
    {
        return count($this->periodes);
    }

    public function jsonSerialize(): array
    {
        return [
            'assujettissement_id' => $this->assujettissement->id,
            'taxe_code' => $this->assujettissement->taxe->code,
            'taxe_libelle' => $this->assujettissement->taxe->libelle,
            'frequence' => $this->frequence->value,
            'periodes' => $this->periodes,
            'nb_periodes' => $this->nbPeriodes(),
            'montant_periode' => $this->montantPeriode,
            'montant' => $this->montant,
            'penalite' => $this->penalite,
        ];
    }
}
