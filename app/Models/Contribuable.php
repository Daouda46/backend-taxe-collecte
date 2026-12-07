<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/** Contribuable : se connecte avec son téléphone et un code SMS (pas de mot de passe). */
class Contribuable extends Authenticatable
{
    use HasApiTokens, Notifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected $attributes = ['actif' => true, 'notif_push' => true, 'notif_sms' => true, 'langue' => 'Français'];

    protected $hidden = ['fcm_token'];

    protected function casts(): array
    {
        return [
            'notif_push' => 'boolean',
            'notif_sms' => 'boolean',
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

    public function etablissements(): HasMany
    {
        return $this->hasMany(Etablissement::class);
    }

    public function paiements(): HasMany
    {
        return $this->hasMany(Paiement::class);
    }

    public function reclamations(): HasMany
    {
        return $this->hasMany(Reclamation::class);
    }

    public function signalements(): HasMany
    {
        return $this->hasMany(Signalement::class);
    }

    public function attestations(): HasMany
    {
        return $this->hasMany(Attestation::class);
    }

    public function notificationsApp(): HasMany
    {
        return $this->hasMany(NotificationContribuable::class);
    }

    public function getNomCompletAttribute(): string
    {
        return trim("{$this->prenoms} {$this->nom}");
    }

    public function getInitialesAttribute(): string
    {
        return mb_strtoupper(mb_substr($this->prenoms ?? '', 0, 1).mb_substr($this->nom ?? '', 0, 1));
    }

    /** Normalise un numéro ivoirien : chiffres seulement, sans l'indicatif 225. */
    public static function normaliserTelephone(string $tel): string
    {
        $s = preg_replace('/\D/', '', $tel);
        if (str_starts_with($s, '225') && strlen($s) > 10) {
            $s = substr($s, 3);
        }

        return $s;
    }

    public function getAuthPassword(): string
    {
        return '';
    }
}
