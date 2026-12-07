<?php

namespace App\Models;

use App\Support\Geo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quartier extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['contour' => 'array', 'centre_lat' => 'float', 'centre_lng' => 'float'];
    }

    public function commune(): BelongsTo
    {
        return $this->belongsTo(Commune::class);
    }

    public function marches(): HasMany
    {
        return $this->hasMany(Marche::class);
    }

    public function etablissements(): HasMany
    {
        return $this->hasMany(Etablissement::class);
    }

    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'agent_quartier');
    }

    public function projets(): HasMany
    {
        return $this->hasMany(ProjetCommunal::class);
    }

    public function contient(float $lat, float $lng): bool
    {
        return Geo::pointDansPolygone($lat, $lng, $this->contour ?? []);
    }

    /** Point où le nom est affiché sur la carte. */
    public function centre(): array
    {
        return $this->centre_lat !== null
            ? [$this->centre_lat, $this->centre_lng]
            : Geo::centre($this->contour ?? []);
    }
}
