<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Resources\ContribuableResource;
use App\Http\Resources\PaiementResource;
use App\Models\Contribuable;
use App\Models\JournalAudit;
use App\Services\Admin\SituationCommune;
use App\Services\Echeances\EcheanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Comptes des contribuables (consultation, correction, désactivation). */
class ContribuableController extends AdminController
{
    public function __construct(
        private readonly SituationCommune $situation,
        private readonly EcheanceService $echeances,
    ) {}

    /** GET /admin/contribuables?q=&actif= */
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'actif' => ['nullable', 'boolean']]);
        $p = Contribuable::where('commune_id', $this->communeId())
            ->when($d['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('nom', 'like', "%$t%")
                ->orWhere('prenoms', 'like', "%$t%")->orWhere('telephone', 'like', "%$t%")
                ->orWhere('code', 'like', "%$t%")->orWhere('cni', 'like', "%$t%")))
            ->when(isset($d['actif']), fn ($q) => $q->where('actif', (bool) $d['actif']))
            ->withCount('etablissements')
            ->withSum(['paiements as total_paye' => fn ($q) => $q->where('statut', 'confirme')], 'total')
            ->latest()
            ->paginate($this->parPage($request));

        return $this->pagine($p, fn (Contribuable $c) => (new ContribuableResource($c))->resolve() + [
            'actif' => $c->actif,
            'telephone_verifie' => $c->telephone_verifie_at !== null,
            'nb_etablissements' => $c->etablissements_count,
            'total_paye' => (int) $c->total_paye,
            'derniere_connexion_at' => $c->derniere_connexion_at?->toIso8601String(),
            'inscrit_le' => $c->created_at?->toIso8601String(),
        ]);
    }

    /** GET /admin/contribuables/{id} — fiche : établissements, paiements, réclamations. */
    public function show(int $id): JsonResponse
    {
        $c = Contribuable::where('commune_id', $this->communeId())->findOrFail($id);
        $lignes = $this->situation->lignes($this->situation->requete($this->communeId())->where('contribuable_id', $c->id));

        return response()->json(['data' => (new ContribuableResource($c))->resolve() + [
            'actif' => $c->actif,
            'telephone_verifie' => $c->telephone_verifie_at !== null,
            'derniere_connexion_at' => $c->derniere_connexion_at?->toIso8601String(),
            'inscrit_le' => $c->created_at?->toIso8601String(),
            'en_regle' => $this->echeances->estEnRegle($c),
            'montant_total_du' => (int) $lignes->sum('du'),
            'etablissements' => $lignes->map(fn ($l) => SituationCommune::resumeLeger($l))->values(),
            'paiements' => PaiementResource::collection(
                $c->paiements()->with('etablissement.activite', 'lignes.taxe')->latest('date_paiement')->limit(50)->get(),
            )->resolve(),
            'reclamations' => $c->reclamations()->latest()->get(['id', 'numero', 'type', 'statut', 'created_at']),
        ]]);
    }

    /** PATCH /admin/contribuables/{id} {nom?, prenoms?, cni?, telephone?, langue?, actif?} */
    public function update(Request $request, int $id): JsonResponse
    {
        $c = Contribuable::where('commune_id', $this->communeId())->findOrFail($id);
        $d = $request->validate([
            'nom' => ['sometimes', 'string', 'max:100'],
            'prenoms' => ['sometimes', 'string', 'max:150'],
            'cni' => ['nullable', 'string', 'max:30'],
            'telephone' => ['sometimes', 'string', 'max:20'],
            'langue' => ['sometimes', 'string', 'max:30'],
            'actif' => ['sometimes', 'boolean'],
        ]);
        if (isset($d['telephone'])) {
            $d['telephone'] = Contribuable::normaliserTelephone($d['telephone']);
            $request->merge(['telephone' => $d['telephone']])->validate([
                'telephone' => ['digits:10', Rule::unique('contribuables', 'telephone')->ignore($c->id)],
            ], ['telephone.unique' => 'Ce numéro est déjà utilisé par un autre contribuable.', 'telephone.digits' => 'Le numéro doit comporter 10 chiffres.']);
        }

        $avant = $c->only(array_keys($d));
        $c->update($d);
        if (($d['actif'] ?? true) === false) {
            $c->tokens()->delete();
        }
        JournalAudit::noter('contribuable.modification', $c, $avant, $d);

        return $this->show($c->id);
    }
}
