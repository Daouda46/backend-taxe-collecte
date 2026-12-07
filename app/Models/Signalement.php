<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Signalement d'abus (agent qui exige des espèces, faux ticket…). */
class Signalement extends Model
{
    public const TYPES = [
        'Agent qui exige des espèces',
        'Ticket non officiel',
        'Montant supérieur au tarif',
        'Comportement inapproprié',
        'Autre',
    ];

    protected $guarded = ['id'];

    public function contribuable(): BelongsTo
    {
        return $this->belongsTo(Contribuable::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function traitePar(): BelongsTo
    {
        return $this->belongsTo(Administrateur::class, 'traite_par_admin_id');
    }
}
