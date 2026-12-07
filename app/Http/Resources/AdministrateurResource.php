<?php

namespace App\Http\Resources;

use App\Models\Administrateur;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Administrateur */
class AdministrateurResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'identifiant' => $this->identifiant,
            'nom' => $this->nom,
            'fonction' => $this->fonction,
            'role' => $this->role,
            'telephone' => $this->telephone,
            'email' => $this->email,
            'actif' => $this->actif,
            'derniere_connexion_at' => $this->derniere_connexion_at?->toIso8601String(),
            'permissions' => $this->permissions(),
        ];
    }
}
