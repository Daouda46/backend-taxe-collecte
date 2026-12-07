<?php

namespace App\Services\Admin;

use App\Enums\StatutEtablissement;
use App\Models\Etablissement;
use App\Services\Echeances\EcheanceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Situation fiscale calculée de tous les établissements de la commune
 * (le statut n'est jamais stocké : il dépend de la date du jour).
 */
class SituationCommune
{
    public function __construct(private readonly EcheanceService $echeances) {}

    public function requete(int $communeId): Builder
    {
        return Etablissement::avecEcheances()
            ->with(['quartier', 'marche', 'activite.categorie', 'contribuable', 'recenseur'])
            ->where('commune_id', $communeId);
    }

    /**
     * @return Collection<int, array{e: Etablissement, statut: StatutEtablissement, du: int, retards: int}>
     */
    public function lignes(Builder $requete): Collection
    {
        return $requete->get()->map(fn (Etablissement $e) => [
            'e' => $e,
            'statut' => $this->echeances->statut($e),
            'du' => $this->echeances->montantDu($e),
            'retards' => $this->echeances->nbPeriodesEnRetard($e),
        ]);
    }

    /** @return array<string,int> nombre d'établissements par statut */
    public function compteurs(Collection $lignes): array
    {
        return collect(StatutEtablissement::cases())
            ->mapWithKeys(fn ($s) => [$s->value => $lignes->where('statut', $s)->count()])
            ->all();
    }

    /** Résumé léger d'un établissement pour les listes et la carte. */
    public static function resumeLeger(array $l): array
    {
        /** @var Etablissement $e */
        $e = $l['e'];

        return [
            'id' => $e->id,
            'code' => $e->code,
            'nom' => $e->nom,
            'categorie' => $e->activite?->categorie ? [
                'id' => $e->activite->categorie->id,
                'code' => $e->activite->categorie->code,
                'libelle' => $e->activite->categorie->libelle,
                'icone' => $e->activite->categorie->icone,
            ] : null,
            'quartier' => $e->quartier ? ['id' => $e->quartier->id, 'code' => $e->quartier->code, 'nom' => $e->quartier->nom] : null,
            'marche' => $e->marche ? ['id' => $e->marche->id, 'nom' => $e->marche->nom] : null,
            'lieu' => $e->libelle_lieu,
            'position' => ['lat' => $e->lat, 'lng' => $e->lng],
            'proprietaire' => ['nom' => $e->proprietaire_nom, 'telephone' => $e->proprietaire_tel],
            'contribuable' => $e->contribuable ? ['id' => $e->contribuable->id, 'nom' => $e->contribuable->nom_complet, 'telephone' => $e->contribuable->telephone] : null,
            'origine' => $e->origine,
            'valide' => $e->valide,
            'ferme' => $e->ferme,
            'statut' => $l['statut']->value,
            'statut_libelle' => $l['statut']->libelle(),
            'montant_du' => $l['du'],
            'nb_periodes_en_retard' => $l['retards'],
            'date_recensement' => $e->date_recensement?->toIso8601String(),
        ];
    }
}
