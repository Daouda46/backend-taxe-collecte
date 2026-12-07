<?php

namespace App\Models;

use App\Enums\Frequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaiementLigne extends Model
{
    protected $table = 'paiement_lignes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'frequence' => Frequence::class,
            'nb_periodes' => 'integer',
            'periodes' => 'array',
            'montant_periode' => 'integer',
            'montant' => 'integer',
            'penalite' => 'integer',
        ];
    }

    public function paiement(): BelongsTo
    {
        return $this->belongsTo(Paiement::class);
    }

    public function assujettissement(): BelongsTo
    {
        return $this->belongsTo(Assujettissement::class);
    }

    public function taxe(): BelongsTo
    {
        return $this->belongsTo(Taxe::class);
    }

    public function periodes(): HasMany
    {
        return $this->hasMany(PeriodePayee::class);
    }
}
