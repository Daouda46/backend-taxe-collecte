<?php

namespace App\Services\Echeances;

use App\Enums\Operateur;
use JsonSerializable;

/** Montant détaillé avant paiement. */
final class Devis implements JsonSerializable
{
    /** @param list<LigneDevis> $lignes */
    public function __construct(
        public readonly array $lignes,
        public readonly int $frais,
        public readonly Operateur $operateur,
    ) {}

    public function sousTotal(): int
    {
        return array_sum(array_map(fn (LigneDevis $l) => $l->montant, $this->lignes));
    }

    public function penalites(): int
    {
        return array_sum(array_map(fn (LigneDevis $l) => $l->penalite, $this->lignes));
    }

    public function total(): int
    {
        return $this->sousTotal() + $this->penalites() + $this->frais;
    }

    public function nbPeriodes(): int
    {
        return array_sum(array_map(fn (LigneDevis $l) => $l->nbPeriodes(), $this->lignes));
    }

    public function vide(): bool
    {
        return $this->lignes === [];
    }

    public function jsonSerialize(): array
    {
        return [
            'operateur' => $this->operateur->value,
            'lignes' => $this->lignes,
            'nb_periodes' => $this->nbPeriodes(),
            'sous_total' => $this->sousTotal(),
            'penalites' => $this->penalites(),
            'frais' => $this->frais,
            'total' => $this->total(),
        ];
    }
}
