<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Activité exercée (ex. « Boutique de pagnes ») : donne son nom à l'établissement. */
class Activite extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieEtablissement::class, 'categorie_id');
    }

    public function etablissements(): HasMany
    {
        return $this->hasMany(Etablissement::class);
    }
}
