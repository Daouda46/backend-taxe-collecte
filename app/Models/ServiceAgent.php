<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Tournée : de « Démarrer » à « Arrêter mon service ». */
class ServiceAgent extends Model
{
    use HasUuids;

    protected $table = 'services_agent';

    protected $guarded = ['id'];

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected function casts(): array
    {
        return [
            'debut' => 'datetime',
            'fin' => 'datetime',
            'dernier_point_at' => 'datetime',
            'distance_m' => 'float',
            'dernier_lat' => 'float',
            'dernier_lng' => 'float',
            'nb_points' => 'integer',
            'nb_points_hors_commune' => 'integer',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function points(): HasMany
    {
        return $this->hasMany(PointTrace::class)->orderBy('enregistre_at');
    }

    public function controles(): HasMany
    {
        return $this->hasMany(Controle::class);
    }

    public function paiements(): HasMany
    {
        return $this->hasMany(Paiement::class);
    }

    public function getEnCoursAttribute(): bool
    {
        return $this->fin === null;
    }

    public function getDureeSecondesAttribute(): int
    {
        return (int) $this->debut->diffInSeconds($this->fin ?? now(), true);
    }
}
