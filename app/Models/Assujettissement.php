<?php

namespace App\Models;

use App\Enums\Frequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Une taxe appliquée à un établissement, avec la fréquence choisie. */
class Assujettissement extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'frequence' => Frequence::class,
            'frequence_a_venir' => Frequence::class,
            'date_debut' => 'date',
            'date_effet_changement' => 'date',
            'exonere' => 'boolean',
            'actif' => 'boolean',
        ];
    }

    public function etablissement(): BelongsTo
    {
        return $this->belongsTo(Etablissement::class);
    }

    public function taxe(): BelongsTo
    {
        return $this->belongsTo(Taxe::class);
    }

    public function periodesPayees(): HasMany
    {
        return $this->hasMany(PeriodePayee::class);
    }

    public function changementsFrequence(): HasMany
    {
        return $this->hasMany(ChangementFrequence::class);
    }

    /** @return array<string, true> clés des périodes payées (accès rapide). */
    public function clesPayees(): array
    {
        return array_fill_keys($this->periodesPayees->pluck('cle_periode')->all(), true);
    }
}
