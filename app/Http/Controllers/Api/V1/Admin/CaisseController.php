<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\Operateur;
use App\Exceptions\ErreurMetier;
use App\Models\Agent;
use App\Models\ClotureCaisse;
use App\Models\JournalAudit;
use App\Models\Paiement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Caisse des agents : situation du jour, clôtures, versements des espèces et écarts. */
class CaisseController extends AdminController
{
    /** GET /admin/caisse/jour?date= — caisse de chaque agent pour une journée. */
    public function jour(Request $request): JsonResponse
    {
        $d = $request->validate(['date' => ['nullable', 'date']]);
        $jour = $d['date'] ?? now()->toDateString();

        $agents = Agent::where('commune_id', $this->communeId())->orderBy('nom')->get();
        $paiements = Paiement::whereIn('agent_id', $agents->pluck('id'))->where('statut', 'confirme')
            ->whereDate('date_paiement', $jour)->get(['agent_id', 'operateur', 'total']);
        $clotures = ClotureCaisse::whereIn('agent_id', $agents->pluck('id'))->whereDate('date_journee', $jour)->get()->keyBy('agent_id');

        $lignes = $agents->map(function (Agent $a) use ($paiements, $clotures) {
            $p = $paiements->where('agent_id', $a->id);
            $c = $clotures[$a->id] ?? null;
            $especes = (int) $p->where('operateur', Operateur::Especes)->sum('total');

            return [
                'agent' => ['id' => $a->id, 'matricule' => $a->matricule, 'nom' => $a->nom, 'actif' => $a->actif],
                'especes' => $especes,
                'mobile_money' => (int) $p->where('operateur', '!=', Operateur::Especes)->sum('total'),
                'nb_recus' => $p->count(),
                'objectif' => $a->objectif_montant,
                'plafond_especes' => $a->plafond_especes,
                'cloture' => $c ? $this->cloture($c) : null,
            ];
        })->filter(fn ($l) => $l['nb_recus'] > 0 || $l['cloture'] || $l['agent']['actif'])->values();

        return response()->json([
            'date' => $jour,
            'data' => $lignes,
            'totaux' => [
                'especes' => $lignes->sum('especes'),
                'mobile_money' => $lignes->sum('mobile_money'),
                'nb_recus' => $lignes->sum('nb_recus'),
                'nb_clotures' => $lignes->whereNotNull('cloture')->count(),
            ],
        ]);
    }

    /** GET /admin/clotures?statut=a_verser|verse|ecart&agent_id=&du=&au= */
    public function index(Request $request): JsonResponse
    {
        [$du, $au] = $this->periode($request);
        $d = $request->validate(['statut' => ['nullable', 'in:a_verser,verse,ecart'], 'agent_id' => ['nullable', 'integer']]);

        $q = ClotureCaisse::whereHas('agent', fn ($a) => $a->where('commune_id', $this->communeId()))
            ->when($d['statut'] ?? null, fn ($q, $v) => $q->where('statut_versement', $v))
            ->when($d['agent_id'] ?? null, fn ($q, $v) => $q->where('agent_id', $v))
            ->when($du, fn ($q) => $q->whereDate('date_journee', '>=', $du))
            ->when($au, fn ($q) => $q->whereDate('date_journee', '<=', $au));

        $resume = (clone $q)->selectRaw('statut_versement, count(*) as nb, sum(total_especes) as especes, sum(coalesce(montant_verse,0)) as verse')
            ->groupBy('statut_versement')->get()->keyBy('statut_versement');

        $p = $q->with('agent', 'recuPar')->latest('date_journee')->paginate($this->parPage($request, 25));

        return $this->pagine($p, fn (ClotureCaisse $c) => $this->cloture($c), [
            'a_verser' => ['nb' => (int) ($resume['a_verser']->nb ?? 0), 'montant' => (int) ($resume['a_verser']->especes ?? 0)],
            'verse' => ['nb' => (int) ($resume['verse']->nb ?? 0), 'montant' => (int) ($resume['verse']->verse ?? 0)],
            'ecart' => [
                'nb' => (int) ($resume['ecart']->nb ?? 0),
                'montant' => (int) (($resume['ecart']->especes ?? 0) - ($resume['ecart']->verse ?? 0)),
            ],
        ]);
    }

    /**
     * PATCH /admin/clotures/{id} {montant_verse, observation?}
     * Enregistre le versement des espèces : « versé » si le montant est exact, sinon « écart ».
     */
    public function versement(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'montant_verse' => ['required', 'integer', 'min:0'],
            'observation' => ['nullable', 'string', 'max:255'],
        ], ['montant_verse.required' => 'Saisissez le montant versé.']);

        $c = ClotureCaisse::whereHas('agent', fn ($a) => $a->where('commune_id', $this->communeId()))->findOrFail($id);
        if ($c->statut_versement === 'verse') {
            throw new ErreurMetier('Ce versement est déjà enregistré.', 'deja_verse');
        }
        $ecart = $c->total_especes - $d['montant_verse'];
        if ($ecart !== 0 && empty($d['observation'])) {
            throw new ErreurMetier('Un écart de '.number_format($ecart, 0, ',', ' ').' FCFA : indiquez une observation.', 'observation_requise', 422, ['ecart' => $ecart]);
        }

        $avant = $c->only(['statut_versement', 'montant_verse']);
        $c->update([
            'montant_verse' => $d['montant_verse'],
            'observation' => $d['observation'] ?? null,
            'statut_versement' => $ecart === 0 ? 'verse' : 'ecart',
            'verse_at' => now(),
            'recu_par_admin_id' => $request->user()->id,
        ]);
        JournalAudit::noter('caisse.versement', $c, $avant, $c->only(['statut_versement', 'montant_verse', 'observation']));

        return response()->json(['data' => $this->cloture($c->load('agent', 'recuPar'))]);
    }

    private function cloture(ClotureCaisse $c): array
    {
        return [
            'id' => $c->id,
            'agent' => $c->agent ? ['id' => $c->agent->id, 'matricule' => $c->agent->matricule, 'nom' => $c->agent->nom] : null,
            'date_journee' => $c->date_journee->toDateString(),
            'cloture_at' => $c->cloture_at->toIso8601String(),
            'total_especes' => $c->total_especes,
            'total_mobile_money' => $c->total_mobile_money,
            'nb_recus' => $c->nb_recus,
            'statut_versement' => $c->statut_versement,
            'montant_verse' => $c->montant_verse,
            'ecart' => $c->montant_verse !== null ? $c->total_especes - $c->montant_verse : null,
            'verse_at' => $c->verse_at?->toIso8601String(),
            'recu_par' => $c->recuPar?->nom,
            'observation' => $c->observation,
        ];
    }
}
