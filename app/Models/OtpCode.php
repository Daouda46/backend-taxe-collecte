<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OtpCode extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return ['expire_at' => 'datetime', 'utilise_at' => 'datetime', 'tentatives' => 'integer'];
    }

    public function estValide(): bool
    {
        return $this->utilise_at === null && $this->expire_at->isFuture() && $this->tentatives < 5;
    }
}
