<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Models\Agent;
use App\Models\ClotureCaisse;
use App\Models\Paiement;
use App\Models\Reclamation;
use App\Models\ServiceAgent;
use App\Models\Signalement;
use App\Services\Admin\SituationCommune;
use Illuminate\Http\JsonResponse;

/** GET /admin/tableau-de-bord — indicateurs clés du bureau. */
class TableauDeBordController extends AdminController
{
    public function __construct(private readonly SituationCommune $situation) {}

    public function __invoke(): JsonResponse
    {
        $communeId = $this->communeId();
        $lignes = $this->situation->lignes($this->situation->requete($communeId));
        $compteurs = $this->situation->compteurs($lignes);

        $debutAnnee = now()->subMonths(11)->startOfMonth();
        $confirmes = Paiement::where('commune_id', $communeId)->where('statut', 'confirme')
            ->where('date_paiement', '>=', $debutAnnee)->get(['total', 'operateur', 'canal', 'date_paiement', 'etablissement_id']);

        $aujourdhui = now()->toDateString();
        $mois = now()->format('Y-m');
        $duJour = $confirmes->filter(fn ($p) => $p->date_paiement->toDateString() === $aujourdhui);
        $duMois = $confirmes->filter(fn ($p) => $p->date_paiement->format('Y-m') === $mois);
        $moisPrecedent = $confirmes->filter(fn ($p) => $p->date_paiement->format('Y-m') === now()->subMonthNoOverflow()->format('Y-m'));

        $actifs = $compteurs['a_jour'] + $compteurs['a_payer'] + $compteurs['en_retard'];
        $quartierDe = $lignes->mapWithKeys(fn ($l) => [$l['e']->id => $l['e']->quartier?->nom ?? '—']);

        $agentsActifs = Agent::where('commune_id', $communeId)->where('actif', true)->count();
        $enService = ServiceAgent::whereNull('fin')->whereHas('agent', fn ($q) => $q->where('commune_id', $communeId))->count();

        return response()->json([
            'encaissements' => [
                'jour' => (int) $duJour->sum('total'),
                'nb_jour' => $duJour->count(),
                'mois' => (int) $duMois->sum('total'),
                'nb_mois' => $duMois->count(),
                'mois_precedent' => (int) $moisPrecedent->sum('total'),
                'en_attente' => Paiement::where('commune_id', $communeId)->where('statut', 'en_attente')->count(),
            ],
            'etablissements' => [
                'total' => $lignes->count(),
                'par_statut' => $compteurs,
                'taux_a_jour' => $actifs ? round($compteurs['a_jour'] / $actifs, 3) : null,
                'montant_total_du' => (int) $lignes->sum('du'),
            ],
            'agents' => ['actifs' => $agentsActifs, 'en_service' => $enService],
            'a_traiter' => [
                'validations' => $compteurs['en_validation'],
                'reclamations' => Reclamation::where('statut', 'En cours')
                    ->whereHas('contribuable', fn ($q) => $q->where('commune_id', $communeId))->count(),
                'signalements' => Signalement::where('statut', 'Nouveau')->count(),
                'versements' => ClotureCaisse::where('statut_versement', 'a_verser')
                    ->whereHas('agent', fn ($q) => $q->where('commune_id', $communeId))->count(),
                'montant_a_verser' => (int) ClotureCaisse::where('statut_versement', 'a_verser')
                    ->whereHas('agent', fn ($q) => $q->where('commune_id', $communeId))->sum('total_especes'),
            ],
            'evolution' => collect(range(11, 0))->map(function ($i) use ($confirmes) {
                $m = now()->startOfMonth()->subMonths($i);
                $g = $confirmes->filter(fn ($p) => $p->date_paiement->format('Y-m') === $m->format('Y-m'));

                return ['mois' => $m->format('Y-m'), 'total' => (int) $g->sum('total'), 'nb' => $g->count()];
            })->values(),
            'par_operateur_mois' => $duMois->groupBy(fn ($p) => $p->operateur->value)
                ->map(fn ($g, $op) => ['operateur' => $op, 'libelle' => $g->first()->operateur->libelle(), 'total' => (int) $g->sum('total'), 'nb' => $g->count()])
                ->sortByDesc('total')->values(),
            'par_quartier_mois' => $duMois->groupBy(fn ($p) => $quartierDe[$p->etablissement_id] ?? '—')
                ->map(fn ($g, $q) => ['quartier' => $q, 'total' => (int) $g->sum('total'), 'nb' => $g->count()])
                ->sortByDesc('total')->values()->take(8),
            'derniers_paiements' => Paiement::where('commune_id', $communeId)->with('etablissement.activite', 'agent')
                ->latest('date_paiement')->limit(8)->get()->map(fn (Paiement $p) => [
                    'uuid' => $p->uuid,
                    'numero_recu' => $p->numero_recu,
                    'date' => $p->date_paiement->toIso8601String(),
                    'etablissement' => ['id' => $p->etablissement->id, 'code' => $p->etablissement->code, 'nom' => $p->etablissement->nom],
                    'operateur' => $p->operateur->value,
                    'operateur_libelle' => $p->operateur->libelle(),
                    'canal' => $p->canal->value,
                    'statut' => $p->statut->value,
                    'statut_libelle' => $p->statut->libelle(),
                    'total' => $p->total,
                    'agent' => $p->agent?->only(['matricule', 'nom']),
                ]),
        ]);
    }
}
