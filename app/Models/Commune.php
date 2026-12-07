<?php

namespace App\Models;

use App\Support\Geo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Commune extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'contour' => 'array',
            'frais_a_charge_contribuable' => 'boolean',
            'taux_penalite' => 'float',
            'delai_penalite_jours' => 'integer',
            'precision_gps_max_recensement' => 'integer',
            'precision_gps_max_trace' => 'integer',
            'actif' => 'boolean',
        ];
    }

    public function quartiers(): HasMany
    {
        return $this->hasMany(Quartier::class);
    }

    public function marches(): HasMany
    {
        return $this->hasMany(Marche::class);
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(Taxe::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(CategorieEtablissement::class);
    }

    public function contribuables(): HasMany
    {
        return $this->hasMany(Contribuable::class);
    }

    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class);
    }

    public function administrateurs(): HasMany
    {
        return $this->hasMany(Administrateur::class);
    }

    public function etablissements(): HasMany
    {
        return $this->hasMany(Etablissement::class);
    }

    public function paiements(): HasMany
    {
        return $this->hasMany(Paiement::class);
    }

    public function projets(): HasMany
    {
        return $this->hasMany(ProjetCommunal::class);
    }

    /** Vrai si le point est à l'intérieur du territoire communal. */
    public function contient(float $lat, float $lng): bool
    {
        return Geo::pointDansPolygone($lat, $lng, $this->contour ?? []);
    }
}
