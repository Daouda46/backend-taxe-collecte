<?php

namespace App\Enums;

/** Moyen de paiement. Les taux de frais sont des données de test, à négocier avec chaque opérateur. */
enum Operateur: string
{
    case Wave = 'wave';
    case OrangeMoney = 'orange_money';
    case MtnMomo = 'mtn_momo';
    case MoovMoney = 'moov_money';
    case Especes = 'especes';

    public function libelle(): string
    {
        return match ($this) {
            self::Wave => 'Wave',
            self::OrangeMoney => 'Orange Money',
            self::MtnMomo => 'MTN MoMo',
            self::MoovMoney => 'Moov Money',
            self::Especes => 'Espèces',
        };
    }

    public function tauxFrais(): float
    {
        return match ($this) {
            self::Wave => 0.01,
            self::OrangeMoney, self::MtnMomo, self::MoovMoney => 0.015,
            self::Especes => 0.0,
        };
    }

    public function prefixeReference(): string
    {
        return match ($this) {
            self::Wave => 'WV',
            self::OrangeMoney => 'OM',
            self::MtnMomo => 'MP',
            self::MoovMoney => 'MV',
            self::Especes => 'ESP',
        };
    }

    /** Consigne affichée pendant la validation sur le téléphone. */
    public function consigne(): string
    {
        return match ($this) {
            self::Wave => 'Une notification Wave va s’afficher sur le téléphone. Ouvrez l’application Wave et validez le paiement.',
            self::OrangeMoney => 'Un message Orange Money va s’afficher. Saisissez votre code secret pour confirmer (ou composez #144#).',
            self::MtnMomo => 'Une demande MTN MoMo va s’afficher. Saisissez votre code PIN pour confirmer (ou composez *133#).',
            self::MoovMoney => 'Une demande Moov Money va s’afficher. Saisissez votre code secret pour confirmer (ou composez *155#).',
            self::Especes => 'Encaissement en espèces par l’agent. Un reçu imprimé et un SMS sont remis au contribuable.',
        };
    }

    public function estMobileMoney(): bool
    {
        return $this !== self::Especes;
    }
}
