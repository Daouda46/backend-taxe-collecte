<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\Operateur;
use App\Models\Agent;
use App\Models\Paiement;
use App\Models\PaiementLigne;
use App\Models\Quartier;
use App\Models\Taxe;
use App\Services\Admin\SituationCommune;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Statistiques du bureau : encaissements par quartier, taxe, opérateur, agent et canal,
 * évolution mensuelle, taux d'établissements à jour, retardataires, exports CSV (Excel).
 */
class StatistiqueController extends AdminController
{
    public function __construct(private readonly SituationCommune $situation) {}

    /** GET /admin/statistiques?du=&au= (défaut : mois en cours) */
    public function index(Request $request): JsonResponse
    {
        [$du, $au] = $this->periode($request);
        $du ??= now()->startOfMonth()->toDateString();
        $au ??= now()->toDateString();
        $communeId = $this->communeId();

        $paiements = Paiement::where('commune_id', $communeId)->where('statut', 'confirme')
            ->whereDate('date_paiement', '>=', $du)->whereDate('date_paiement', '<=', $au)
            ->with('etablissement:id,quartier_id')->get(['id', 'etablissement_id', 'agent_id', 'operateur', 'canal', 'total', 'frais', 'penalites', 'montant_taxes', 'date_paiement']);

        $lignes = $this->situation->lignes($this->situation->requete($communeId));
        $quartiers = Quartier::where('commune_id', $communeId)->orderBy('nom')->get();
        $agents = Agent::where('commune_id', $communeId)->orderBy('nom')->get();

        $parQuartier = $quartiers->map(function (Quartier $q) use ($paiements, $lignes) {
            $p = $paiements->filter(fn ($x) => $x->etablissement?->quartier_id === $q->id);
            $l = $lignes->filter(fn ($x) => $x['e']->quartier_id === $q->id);

            return ['quartier_id' => $q->id, 'quartier' => $q->nom] + $this->encaisse($p) + $this->taux($l);
        })->sortByDesc('total')->values();

        $taxeLignes = PaiementLigne::whereIn('paiement_id', $paiements->pluck('id'))->get(['taxe_id', 'montant', 'penalite', 'nb_periodes']);
        $parTaxe = Taxe::where('commune_id', $communeId)->orderBy('code')->get()->map(function (Taxe $t) use ($taxeLignes, $lignes) {
            $g = $taxeLignes->where('taxe_id', $t->id);
            $assujettis = $lignes->filter(fn ($l) => $l['e']->assujettissements->contains('taxe_id', $t->id));

            return [
                'taxe_id' => $t->id,
                'code' => $t->code,
                'libelle' => $t->libelle,
                'total' => (int) ($g->sum('montant') + $g->sum('penalite')),
                'penalites' => (int) $g->sum('penalite'),
                'nb_periodes' => (int) $g->sum('nb_periodes'),
                'nb_assujettis' => $assujettis->count(),
            ];
        })->sortByDesc('total')->values();

        $parOperateur = collect(Operateur::cases())->map(fn (Operateur $o) => [
            'operateur' => $o->value, 'libelle' => $o->libelle(),
        ] + $this->encaisse($paiements->where('operateur', $o)))->sortByDesc('total')->values();

        $parCanal = $paiements->groupBy(fn ($p) => $p->canal->value)
            ->map(fn ($g, $c) => ['canal' => $c] + $this->encaisse($g))->sortByDesc('total')->values();

        $parAgent = $agents->map(fn (Agent $a) => [
            'agent_id' => $a->id, 'matricule' => $a->matricule, 'nom' => $a->nom,
        ] + $this->encaisse($paiements->where('agent_id', $a->id)) + [
            'especes' => (int) $paiements->where('agent_id', $a->id)->where('operateur', Operateur::Especes)->sum('total'),
        ])->sortByDesc('total')->values();

        $evolution = $this->evolution($communeId);

        return response()->json([
            'du' => $du,
            'au' => $au,
            'resume' => $this->encaisse($paiements) + [
                'frais' => (int) $paiements->sum('frais'),
                'penalites' => (int) $paiements->sum('penalites'),
                'application' => (int) $paiements->where('canal.value', 'Application')->sum('total'),
                'agents' => (int) $paiements->where('canal.value', 'Agent')->sum('total'),
            ] + $this->taux($lignes),
            'par_jour' => $paiements->groupBy(fn ($p) => $p->date_paiement->toDateString())
                ->map(fn ($g, $j) => ['jour' => $j] + $this->encaisse($g))->sortBy('jour')->values(),
            'par_quartier' => $parQuartier,
            'par_taxe' => $parTaxe,
            'par_operateur' => $parOperateur,
            'par_canal' => $parCanal,
            'par_agent' => $parAgent,
            'evolution' => $evolution,
        ]);
    }

