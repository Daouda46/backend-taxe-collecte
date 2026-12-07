<?php

namespace App\Http\Controllers\Api\V1\Paiements;

use App\Enums\StatutPaiement;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaiementResource;
use App\Models\Agent;
use App\Models\Contribuable;
use App\Models\Paiement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecuController extends Controller
{
    /** GET /recus/{numero} — reçu complet (contribuable concerné ou agent de la commune). */
    public function show(Request $request, string $numero): PaiementResource
    {
        $u = $request->user();
        $p = Paiement::where('numero_recu', strtoupper(trim($numero)))
            ->when($u instanceof Contribuable, fn ($q) => $q->where(fn ($w) => $w
                ->where('contribuable_id', $u->id)
                ->orWhereIn('etablissement_id', $u->etablissements()->select('id'))))
            ->when($u instanceof Agent || $u instanceof \App\Models\Administrateur, fn ($q) => $q->where('commune_id', $u->commune_id))
            ->firstOrFail();

        return new PaiementResource($p->load('lignes.taxe', 'etablissement.activite', 'agent'));
    }

    /**
     * GET /recus/verifier/{numero} — public : un agent ou n'importe qui vérifie qu'un reçu est authentique
     * (anti faux tickets). Ne renvoie que le strict nécessaire.
     */
    public function verifier(string $numero): JsonResponse
    {
        $p = Paiement::where('numero_recu', strtoupper(trim($numero)))->with('etablissement.activite')->first();

        if (! $p || $p->statut !== StatutPaiement::Confirme) {
            return response()->json([
                'authentique' => false,
                'message' => "Le reçu « {$numero} » n’existe pas dans le système. Il peut s’agir d’un faux ticket.",
            ], 404);
        }

        return response()->json([
            'authentique' => true,
            'numero_recu' => $p->numero_recu,
            'date' => $p->date_paiement->toIso8601String(),
            'total' => $p->total,
            'operateur' => $p->operateur->libelle(),
            'etablissement' => ['code' => $p->etablissement->code, 'nom' => $p->etablissement->nom],
        ]);
    }
}
