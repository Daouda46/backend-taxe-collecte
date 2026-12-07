<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Models\Agent;
use App\Models\Marche;
use App\Models\ProjetCommunal;
use App\Models\Quartier;
use App\Models\ServiceAgent;
use App\Services\Admin\SituationCommune;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Cartographie de la commune : contour, quartiers, marchés, établissements (avec statut de paiement),
 * agents (position, service en cours et tracé du jour) et projets communaux.
 */
class CarteController extends AdminController
{
    public function __construct(private readonly SituationCommune $situation) {}

    /** GET /admin/carte — tout ce qu'il faut pour dessiner la carte en une requête. */
    public function index(Request $request): JsonResponse
    {
        $commune = $this->commune();
        $lignes = $this->situation->lignes($this->situation->requete($commune->id));

        return response()->json([
            'commune' => [
                'id' => $commune->id,
                'nom' => $commune->nom,
                'region' => $commune->region,
                'contour' => $commune->contour,
                'source_contour' => $commune->source_contour,
            ],
            'quartiers' => Quartier::where('commune_id', $commune->id)->orderBy('nom')->get()->map(function (Quartier $q) use ($lignes) {
                $l = $lignes->filter(fn ($x) => $x['e']->quartier_id === $q->id);
                $actifs = $l->filter(fn ($x) => in_array($x['statut']->value, ['a_jour', 'a_payer', 'en_retard'], true));

                return [
                    'id' => $q->id,
                    'code' => $q->code,
                    'nom' => $q->nom,
                    'centre' => $q->centre(),
                    'contour' => $q->contour,
                    'nb_etablissements' => $l->count(),
                    'nb_en_retard' => $l->where('statut.value', 'en_retard')->count(),
                    'taux_a_jour' => $actifs->count() ? round($actifs->where('statut.value', 'a_jour')->count() / $actifs->count(), 3) : null,
                    'montant_du' => $l->sum('du'),
                ];
            }),
            'marches' => Marche::where('commune_id', $commune->id)->with('quartier')->withCount('etablissements')->orderBy('nom')->get()->map(fn (Marche $m) => [
                'id' => $m->id,
                'code' => $m->code,
                'nom' => $m->nom,
                'quartier' => $m->quartier?->nom,
                'position' => [$m->lat, $m->lng],
                'nb_etablissements' => $m->etablissements_count,
            ]),
            'etablissements' => $lignes->map(fn ($l) => SituationCommune::resumeLeger($l))->values(),
            'agents' => $this->agents()->values(),
            'projets' => ProjetCommunal::where('commune_id', $commune->id)->whereNotNull('lat')->get()->map(fn ($p) => [
                'id' => $p->id, 'titre' => $p->titre, 'statut' => $p->statut, 'avancement' => $p->avancement,
                'budget' => $p->budget, 'position' => [$p->lat, $p->lng], 'publie' => $p->publie,
            ]),
        ]);
    }

    /** GET /admin/agents/carte — position et service en cours de chaque agent (rafraîchi par le site). */
    public function agentsCarte(): JsonResponse
    {
        $agents = $this->agents();

        return response()->json([
            'data' => $agents->values(),
            'meta' => [
                'en_service' => $agents->where('en_service', true)->count(),
                'hors_service' => $agents->where('en_service', false)->count(),
                'points_hors_commune' => $agents->sum(fn ($a) => $a['service']['nb_points_hors_commune'] ?? 0),
            ],
        ]);
    }

    private function agents()
    {
        $agents = Agent::where('commune_id', $this->communeId())->where('actif', true)->orderBy('nom')->get();
        $enCours = ServiceAgent::whereIn('agent_id', $agents->pluck('id'))->whereNull('fin')
            ->with('points')->get()->keyBy('agent_id');
        // Dernière position connue des agents hors service : fin de leur dernière tournée.
        $derniers = ServiceAgent::whereIn('agent_id', $agents->pluck('id'))->whereNotNull('dernier_lat')
            ->orderByDesc('debut')->get()->unique('agent_id')->keyBy('agent_id');

        return $agents->map(function (Agent $a) use ($enCours, $derniers) {
            $s = $enCours[$a->id] ?? null;
            $d = $s ?? ($derniers[$a->id] ?? null);

            return [
                'id' => $a->id,
                'matricule' => $a->matricule,
                'nom' => $a->nom,
                'telephone' => $a->telephone,
                'en_service' => $s !== null,
                'position' => $d?->dernier_lat ? ['lat' => $d->dernier_lat, 'lng' => $d->dernier_lng, 'at' => $d->dernier_point_at?->toIso8601String()] : null,
                'service' => $s ? [
                    'uuid' => $s->uuid,
                    'debut' => $s->debut->toIso8601String(),
                    'distance_m' => $s->distance_m,
                    'nb_points' => $s->nb_points,
                    'nb_points_hors_commune' => $s->nb_points_hors_commune,
                    'trace' => $s->points->map(fn ($p) => [$p->lat, $p->lng])->values(),
                ] : null,
            ];
        });
    }
}
