<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/** Agent collecteur : matricule + PIN, travaille sur les quartiers de son secteur. */
class Agent extends Authenticatable
{
    use HasApiTokens, SoftDeletes;

    protected $guarded = ['id'];

    protected $attributes = ['actif' => true];

    protected $hidden = ['pin_hash', 'device_id'];

    protected function casts(): array
    {
        return [
            'objectif_controles' => 'integer',
            'objectif_montant' => 'integer',
            'plaques_restantes' => 'integer',
            'autorise_especes' => 'boolean',
            'plafond_especes' => 'integer',
            'actif' => 'boolean',
            'derniere_connexion_at' => 'datetime',
            'telephone_verifie_at' => 'datetime',
        ];
    }

    /** Un numéro modifié doit être confirmé à nouveau par SMS. */
    protected static function booted(): void
    {
        static::saving(function (self $compte) {
            if ($compte->exists && $compte->isDirty('telephone')) {
                $compte->telephone_verifie_at = null;
            }
        });
    }

    public function commune(): BelongsTo
    {
        return $this->belongsTo(Commune::class);
    }

    public function quartiers(): BelongsToMany
    {
        return $this->belongsToMany(Quartier::class, 'agent_quartier');
    }

    public function services(): HasMany
    {
        return $this->hasMany(ServiceAgent::class);
    }

    public function controles(): HasMany
    {
        return $this->hasMany(Controle::class);
    }

    public function paiements(): HasMany
    {
        return $this->hasMany(Paiement::class);
    }

    public function clotures(): HasMany
    {
        return $this->hasMany(ClotureCaisse::class);
    }

    public function etablissementsRecenses(): HasMany
    {
        return $this->hasMany(Etablissement::class, 'recense_par_agent_id');
    }

    /** Tournée en cours (au plus une). */
    public function serviceEnCours(): ?ServiceAgent
    {
        return $this->services()->whereNull('fin')->latest('debut')->first();
    }

    public function getAuthPassword(): string
    {
        return $this->pin_hash;
    }
}
