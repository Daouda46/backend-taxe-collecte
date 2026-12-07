<?php

namespace App\Http\Controllers\Api\V1\Contribuable;

use App\Http\Controllers\Controller;
use App\Http\Resources\EtablissementResource;
use App\Models\Etablissement;
use App\Models\NotificationContribuable;
use App\Services\Echeances\EcheanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EtablissementController extends Controller
{
    public function __construct(private readonly EcheanceService $echeances) {}

    /** GET /contribuable/tableau-de-bord */
    public function tableauDeBord(Request $request): JsonResponse
    {
        $c = $request->user();
        $etabs = $this->requete($c->id)->get();

        $prochaine = $etabs->map(fn ($e) => $this->echeances->prochaineEcheance($e))->filter()->min();

        return response()->json([
            'montant_total_du' => $etabs->sum(fn ($e) => $this->echeances->montantDu($e)),
            'nb_etablissements' => $etabs->count(),
            'nb_en_retard' => $etabs->filter(fn ($e) => $this->echeances->statut($e)->value === 'en_retard')->count(),
            'en_regle' => $this->echeances->estEnRegle($c),
            'prochaine_echeance' => $prochaine?->toDateString(),
            'notifications_non_lues' => NotificationContribuable::where('contribuable_id', $c->id)->nonLues()->count(),
            'etablissements' => EtablissementResource::collection($etabs),
        ]);
    }

    /** GET /contribuable/etablissements */
    public function index(Request $request)
    {
        return EtablissementResource::collection($this->requete($request->user()->id)->get());
    }

    /** GET /contribuable/etablissements/{id} — détail + derniers paiements et contrôles. */
    public function show(Request $request, int $id): JsonResponse
    {
        $e = $this->requete($request->user()->id)->findOrFail($id);
        $e->load([
            'paiements' => fn ($q) => $q->latest('date_paiement')->limit(20),
            'controles' => fn ($q) => $q->latest('date_controle')->limit(10)->with('agent:id,matricule,nom'),
        ]);

        return response()->json(['data' => (new EtablissementResource($e))->resolve() + [
            'derniers_paiements' => $e->paiements->map(fn ($p) => [
                'uuid' => $p->uuid,
                'numero_recu' => $p->numero_recu,
                'date' => $p->date_paiement->toIso8601String(),
                'operateur' => $p->operateur->value,
                'statut' => $p->statut->value,
                'total' => $p->total,
            ]),
            'controles' => $e->controles->map(fn ($c) => [
                'date' => $c->date_controle->toIso8601String(),
                'resultat' => $c->resultat,
                'montant_du' => $c->montant_du,
                'agent' => $c->agent?->only(['matricule', 'nom']),
                'mise_en_demeure' => $c->mise_en_demeure,
            ]),
        ]]);
    }

    private function requete(int $contribuableId)
    {
        return Etablissement::avecEcheances()
            ->with(['quartier', 'marche', 'activite.categorie'])
            ->where('contribuable_id', $contribuableId)
            ->orderBy('id');
    }
}
