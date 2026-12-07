<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Compteurs des numéros séquentiels (reçus, plaques, réclamations…). */
class Sequence extends Model
{
    public const CREATED_AT = null;

    protected $guarded = ['id'];

    /**
     * Renvoie la valeur suivante du compteur, sans doublon même en cas d'accès simultanés
     * (verrou de ligne). À appeler dans une transaction.
     */
    public static function suivante(int $communeId, string $type, int $annee = 0): int
    {
        return DB::transaction(function () use ($communeId, $type, $annee) {
            $cle = ['commune_id' => $communeId, 'type' => $type, 'annee' => $annee];
            $seq = static::query()->where($cle)->lockForUpdate()->first()
                ?? static::query()->create($cle + ['valeur' => 0]);
            $seq->increment('valeur');

            return (int) $seq->valeur;
        });
    }
}
