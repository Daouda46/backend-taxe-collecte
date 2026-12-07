<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Contrôle d'un établissement (scan de plaque) ou constat d'infraction. */
class Controle extends Model
{
    use HasUuids;

    public const TYPES_CONSTAT = [
        'Non-paiement',
        'Occupation non déclarée',
        'Superficie supérieure à la déclaration',
        'Refus de présenter le reçu',
        'Établissement fermé',
        'Autre infraction',
    ];

    protected $guarded = ['id'];

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected function casts(): array
    {
        return [
            'date_controle' => 'datetime',
            'montant_du' => 'integer',
            'mise_en_demeure' => 'boolean',
            'echeance_demeure' => 'date',
            'lat' => 'float',
            'lng' => 'float',
            'synchronise' => 'boolean',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function etablissement(): BelongsTo
    {
        return $this->belongsTo(Etablissement::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(ServiceAgent::class, 'service_agent_id');
    }
}
