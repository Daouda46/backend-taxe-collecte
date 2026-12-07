<?php

namespace App\Enums;

enum StatutPaiement: string
{
    case EnAttente = 'en_attente';
    case Confirme = 'confirme';
    case Echoue = 'echoue';
    case Annule = 'annule';
    case Rembourse = 'rembourse';

    public function libelle(): string
    {
        return match ($this) {
            self::EnAttente => 'En attente',
            self::Confirme => 'Confirmé',
            self::Echoue => 'Échoué',
            self::Annule => 'Annulé',
            self::Rembourse => 'Remboursé',
        };
    }
}
