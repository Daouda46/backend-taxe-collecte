<?php

namespace App\Http\Resources;

use App\Models\Agent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Agent */
class AgentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'matricule' => $this->matricule,
            'nom' => $this->nom,
            'telephone' => $this->telephone,
            'fonction' => $this->fonction,
            'objectif_controles' => $this->objectif_controles,
            'objectif_montant' => $this->objectif_montant,
            'plaques_restantes' => $this->plaques_restantes,
            'autorise_especes' => $this->autorise_especes,
            'plafond_especes' => $this->plafond_especes,
            'actif' => $this->actif,
            'telephone_verifie' => $this->telephone_verifie_at !== null,
            'derniere_connexion_at' => $this->derniere_connexion_at?->toIso8601String(),
            'quartiers' => $this->whenLoaded('quartiers', fn () => $this->quartiers->map(fn ($q) => [
                'id' => $q->id, 'code' => $q->code, 'nom' => $q->nom,
            ])),
        ];
    }
}