    /** GET /admin/retardataires?quartier_id=&min_montant=&page= — établissements en retard, du plus gros montant dû. */
    public function retardataires(Request $request): JsonResponse
    {
        $d = $request->validate(['quartier_id' => ['nullable', 'integer'], 'min_montant' => ['nullable', 'integer', 'min:0'], 'q' => ['nullable', 'string', 'max:60']]);
        $lignes = $this->retards($d);

        return $this->pagine($this->paginerCollection($lignes, $request, 25), fn ($l) => SituationCommune::resumeLeger($l), [
            'montant_total' => (int) $lignes->sum('du'),
        ]);
    }

    /** GET /admin/exports/{type}?… — CSV (séparateur « ; », UTF-8 avec BOM, s'ouvre dans Excel). */
    public function export(Request $request, string $type): StreamedResponse
    {
        [$entetes, $lignes] = match ($type) {
            'paiements' => $this->exportPaiements($request),
            'etablissements' => $this->exportEtablissements($request, false),
            'retardataires' => $this->exportEtablissements($request, true),
            'clotures' => $this->exportClotures($request),
            'contribuables' => $this->exportContribuables(),
            'agents' => $this->exportAgents($request),
            default => abort(404),
        };

        $nom = "{$type}-".now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($entetes, $lignes) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, $entetes, ';');
            foreach ($lignes as $l) {
                fputcsv($f, $l, ';');
            }
            fclose($f);
        }, $nom, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ------------------------------------------------------------------

    private function encaisse(Collection $p): array
    {
        return ['total' => (int) $p->sum('total'), 'nb' => $p->count()];
    }

    private function taux(Collection $lignes): array
    {
        $actifs = $lignes->filter(fn ($x) => in_array($x['statut']->value, ['a_jour', 'a_payer', 'en_retard'], true));

        return [
            'nb_etablissements' => $lignes->count(),
            'nb_a_jour' => $actifs->where('statut.value', 'a_jour')->count(),
            'nb_en_retard' => $actifs->where('statut.value', 'en_retard')->count(),
            'taux_a_jour' => $actifs->count() ? round($actifs->where('statut.value', 'a_jour')->count() / $actifs->count(), 3) : null,
            'montant_du' => (int) $lignes->sum('du'),
        ];
    }

    private function evolution(int $communeId): Collection
    {
        $depuis = now()->startOfMonth()->subMonths(11);
        $p = Paiement::where('commune_id', $communeId)->where('statut', 'confirme')
            ->where('date_paiement', '>=', $depuis)->get(['total', 'operateur', 'date_paiement']);

        return collect(range(11, 0))->map(function ($i) use ($p) {
            $m = now()->startOfMonth()->subMonths($i)->format('Y-m');
            $g = $p->filter(fn ($x) => $x->date_paiement->format('Y-m') === $m);

            return [
                'mois' => $m,
                'total' => (int) $g->sum('total'),
                'nb' => $g->count(),
                'mobile_money' => (int) $g->where('operateur', '!=', Operateur::Especes)->sum('total'),
                'especes' => (int) $g->where('operateur', Operateur::Especes)->sum('total'),
            ];
        })->values();
    }

    private function retards(array $d): Collection
    {
        $q = $this->situation->requete($this->communeId())
            ->when($d['quartier_id'] ?? null, fn ($q, $v) => $q->where('quartier_id', $v))
            ->when($d['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('code', 'like', "%$t%")->orWhere('proprietaire_nom', 'like', "%$t%")));

        return $this->situation->lignes($q)
            ->filter(fn ($l) => $l['statut']->value === 'en_retard' && $l['du'] >= ($d['min_montant'] ?? 0))
            ->sortByDesc('du')->values();
    }

    private function exportPaiements(Request $request): array
    {
        $q = app(PaiementController::class)->requetePourExport($request)
            ->with('etablissement.activite', 'etablissement.quartier', 'agent', 'lignes.taxe')->latest('date_paiement');

        return [
            ['Date', 'N° reçu', 'Statut', 'Établissement', 'Activité', 'Quartier', 'Taxes', 'Opérateur', 'Canal', 'Référence opérateur', 'Téléphone payeur', 'Agent', 'Montant taxes', 'Pénalités', 'Frais', 'Total'],
            $q->lazy()->map(fn (Paiement $p) => [
                $p->date_paiement->format('d/m/Y H:i'), $p->numero_recu, $p->statut->libelle(), $p->etablissement->code,
                $p->etablissement->nom, $p->etablissement->quartier?->nom,
                $p->lignes->map(fn ($l) => "{$l->taxe->code} ×{$l->nb_periodes}")->implode(', '),
                $p->operateur->libelle(), $p->canal->value, $p->reference_operateur, $p->telephone_payeur,
                $p->agent?->matricule, $p->montant_taxes, $p->penalites, $p->frais, $p->total,
            ]),
        ];
    }

    private function exportEtablissements(Request $request, bool $retardSeulement): array
    {
        $d = $request->validate(['quartier_id' => ['nullable', 'integer'], 'statut' => ['nullable', 'string'], 'min_montant' => ['nullable', 'integer']]);
        $lignes = $retardSeulement
            ? $this->retards($d)
            : $this->situation->lignes($this->situation->requete($this->communeId())
                ->when($d['quartier_id'] ?? null, fn ($q, $v) => $q->where('quartier_id', $v)))
                ->when($d['statut'] ?? null, fn ($c, $s) => $c->filter(fn ($l) => $l['statut']->value === $s));

        return [
            ['Code', 'Activité', 'Catégorie', 'Quartier', 'Marché', 'Emplacement', 'Propriétaire', 'Téléphone', 'Contribuable rattaché', 'Statut', 'Périodes en retard', 'Montant dû', 'Latitude', 'Longitude', 'Recensé le'],
            $lignes->map(fn ($l) => [
                $l['e']->code, $l['e']->nom, $l['e']->activite?->categorie?->libelle, $l['e']->quartier?->nom, $l['e']->marche?->nom,
                $l['e']->emplacement, $l['e']->proprietaire_nom, $l['e']->proprietaire_tel, $l['e']->contribuable?->nom_complet,
                $l['statut']->libelle(), $l['retards'], $l['du'], $l['e']->lat, $l['e']->lng, $l['e']->date_recensement?->format('d/m/Y'),
            ]),
        ];
    }

    private function exportClotures(Request $request): array
    {
        [$du, $au] = $this->periode($request);
        $q = \App\Models\ClotureCaisse::whereHas('agent', fn ($a) => $a->where('commune_id', $this->communeId()))
            ->when($du, fn ($q) => $q->whereDate('date_journee', '>=', $du))
            ->when($au, fn ($q) => $q->whereDate('date_journee', '<=', $au))
            ->with('agent', 'recuPar')->latest('date_journee');

        return [
            ['Journée', 'Agent', 'Matricule', 'Clôturée à', 'Espèces', 'Mobile money', 'Reçus', 'Statut', 'Montant versé', 'Écart', 'Reçu par', 'Observation'],
            $q->lazy()->map(fn ($c) => [
                $c->date_journee->format('d/m/Y'), $c->agent?->nom, $c->agent?->matricule, $c->cloture_at->format('H:i'),
                $c->total_especes, $c->total_mobile_money, $c->nb_recus,
                ['a_verser' => 'À verser', 'verse' => 'Versé', 'ecart' => 'Écart'][$c->statut_versement] ?? $c->statut_versement,
                $c->montant_verse, $c->montant_verse !== null ? $c->total_especes - $c->montant_verse : null,
                $c->recuPar?->nom, $c->observation,
            ]),
        ];
    }

    private function exportContribuables(): array
    {
        $q = \App\Models\Contribuable::where('commune_id', $this->communeId())->withCount('etablissements')->orderBy('nom');

        return [
            ['Code', 'Nom', 'Prénoms', 'Téléphone', 'CNI', 'Langue', 'Établissements', 'Actif', 'Inscrit le'],
            $q->lazy()->map(fn ($c) => [
                $c->code, $c->nom, $c->prenoms, $c->telephone, $c->cni, $c->langue, $c->etablissements_count,
                $c->actif ? 'Oui' : 'Non', $c->created_at?->format('d/m/Y'),
            ]),
        ];
    }

    private function exportAgents(Request $request): array
    {
        [$du, $au] = $this->periode($request);
        $du ??= now()->startOfMonth()->toDateString();
        $au ??= now()->toDateString();
        $agents = Agent::where('commune_id', $this->communeId())->with('quartiers')->orderBy('matricule')->get();
        $p = Paiement::whereIn('agent_id', $agents->pluck('id'))->where('statut', 'confirme')
            ->whereDate('date_paiement', '>=', $du)->whereDate('date_paiement', '<=', $au)->get(['agent_id', 'operateur', 'total']);
        $c = \App\Models\Controle::whereIn('agent_id', $agents->pluck('id'))
            ->whereDate('date_controle', '>=', $du)->whereDate('date_controle', '<=', $au)
            ->selectRaw('agent_id, count(*) as nb')->groupBy('agent_id')->pluck('nb', 'agent_id');

        return [
            ['Matricule', 'Nom', 'Téléphone', 'Quartiers', "Encaissé ($du → $au)", 'Dont espèces', 'Reçus', 'Contrôles', 'Plaques restantes', 'Actif'],
            $agents->map(fn ($a) => [
                $a->matricule, $a->nom, $a->telephone, $a->quartiers->pluck('nom')->implode(', '),
                (int) $p->where('agent_id', $a->id)->sum('total'),
                (int) $p->where('agent_id', $a->id)->where('operateur', Operateur::Especes)->sum('total'),
                $p->where('agent_id', $a->id)->count(), (int) ($c[$a->id] ?? 0), $a->plaques_restantes, $a->actif ? 'Oui' : 'Non',
            ]),
        ];
    }
}
