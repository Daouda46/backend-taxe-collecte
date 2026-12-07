<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Attestation de régularité fiscale communale. */
class Attestation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date_emission' => 'datetime',
            'valable_jusqu_au' => 'date',
            'etablissements' => 'array',
            'revoquee' => 'boolean',
        ];
    }

    public function contribuable(): BelongsTo
    {
        return $this->belongsTo(Contribuable::class);
    }

    public function estValide(): bool
    {
        return ! $this->revoquee && $this->valable_jusqu_au->endOfDay()->isFuture();
    }
}
