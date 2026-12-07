<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Reclamation extends Model
{
    public const TYPES = [
        'Montant contesté',
        'Paiement débité mais non reçu',
        'Demande d’exonération',
        'Fermeture temporaire',
        'Erreur sur mon établissement',
        'Autre',
    ];

    public const STATUTS = ['En cours', 'Traitée', 'Rejetée'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['traite_at' => 'datetime'];
    }

    public function contribuable(): BelongsTo
    {
        return $this->belongsTo(Contribuable::class);
    }

    public function etablissement(): BelongsTo
    {
        return $this->belongsTo(Etablissement::class);
    }

    public function paiement(): BelongsTo
    {
        return $this->belongsTo(Paiement::class);
    }

    public function traitePar(): BelongsTo
    {
        return $this->belongsTo(Administrateur::class, 'traite_par_admin_id');
    }
}
