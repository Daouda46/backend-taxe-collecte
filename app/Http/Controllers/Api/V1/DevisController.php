<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Operateur;
use App\Exceptions\ErreurMetier;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Contribuable;
use App\Models\Etablissement;
use App\Services\Echeances\EcheanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POST /contribuable/devis et /agent/devis
 * {etablissement_id, operateur, selection?: {"TFPCA": 3, "DPM": 2}}
 * Sans « selection », on propose tout ce qui est dû. Le montant est calculé ici, jamais par le téléphone.
 */
class DevisController extends Controller
{
    public function __invoke(Request $request, EcheanceService $echeances): JsonResponse
    {
        $d = $request->validate([
            'etablissement_id' => ['required', 'integer'],
            'operateur' => ['required', Rule::enum(Operateur::class)],
            'selection' => ['nullable', 'array'],
            'selection.*' => ['integer', 'min:0', 'max:400'],
        ]);

        $u = $request->user();
        $e = Etablissement::avecEcheances()
            ->when($u instanceof Contribuable, fn ($q) => $q->where('contribuable_id', $u->id))
            ->when($u instanceof Agent, fn ($q) => $q->where('commune_id', $u->commune_id))
            ->findOrFail($d['etablissement_id']);

        if (! $e->valide) {
            throw new ErreurMetier('Cet établissement est en attente de validation par la mairie.', 'etablissement_en_validation');
        }
        if ($e->ferme) {
            throw new ErreurMetier('Cet établissement est déclaré fermé.', 'etablissement_ferme');
        }

        $operateur = Operateur::from($d['operateur']);
        if ($operateur === Operateur::Especes && ! $u instanceof Agent) {
            throw new ErreurMetier('Le paiement en espèces se fait uniquement auprès d’un agent.', 'especes_agent_uniquement');
        }

        $selection = $d['selection'] ?? $echeances->selectionParDefaut($e);
        $devis = $echeances->devis($e, $selection, $operateur);
        if ($devis->vide()) {
            throw new ErreurMetier('Sélectionnez au moins une période à payer.', 'devis_vide');
        }

        return response()->json(['data' => [
            'etablissement_id' => $e->id,
            'selection' => (object) $selection,
        ] + $devis->jsonSerialize()]);
    }
}
