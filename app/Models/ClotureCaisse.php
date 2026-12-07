<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClotureCaisse extends Model
{
    protected $table = 'clotures_caisse';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date_journee' => 'date',
            'cloture_at' => 'datetime',
            'verse_at' => 'datetime',
            'total_especes' => 'integer',
            'total_mobile_money' => 'integer',
            'nb_recus' => 'integer',
            'montant_verse' => 'integer',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function recuPar(): BelongsTo
    {
        return $this->belongsTo(Administrateur::class, 'recu_par_admin_id');
    }

    public function paiements(): HasMany
    {
        return $this->hasMany(Paiement::class);
    }
}
