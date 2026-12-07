<?php

namespace App\Enums;

/** Fréquence de paiement d'une taxe (reprise de l'app Flutter). */
enum Frequence: string
{
    case Journaliere = 'journaliere';
    case Hebdomadaire = 'hebdomadaire';
    case Mensuelle = 'mensuelle';
    case Trimestrielle = 'trimestrielle';
    case Annuelle = 'annuelle';

    public function libelle(): string
    {
        return match ($this) {
            self::Journaliere => 'Journalier',
            self::Hebdomadaire => 'Hebdomadaire',
            self::Mensuelle => 'Mensuel',
            self::Trimestrielle => 'Trimestriel',
            self::Annuelle => 'Annuel',
        };
    }

    public function unite(int $n = 1): string
    {
        return match ($this) {
            self::Journaliere => $n > 1 ? 'jours' : 'jour',
            self::Hebdomadaire => $n > 1 ? 'semaines' : 'semaine',
            self::Mensuelle => 'mois',
            self::Trimestrielle => $n > 1 ? 'trimestres' : 'trimestre',
            self::Annuelle => $n > 1 ? 'ans' : 'an',
        };
    }

    /** Lettre qui préfixe la clé d'une période : J, S, M, T, A. */
    public function prefixeCle(): string
    {
        return match ($this) {
            self::Journaliere => 'J',
            self::Hebdomadaire => 'S',
            self::Mensuelle => 'M',
            self::Trimestrielle => 'T',
            self::Annuelle => 'A',
        };
    }

    public static function depuisPrefixe(string $lettre): self
    {
        return match ($lettre) {
            'J' => self::Journaliere,
            'S' => self::Hebdomadaire,
            'M' => self::Mensuelle,
            'T' => self::Trimestrielle,
            'A' => self::Annuelle,
            default => throw new \InvalidArgumentException("Préfixe de période inconnu : $lettre"),
        };
    }

    /** Message d'incitation affiché au contribuable. */
    public function avantage(): string
    {
        return match ($this) {
            self::Journaliere => 'Payez au jour le jour (hors dimanches)',
            self::Hebdomadaire => 'Une fois par semaine',
            self::Mensuelle => 'Une fois par mois',
            self::Trimestrielle => 'Remise de 2 %',
            self::Annuelle => 'Remise de 5 %',
        };
    }

    /** @return list<string> */
    public static function valeurs(): array
    {
        return array_map(fn (self $f) => $f->value, self::cases());
    }
}
