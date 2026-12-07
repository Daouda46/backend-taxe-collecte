<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjetCommunal extends Model
{
    protected $table = 'projets_communaux';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'budget' => 'integer',
            'avancement' => 'float',
            'part_taxes' => 'float',
            'publie' => 'boolean',
            'date_debut' => 'date',
            'date_fin_prevue' => 'date',
        ];
    }

    public function commune(): BelongsTo
    {
        return $this->belongsTo(Commune::class);
    }

    public function quartier(): BelongsTo
    {
        return $this->belongsTo(Quartier::class);
    }
}
