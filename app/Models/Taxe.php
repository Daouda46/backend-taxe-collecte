<?php

namespace App\Models;

use App\Enums\Frequence;
use App\Services\Echeances\Periodes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Taxe extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['tarif_mensuel' => 'integer', 'actif' => 'boolean'];
    }

    public function commune(): BelongsTo
    {
        return $this->belongsTo(Commune::class);
    }

    public function frequencesAutorisees(): HasMany
    {
        return $this->hasMany(TaxeFrequence::class);
    }

    public function assujettissements(): HasMany
    {
        return $this->hasMany(Assujettissement::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(CategorieEtablissement::class, 'categorie_taxes', 'taxe_id', 'categorie_id')
            ->withPivot('frequence_defaut');
    }

    /** @return list<Frequence> */
    public function frequences(): array
    {
        return $this->frequencesAutorisees->map(fn (TaxeFrequence $f) => $f->frequence)->values()->all();
    }

    public function autorise(Frequence $f): bool
    {
        return $this->frequencesAutorisees->contains(fn (TaxeFrequence $x) => $x->frequence === $f);
    }

    /** Montant d'une période pour la fréquence donnée. */
    public function montantPour(Frequence $f): int
    {
        return Periodes::montant($this->tarif_mensuel, $f);
    }
}
