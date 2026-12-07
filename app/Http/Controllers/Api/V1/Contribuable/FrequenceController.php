<?php

namespace App\Http\Controllers\Api\V1\Contribuable;

use App\Enums\Frequence;
use App\Exceptions\ErreurMetier;
use App\Http\Controllers\Controller;
use App\Models\Assujettissement;
use App\Services\Echeances\EcheanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FrequenceController extends Controller
{
    /** PATCH /contribuable/assujettissements/{id}/frequence {frequence} */
    public function __invoke(Request $request, int $id, EcheanceService $echeances): JsonResponse
    {
        $d = $request->validate(['frequence' => ['required', Rule::enum(Frequence::class)]]);

        $a = Assujettissement::with(['taxe.frequencesAutorisees', 'periodesPayees', 'etablissement.commune'])
            ->whereHas('etablissement', fn ($q) => $q->where('contribuable_id', $request->user()->id))
            ->findOrFail($id);

        $erreur = $echeances->demanderChangementFrequence($a, Frequence::from($d['frequence']), $request->user());
        if ($erreur) {
            throw new ErreurMetier($erreur, 'changement_frequence_refuse');
        }

        return response()->json([
            'message' => $a->frequence_a_venir
                ? "Changement enregistré : la taxe passera en « {$a->frequence_a_venir->libelle()} » le {$a->date_effet_changement->format('d/m/Y')}."
                : 'Aucun changement programmé.',
            'data' => $echeances->etatTaxe($a),
        ]);
    }
}
