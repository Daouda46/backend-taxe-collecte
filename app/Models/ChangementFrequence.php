<?php

namespace App\Models;

use App\Enums\Frequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChangementFrequence extends Model
{
    protected $table = 'changements_frequence';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'ancienne_frequence' => Frequence::class,
            'nouvelle_frequence' => Frequence::class,
            'date_effet' => 'date',
        ];
    }

    public function assujettissement(): BelongsTo
    {
        return $this->belongsTo(Assujettissement::class);
    }
}
