<?php

namespace App\Http\Resources;

use App\Models\Paiement;
use App\Services\Echeances\Periodes;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Paiement */
class PaiementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'numero_recu' => $this->numero_recu,
            'statut' => $this->statut->value,
            'statut_libelle' => $this->statut->libelle(),
            'operateur' => $this->operateur->value,
            'operateur_libelle' => $this->operateur->libelle(),
            'canal' => $this->canal->value,
            'reference_operateur' => $this->reference_operateur,
            'date' => $this->date_paiement->toIso8601String(),
            'confirme_le' => $this->confirme_at?->toIso8601String(),
            'motif_echec' => $this->motif_echec,
            'telephone_payeur' => $this->telephone_payeur,
            'etablissement' => $this->whenLoaded('etablissement', fn () => [
                'id' => $this->etablissement->id,
                'code' => $this->etablissement->code,
                'nom' => $this->etablissement->nom,
            ]),
            'agent' => $this->whenLoaded('agent', fn () => $this->agent?->only(['matricule', 'nom'])),
            'lignes' => $this->whenLoaded('lignes', fn () => $this->lignes->map(fn ($l) => [
                'taxe_code' => $l->taxe->code,
                'taxe_libelle' => $l->taxe->libelle,
                'frequence' => $l->frequence->value,
                'nb_periodes' => $l->nb_periodes,
                'periodes' => array_map(fn ($p) => [
                    'cle' => $p['cle'],
                    'libelle' => Periodes::libelle($p['cle']),
                    'penalite' => $p['penalite'] ?? 0,
                ], $l->periodes ?? []),
                'montant_periode' => $l->montant_periode,
                'montant' => $l->montant,
                'penalite' => $l->penalite,
            ])),
            'montant_taxes' => $this->montant_taxes,
            'penalites' => $this->penalites,
            'frais' => $this->frais,
            'total' => $this->total,
            // Contenu du QR code imprimé sur le reçu (vérifiable par /recus/verifier/{numero}).
            'qr' => $this->numero_recu ? 'RECU|'.$this->numero_recu.'|'.$this->total : null,
        ];
    }
}
