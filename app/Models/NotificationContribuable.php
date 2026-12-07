<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationContribuable extends Model
{
    protected $table = 'notifications_contribuables';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'donnees' => 'array',
            'lu_at' => 'datetime',
            'envoye_push_at' => 'datetime',
            'envoye_sms_at' => 'datetime',
        ];
    }

    public function contribuable(): BelongsTo
    {
        return $this->belongsTo(Contribuable::class);
    }

    public function scopeNonLues(Builder $q): Builder
    {
        return $q->whereNull('lu_at');
    }

    public function getLuAttribute(): bool
    {
        return $this->lu_at !== null;
    }
}
