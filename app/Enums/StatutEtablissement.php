<?php

namespace App\Enums;

/** Statut calculé d'un établissement (jamais stocké : il dépend de la date du jour). */
enum StatutEtablissement: string
{
    case AJour = 'a_jour';
    case APayer = 'a_payer';
    case EnRetard = 'en_retard';
    case Ferme = 'ferme';
    case EnValidation = 'en_validation';

    public function libelle(): string
    {
        return match ($this) {
            self::AJour => 'À jour',
            self::APayer => 'À payer',
            self::EnRetard => 'En retard',
            self::Ferme => 'Fermé',
            self::EnValidation => 'En validation',
        };
    }

    /** Ordre de priorité pour la tournée de l'agent (le plus urgent d'abord). */
    public function priorite(): int
    {
        return match ($this) {
            self::EnRetard => 0,
            self::APayer => 1,
            self::EnValidation => 2,
            self::AJour => 3,
            self::Ferme => 4,
        };
    }
}
