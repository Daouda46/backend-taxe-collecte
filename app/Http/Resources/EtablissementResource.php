<?php

namespace App\Http\Resources;

use App\Models\Etablissement;
use App\Services\Echeances\EcheanceService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Établissement avec sa situation fiscale du jour (statut, montant dû, état de chaque taxe).
 * Charger le modèle avec Etablissement::avecEcheances() + quartier, marche, activite.categorie.
 *
 * @mixin Etablissement
 */
class EtablissementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $situation = app(EcheanceService::class)->resume($this->resource);

        return [
            'id' => $this->id,
            'code' => $this->code,
            'nom' => $this->nom,
            'activite' => ['id' => $this->activite->id, 'code' => $this->activite->code, 'libelle' => $this->activite->libelle],
            'categorie' => $this->whenLoaded('activite', fn () => $this->activite->relationLoaded('categorie') ? [
                'id' => $this->activite->categorie->id,
                'code' => $this->activite->categorie->code,
                'libelle' => $this->activite->categorie->libelle,
                'icone' => $this->activite->categorie->icone,
            ] : null),
            'quartier' => $this->whenLoaded('quartier', fn () => ['id' => $this->quartier->id, 'code' => $this->quartier->code, 'nom' => $this->quartier->nom]),
            'marche' => $this->whenLoaded('marche', fn () => $this->marche ? ['id' => $this->marche->id, 'nom' => $this->marche->nom] : null),
            'emplacement' => $this->emplacement,
            'lieu' => $this->libelle_lieu,
            'position' => ['lat' => $this->lat, 'lng' => $this->lng, 'precision' => $this->precision_gps],
            'superficie' => $this->superficie,
            'proprietaire' => ['nom' => $this->proprietaire_nom, 'telephone' => $this->proprietaire_tel],
            'rattache' => $this->contribuable_id !== null,
            'valide' => $this->valide,
            'ferme' => $this->ferme,
            'date_recensement' => $this->date_recensement?->toIso8601String(),
        ] + $situation;
    }
}
