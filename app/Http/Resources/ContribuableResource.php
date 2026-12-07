<?php

namespace App\Http\Resources;

use App\Models\Contribuable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Contribuable */
class ContribuableResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'nom' => $this->nom,
            'prenoms' => $this->prenoms,
            'nom_complet' => $this->nom_complet,
            'initiales' => $this->initiales,
            'telephone' => $this->telephone,
            'cni' => $this->cni,
            'langue' => $this->langue,
            'notif_push' => $this->notif_push,
            'notif_sms' => $this->notif_sms,
        ];
    }
}
