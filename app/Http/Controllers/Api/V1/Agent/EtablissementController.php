<?php

namespace App\Http\Controllers\Api\V1\Agent;

use App\Enums\StatutEtablissement;
use App\Http\Controllers\Controller;
use App\Http\Resources\EtablissementResource;
use App\Models\Etablissement;
use App\Services\Echeances\EcheanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EtablissementController extends Controller
{
    public function __construct(private readonly EcheanceService $echeances) {}

    /**
     * GET /agent/etablissements?statut=en_retard&quartier=koko
     * Établissements du secteur de l'agent, triés par priorité (en retard, à payer…) puis montant dû.
     */
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'statut' => ['nullable', Rule::enum(StatutEtablissement::class)],
            'quartier' => ['nullable', 'string'],
        ]);
        $agent = $request->user();
        $quartiers = $agent->quartiers()->pluck('quartiers.id', 'quartiers.code');

        $etabs = $this->requete()
            ->whereIn('quartier_id', isset($d['quartier']) ? $quartiers->only($d['quartier'])->values() : $quartiers->values())
            ->get();

        $lignes = $etabs->map(fn (Etablissement $e) => [
            'e' => $e,
            'statut' => $this->echeances->statut($e),
            'du' => $this->echeances->montantDu($e),
        ]);

        $compteurs = collect(StatutEtablissement::cases())
            ->mapWithKeys(fn ($s) => [$s->value => $lignes->where('statut', $s)->count()]);

        if (isset($d['statut'])) {
            $lignes = $lignes->where('statut', StatutEtablissement::from($d['statut']));
        }
        $lignes = $lignes->sort(fn ($a, $b) => [$a['statut']->priorite(), -$a['du']] <=> [$b['statut']->priorite(), -$b['du']]);

        return response()->json([
            'data' => EtablissementResource::collection($lignes->pluck('e')->values()),
            'meta' => ['total' => $etabs->count(), 'par_statut' => $compteurs],
        ]);
    }

    /** GET /agent/etablissements/code/{code} — scan de la plaque QR. */
    public function parCode(string $code): EtablissementResource
    {
        return new EtablissementResource(
            $this->requete()->where('code', strtoupper(trim($code)))->firstOrFail(),
        );
    }

    /** GET /agent/etablissements/{id} */
    public function show(int $id): EtablissementResource
    {
        return new EtablissementResource($this->requete()->findOrFail($id));
    }

    private function requete()
    {
        return Etablissement::avecEcheances()
            ->with(['quartier', 'marche', 'activite.categorie'])
            ->where('commune_id', request()->user()->commune_id);
    }
}
