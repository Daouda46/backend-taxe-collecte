<?php

namespace App\Services\Echeances;

use App\Enums\Frequence;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Calcul des périodes et des montants par fréquence.
 * Portage fidèle de lib/services/periodes.dart (application Flutter).
 */
final class Periodes
{
    public const JOURS = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];

    public const MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public const MOIS_COURTS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

    /** Garde-fou contre les boucles infinies (comme dans l'app). */
    private const GARDE = 3000;

    public static function jour(CarbonInterface $d): CarbonImmutable
    {
        return CarbonImmutable::create($d->year, $d->month, $d->day, 0, 0, 0, $d->getTimezone());
    }

    /**
     * Période qui contient la date. Le dimanche n'est pas un jour taxable :
     * pour une taxe journalière, un dimanche est rattaché au samedi précédent.
     */
    public static function courante(Frequence $f, CarbonInterface $d): Periode
    {
        $j = self::jour($d);

        switch ($f) {
            case Frequence::Journaliere:
                if ($j->dayOfWeekIso === 7) {
                    $j = $j->subDay();
                }

                return new Periode('J:'.$j->format('Y-m-d'), $j, $j);

            case Frequence::Hebdomadaire:
                $lundi = $j->subDays($j->dayOfWeekIso - 1);

                return new Periode('S:'.$lundi->format('Y-m-d'), $lundi, $lundi->addDays(6));

            case Frequence::Mensuelle:
                $debut = $j->startOfMonth();

                return new Periode('M:'.$j->format('Y-m'), $debut, $debut->endOfMonth()->startOfDay());

            case Frequence::Trimestrielle:
                $q = intdiv($j->month - 1, 3) + 1;
                $debut = $j->setDate($j->year, ($q - 1) * 3 + 1, 1);

                return new Periode("T:{$j->year}-$q", $debut, $debut->addMonthsNoOverflow(2)->endOfMonth()->startOfDay());

            case Frequence::Annuelle:
                return new Periode("A:{$j->year}", $j->setDate($j->year, 1, 1), $j->setDate($j->year, 12, 31));
        }
    }

    public static function suivante(Periode $p, Frequence $f): Periode
    {
        $d = $p->fin->addDay();
        if ($f === Frequence::Journaliere && $d->dayOfWeekIso === 7) {
            $d = $d->addDay();
        }

        return self::courante($f, $d);
    }

    /**
     * Toutes les périodes de $debut jusqu'à $jusqua inclus.
     *
     * @return list<Periode>
     */
    public static function entre(Frequence $f, CarbonInterface $debut, CarbonInterface $jusqua): array
    {
        if (self::jour($debut)->greaterThan(self::jour($jusqua))) {
            return [];
        }

        $resultat = [];
        $p = self::courante($f, $debut);
        $derniere = self::courante($f, $jusqua);
        for ($garde = 0; $garde < self::GARDE; $garde++) {
            $resultat[] = $p;
            if ($p->cle === $derniere->cle) {
                break;
            }
            $p = self::suivante($p, $f);
        }

        return $resultat;
    }

    public static function depuisCle(string $cle): Periode
    {
        if (! preg_match('/^([JSMTA]):(\d{4})(?:-(\d{1,2}))?(?:-(\d{1,2}))?$/', $cle, $m)) {
            throw new InvalidArgumentException("Clé de période invalide : $cle");
        }
        $annee = (int) $m[2];
        $v1 = isset($m[3]) ? (int) $m[3] : 1;
        $v2 = isset($m[4]) ? (int) $m[4] : 1;

        return match ($m[1]) {
            'J' => new Periode($cle, $d = CarbonImmutable::create($annee, $v1, $v2), $d),
            'S' => new Periode($cle, $d = CarbonImmutable::create($annee, $v1, $v2), $d->addDays(6)),
            'M' => new Periode($cle, $d = CarbonImmutable::create($annee, $v1, 1), $d->endOfMonth()->startOfDay()),
            'T' => new Periode($cle, $d = CarbonImmutable::create($annee, ($v1 - 1) * 3 + 1, 1),
                $d->addMonthsNoOverflow(2)->endOfMonth()->startOfDay()),
            'A' => new Periode($cle, CarbonImmutable::create($annee, 1, 1), CarbonImmutable::create($annee, 12, 31)),
        };
    }

    public static function libelle(string $cle): string
    {
        $p = self::depuisCle($cle);

        return match ($cle[0]) {
            'J' => ucfirst(self::JOURS[$p->debut->dayOfWeekIso - 1]).' '.self::dateCourte($p->debut),
            'S' => 'Semaine du '.self::dateCourte($p->debut),
            'M' => self::MOIS[$p->debut->month - 1].' '.$p->debut->year,
            'T' => substr($cle, -1).'e trimestre '.$p->debut->year,
            default => 'Année '.$p->debut->year,
        };
    }

    public static function libelleCourt(string $cle): string
    {
        $p = self::depuisCle($cle);

        return match ($cle[0]) {
            'J' => $p->debut->day.' '.self::MOIS_COURTS[$p->debut->month - 1],
            'S' => "Sem. {$p->debut->day}/{$p->debut->month}",
            'M' => ucfirst(self::MOIS_COURTS[$p->debut->month - 1]).' '.$p->debut->year,
            'T' => 'T'.substr($cle, -1).' '.$p->debut->year,
            default => (string) $p->debut->year,
        };
    }

    private static function dateCourte(CarbonInterface $d): string
    {
        return $d->day.' '.self::MOIS[$d->month - 1];
    }

    /** Arrondi au multiple de 25 FCFA supérieur. */
    public static function arrondi(float $v): int
    {
        // Petite tolérance pour éviter qu'une erreur de virgule flottante ajoute 25 FCFA.
        return (int) (ceil(round($v / 25, 9)) * 25);
    }

    /**
     * Montant d'une période selon la fréquence, déduit du tarif mensuel.
     * Journalier : 26 jours ouvrables par mois. Trimestriel : remise 2 %. Annuel : remise 5 %.
     */
    public static function montant(int $tarifMensuel, Frequence $f): int
    {
        return match ($f) {
            Frequence::Journaliere => self::arrondi($tarifMensuel / 26),
            Frequence::Hebdomadaire => self::arrondi($tarifMensuel * 12 / 52),
            Frequence::Mensuelle => $tarifMensuel,
            Frequence::Trimestrielle => self::arrondi($tarifMensuel * 3 * 0.98),
            Frequence::Annuelle => self::arrondi($tarifMensuel * 12 * 0.95),
        };
    }

    /** @return array<string,int> montant par fréquence (pour l'affichage des tarifs) */
    public static function tarifs(int $tarifMensuel, array $frequences): array
    {
        $res = [];
        foreach ($frequences as $f) {
            $res[$f->value] = self::montant($tarifMensuel, $f);
        }

        return $res;
    }
}
