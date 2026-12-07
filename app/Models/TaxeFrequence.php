<?php

namespace App\Models;

use App\Enums\Frequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxeFrequence extends Model
{
    protected $table = 'taxe_frequences';

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['frequence' => Frequence::class];
    }

    public function taxe(): BelongsTo
    {
        return $this->belongsTo(Taxe::class);
    }
}
