<?php

namespace App\Models;

use App\Enums\CanalPaiement;
use App\Enums\Operateur;
use App\Enums\StatutPaiement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Paiement extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['donnees_operateur'];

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
            'operateur' => Operateur::class,
            'canal' => CanalPaiement::class,
            'statut' => StatutPaiement::class,
            'montant_taxes' => 'integer',
            'penalites' => 'integer',
            'frais' => 'integer',
            'total' => 'integer',
            'date_paiement' => 'datetime',
            'confirme_at' => 'datetime',
            'synchronise' => 'boolean',
            'synchronise_at' => 'datetime',
            'lat' => 'float',
            'lng' => 'float',
            'donnees_operateur' => 'array',
        ];
    }

    public function commune(): BelongsTo
    {
        return $this->belongsTo(Commune::class);
    }

    public function etablissement(): BelongsTo
    {
        return $this->belongsTo(Etablissement::class);
    }

    public function contribuable(): BelongsTo
    {
        return $this->belongsTo(Contribuable::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(ServiceAgent::class, 'service_agent_id');
    }

    public function cloture(): BelongsTo
    {
        return $this->belongsTo(ClotureCaisse::class, 'cloture_caisse_id');
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(PaiementLigne::class);
    }

    public function webhooks(): HasMany
    {
        return $this->hasMany(WebhookOperateur::class);
    }

    public function scopeConfirmes(Builder $q): Builder
    {
        return $q->where('statut', StatutPaiement::Confirme);
    }

    public function getNbPeriodesAttribute(): int
    {
        return (int) $this->lignes->sum('nb_periodes');
    }
}
