<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Une période payée : J:2026-11-25, S:2026-11-23, M:2026-11, T:2026-4, A:2026. */
class PeriodePayee extends Model
{
    protected $table = 'periodes_payees';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date_debut' => 'date',
            'date_fin' => 'date',
            'montant' => 'integer',
            'penalite' => 'integer',
        ];
    }

    public function assujettissement(): BelongsTo
    {
        return $this->belongsTo(Assujettissement::class);
    }

    public function ligne(): BelongsTo
    {
        return $this->belongsTo(PaiementLigne::class, 'paiement_ligne_id');
    }
}
