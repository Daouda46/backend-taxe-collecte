<?php

namespace App\Support;

use App\Models\Commune;
use RuntimeException;

/** La commune servie par cette installation (config taxe.commune_code). */
final class CommuneCourante
{
    /** Mémorisée le temps d'une requête seulement (helper once() de Laravel). */
    public static function get(): Commune
    {
        return once(fn () => Commune::where('code', config('taxe.commune_code'))->first()
            ?? throw new RuntimeException('Commune '.config('taxe.commune_code').' introuvable : lancez php artisan db:seed.'));
    }
}
