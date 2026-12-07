<?php

namespace App\Services\Paiements;

use App\Enums\Operateur;
use App\Services\Paiements\Operateurs\MoovMoneyConnecteur;
use App\Services\Paiements\Operateurs\MtnMomoConnecteur;
use App\Services\Paiements\Operateurs\OrangeMoneyConnecteur;
use App\Services\Paiements\Operateurs\WaveConnecteur;
use InvalidArgumentException;

/** Choisit le connecteur d'un opérateur selon taxe.paiement.operateurs.{operateur}.mode. */
class Passerelles
{
    public function pour(Operateur $operateur): Passerelle
    {
        if (! $operateur->estMobileMoney()) {
            throw new InvalidArgumentException('Pas de passerelle pour les espèces.');
        }

        if ($this->mode($operateur) === 'simulation') {
            return app(PasserelleSimulation::class);
        }

        return app(match ($operateur) {
            Operateur::Wave => WaveConnecteur::class,
            Operateur::MtnMomo => MtnMomoConnecteur::class,
            Operateur::OrangeMoney => OrangeMoneyConnecteur::class,
            Operateur::MoovMoney => MoovMoneyConnecteur::class,
        });
    }

    public function mode(Operateur $operateur): string
    {
        $mode = config("taxe.paiement.operateurs.{$operateur->value}.mode") ?: config('taxe.paiement.mode', 'simulation');
        if (! in_array($mode, ['simulation', 'direct'], true)) {
            throw new InvalidArgumentException("Mode de paiement inconnu pour {$operateur->value} : $mode (simulation ou direct).");
        }

        return $mode;
    }
}
