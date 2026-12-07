<?php

namespace App\Support;

/** Calculs géographiques (repris de lib/utils/geo.dart). Points au format [lat, lng]. */
final class Geo
{
    /** Test « point dans polygone » (lancer de rayon). */
    public static function pointDansPolygone(float $lat, float $lng, array $polygone): bool
    {
        $dedans = false;
        $n = count($polygone);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$yi, $xi] = $polygone[$i];
            [$yj, $xj] = $polygone[$j];
            $coupe = (($yi > $lat) !== ($yj > $lat))
                && ($lng < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi);
            if ($coupe) {
                $dedans = ! $dedans;
            }
        }

        return $dedans;
    }

    /** Centre (moyenne des sommets) d'un polygone. */
    public static function centre(array $polygone): array
    {
        $n = max(count($polygone), 1);

        return [
            array_sum(array_column($polygone, 0)) / $n,
            array_sum(array_column($polygone, 1)) / $n,
        ];
    }

    /** Distance en mètres entre deux points (formule de haversine). */
    public static function distanceMetres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371008.8;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }
}
