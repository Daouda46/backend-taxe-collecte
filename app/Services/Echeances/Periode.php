<?php

namespace App\Services\Echeances;

use App\Enums\Frequence;
use Carbon\CarbonImmutable;
use JsonSerializable;

/**
 * Une période de taxation. La clé est unique :
 * J:2026-11-25, S:2026-11-23, M:2026-11, T:2026-4, A:2026.
 */
final class Periode implements JsonSerializable
{
    public function __construct(
        public readonly string $cle,
        public readonly CarbonImmutable $debut,
        /** Dernier jour inclus de la période. */
        public readonly CarbonImmutable $fin,
    ) {}

    public function frequence(): Frequence
    {
        return Frequence::depuisPrefixe($this->cle[0]);
    }

    public function libelle(): string
    {
        return Periodes::libelle($this->cle);
    }

    public function libelleCourt(): string
    {
        return Periodes::libelleCourt($this->cle);
    }

    public function egale(Periode $autre): bool
    {
        return $this->cle === $autre->cle;
    }

    public function jsonSerialize(): array
    {
        return [
            'cle' => $this->cle,
            'debut' => $this->debut->toDateString(),
            'fin' => $this->fin->toDateString(),
            'libelle' => $this->libelle(),
            'libelle_court' => $this->libelleCourt(),
        ];
    }
}
