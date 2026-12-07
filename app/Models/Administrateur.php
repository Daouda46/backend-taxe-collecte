<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/** Compte du bureau de la mairie. */
class Administrateur extends Authenticatable
{
    use HasApiTokens, SoftDeletes;

    public const ROLES = ['super_admin', 'recouvrement', 'receveur', 'superviseur', 'lecture'];

    protected $guarded = ['id'];

    protected $attributes = ['actif' => true];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'actif' => 'boolean', 'derniere_connexion_at' => 'datetime', 'telephone_verifie_at' => 'datetime'];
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

    /**
     * Droits du bureau par rôle (super_admin a tout).
     * Lecture : tous les rôles. Écriture : selon la permission.
     */
    public const PERMISSIONS = [
        'parametrage' => [],                       // référentiels, commune, import
        'comptes' => [],                           // comptes du bureau
        'agents' => ['recouvrement'],              // gestion des agents
        'etablissements' => ['recouvrement'],      // validation, correction, exonération
        'reclamations' => ['recouvrement'],
        'signalements' => ['recouvrement', 'superviseur'],
        'notifications' => ['recouvrement'],
        'projets' => ['recouvrement'],
        'caisse' => ['receveur'],                  // versements, annulations, rapprochement
    ];

    /** @return list<string> */
    public function permissions(): array
    {
        return array_keys(array_filter(self::PERMISSIONS, fn (array $roles) => $this->aRole(...$roles)));
    }

    public function aRole(string ...$roles): bool
    {
        return $this->role === 'super_admin' || in_array($this->role, $roles, true);
    }
}
