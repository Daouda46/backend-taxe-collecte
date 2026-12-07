<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Etablissement extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'precision_gps' => 'float',
            'superficie' => 'float',
            'valide' => 'boolean',
            'ferme' => 'boolean',
            'valide_at' => 'datetime',
            'ferme_depuis' => 'date',
            'date_recensement' => 'datetime',
        ];
    }

    public function commune(): BelongsTo
    {
        return $this->belongsTo(Commune::class);
    }

    public function activite(): BelongsTo
    {
        return $this->belongsTo(Activite::class);
    }

    public function quartier(): BelongsTo
    {
        return $this->belongsTo(Quartier::class);
    }

    public function marche(): BelongsTo
    {
        return $this->belongsTo(Marche::class);
    }

    public function contribuable(): BelongsTo
    {
        return $this->belongsTo(Contribuable::class);
    }

    public function recenseur(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'recense_par_agent_id');
    }

    public function assujettissements(): HasMany
    {
        return $this->hasMany(Assujettissement::class);
    }

    public function paiements(): HasMany
    {
        return $this->hasMany(Paiement::class);
    }

    public function controles(): HasMany
    {
        return $this->hasMany(Controle::class);
    }

    public function reclamations(): HasMany
    {
        return $this->hasMany(Reclamation::class);
    }

    /** Le nom affiché découle de l'activité, jamais d'une saisie libre. */
    public function getNomAttribute(): string
    {
        return $this->activite?->libelle ?? '';
    }

    /** « Marché – emplacement » ou emplacement seul. */
    public function getLibelleLieuAttribute(): string
    {
        return collect([$this->marche?->nom, $this->emplacement])->filter()->implode(' – ');
    }

    /** Relations nécessaires au calcul des échéances. */
    public function scopeAvecEcheances(Builder $q): Builder
    {
        return $q->with([
            'commune',
            'activite',
            'assujettissements' => fn ($a) => $a->orderBy('id'),
            'assujettissements.taxe.frequencesAutorisees',
            'assujettissements.periodesPayees',
        ]);
    }

    public function scopeActifs(Builder $q): Builder
    {
        return $q->where('valide', true)->where('ferme', false);
    }
}
