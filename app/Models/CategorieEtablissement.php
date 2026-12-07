<?php

namespace App\Models;

use App\Enums\Frequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CategorieEtablissement extends Model
{
    protected $table = 'categories_etablissement';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['au_marche' => 'boolean', 'actif' => 'boolean'];
    }

    public function commune(): BelongsTo
    {
        return $this->belongsTo(Commune::class);
    }

    public function activites(): HasMany
    {
        return $this->hasMany(Activite::class, 'categorie_id');
    }

    /** Taxes appliquées par défaut, avec la fréquence par défaut dans le pivot. */
    public function taxes(): BelongsToMany
    {
        return $this->belongsToMany(Taxe::class, 'categorie_taxes', 'categorie_id', 'taxe_id')
            ->withPivot('frequence_defaut');
    }

    /** @return array<string, Frequence> code de la taxe => fréquence par défaut */
    public function taxesParDefaut(): array
    {
        return $this->taxes->mapWithKeys(fn (Taxe $t) => [
            $t->code => Frequence::from($t->pivot->frequence_defaut),
        ])->all();
    }
}
