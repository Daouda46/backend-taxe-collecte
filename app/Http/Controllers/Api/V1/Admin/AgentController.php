<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\Operateur;
use App\Exceptions\ErreurMetier;
use App\Http\Resources\AgentResource;
use App\Models\Agent;
use App\Models\Contribuable;
use App\Models\Controle;
use App\Models\JournalAudit;
use App\Models\Paiement;
use App\Models\ServiceAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * Gestion des agents collecteurs : comptes, PIN, quartiers, objectifs, espèces, plaques,
 * et suivi terrain (tournées, tracés GPS, contrôles, encaissements).
 */
class AgentController extends AdminController
{
    /** GET /admin/agents?q=&actif=&quartier_id= — liste avec l'activité du jour. */
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'actif' => ['nullable', 'boolean'],
            'quartier_id' => ['nullable', 'integer'],
        ]);
        $agents = Agent::where('commune_id', $this->communeId())
            ->with(['quartiers', 'services' => fn ($q) => $q->whereNull('fin')])
            ->when($d['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('nom', 'like', "%$t%")
                ->orWhere('matricule', 'like', "%$t%")->orWhere('telephone', 'like', "%$t%")))
            ->when(isset($d['actif']), fn ($q) => $q->where('actif', (bool) $d['actif']))
            ->when($d['quartier_id'] ?? null, fn ($q, $v) => $q->whereHas('quartiers', fn ($w) => $w->where('quartiers.id', $v)))
            ->orderBy('matricule')
            ->get();

        $jour = $this->activiteDuJour($agents->pluck('id')->all());

        return response()->json(['data' => $agents->map(fn (Agent $a) => (new AgentResource($a))->resolve() + [
            'en_service' => $a->services->isNotEmpty(),
            'service_en_cours' => $a->services->first()?->uuid,
            'jour' => $jour[$a->id] ?? ['encaisse' => 0, 'especes' => 0, 'nb_recus' => 0, 'nb_controles' => 0],
        ])]);
    }

    /** GET /admin/agents/{id} — fiche, activité du jour et 30 derniers jours. */
    public function show(int $id): JsonResponse
    {
        $a = $this->agent($id)->load('quartiers');
        $service = $a->serviceEnCours();
        $depuis = now()->subDays(29)->startOfDay();

        $paiements = Paiement::where('agent_id', $a->id)->where('statut', 'confirme')
            ->where('date_paiement', '>=', $depuis)->get(['total', 'operateur', 'date_paiement']);
        $controles = Controle::where('agent_id', $a->id)->where('date_controle', '>=', $depuis)->get(['date_controle', 'mise_en_demeure']);

        $parJour = collect(range(29, 0))->map(function ($i) use ($paiements, $controles) {
            $j = now()->subDays($i)->toDateString();

            return [
                'date' => $j,
                'encaisse' => $paiements->filter(fn ($p) => $p->date_paiement->toDateString() === $j)->sum('total'),
                'nb_controles' => $controles->filter(fn ($c) => $c->date_controle->toDateString() === $j)->count(),
            ];
        });

        return response()->json(['data' => (new AgentResource($a))->resolve() + [
            'en_service' => $service !== null,
            'service_en_cours' => $service ? $this->resumeService($service) : null,
            'jour' => $this->activiteDuJour([$a->id])[$a->id] ?? ['encaisse' => 0, 'especes' => 0, 'nb_recus' => 0, 'nb_controles' => 0],
            'trente_jours' => [
                'encaisse' => $paiements->sum('total'),
                'nb_recus' => $paiements->count(),
                'nb_controles' => $controles->count(),
                'nb_mises_en_demeure' => $controles->where('mise_en_demeure', true)->count(),
                'par_jour' => $parJour,
            ],
            'nb_etablissements_recenses' => $a->etablissementsRecenses()->count(),
        ]]);
    }

    /** POST /admin/agents */
    public function store(Request $request): JsonResponse
    {
        $d = $this->valider($request, null);
        $a = DB::transaction(function () use ($d) {
            $a = Agent::create([
                'commune_id' => $this->communeId(),
                'matricule' => $d['matricule'] ?? $this->prochainMatricule(),
                'nom' => $d['nom'],
                'telephone' => Contribuable::normaliserTelephone($d['telephone']),
                'pin_hash' => Hash::make($d['pin']),
                'fonction' => $d['fonction'] ?? 'Agent collecteur',
                'objectif_controles' => $d['objectif_controles'] ?? 25,
                'objectif_montant' => $d['objectif_montant'] ?? 60000,
                'plaques_restantes' => $d['plaques_restantes'] ?? 40,
                'autorise_especes' => $d['autorise_especes'] ?? true,
                'plafond_especes' => $d['plafond_especes'] ?? 150000,
                'actif' => $d['actif'] ?? true,
            ]);
            $a->quartiers()->sync($d['quartiers'] ?? []);
            JournalAudit::noter('agent.creation', $a, null, $a->only(['matricule', 'nom', 'telephone']));

            return $a;
        });

        return response()->json(['data' => (new AgentResource($a->load('quartiers')))->resolve()], 201);
    }

    /** PATCH /admin/agents/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $a = $this->agent($id);
        $d = $this->valider($request, $a);

        DB::transaction(function () use ($a, $d) {
            $avant = $a->only(['nom', 'telephone', 'fonction', 'objectif_controles', 'objectif_montant', 'autorise_especes', 'plafond_especes', 'actif']);
            $champs = collect($d)->except(['pin', 'quartiers', 'matricule'])->all();
            if (isset($champs['telephone'])) {
                $champs['telephone'] = Contribuable::normaliserTelephone($champs['telephone']);
            }
            if (isset($d['pin'])) {
                $champs['pin_hash'] = Hash::make($d['pin']);
            }
            $a->update($champs);
            if (array_key_exists('quartiers', $d)) {
                $a->quartiers()->sync($d['quartiers'] ?? []);
            }
            if (($d['actif'] ?? true) === false) {
                // Désactivation : fin du service en cours et des sessions.
                $a->serviceEnCours()?->update(['fin' => now(), 'motif_fin' => 'automatique']);
                $a->tokens()->delete();
            }
            JournalAudit::noter('agent.modification', $a, $avant, collect($champs)->except('pin_hash')->all() + (isset($d['pin']) ? ['pin' => 'modifié'] : []));
        });

        return response()->json(['data' => (new AgentResource($a->fresh()->load('quartiers')))->resolve()]);
    }

    /** POST /admin/agents/{id}/plaques {nombre} — dotation en plaques QR. */
    public function plaques(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['nombre' => ['required', 'integer', 'min:1', 'max:1000']]);
        $a = $this->agent($id);
        $a->increment('plaques_restantes', $d['nombre']);
        JournalAudit::noter('agent.dotation_plaques', $a, null, ['nombre' => $d['nombre'], 'total' => $a->plaques_restantes]);

        return response()->json(['data' => (new AgentResource($a->load('quartiers')))->resolve()]);
    }

    /** POST /admin/agents/{id}/reinitialiser {pin} — nouveau PIN et nouvelle confirmation du numéro. */
    public function reinitialiser(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['pin' => ['required', 'digits_between:4,6']], ['pin.digits_between' => 'Le PIN doit comporter 4 à 6 chiffres.']);
        $a = $this->agent($id);
        $a->forceFill(['pin_hash' => Hash::make($d['pin']), 'telephone_verifie_at' => null, 'device_id' => null])->save();
        $a->tokens()->delete();
        JournalAudit::noter('agent.reinitialisation_pin', $a);

        return response()->json(['message' => 'PIN réinitialisé. L’agent confirmera son numéro par SMS à la prochaine connexion.']);
    }

    /** GET /admin/agents/{id}/services?du=&au= — tournées d'un agent. */
    public function services(Request $request, int $id): JsonResponse
    {
        [$du, $au] = $this->periode($request);
        $a = $this->agent($id);
        $p = ServiceAgent::where('agent_id', $a->id)
            ->when($du, fn ($q) => $q->whereDate('debut', '>=', $du))
            ->when($au, fn ($q) => $q->whereDate('debut', '<=', $au))
            ->withCount(['controles', 'paiements' => fn ($q) => $q->where('statut', 'confirme')])
            ->withSum(['paiements as encaisse' => fn ($q) => $q->where('statut', 'confirme')], 'total')
            ->latest('debut')
            ->paginate($this->parPage($request));

        return $this->pagine($p, fn (ServiceAgent $s) => $this->resumeService($s) + [
            'nb_controles' => $s->controles_count,
            'nb_paiements' => $s->paiements_count,
            'encaisse' => (int) $s->encaisse,
        ]);
    }

    /** GET /admin/services/{uuid} — tracé (en direct ou historique), contrôles et encaissements. */
    public function service(string $uuid): JsonResponse
    {
        $s = ServiceAgent::where('uuid', $uuid)
            ->whereHas('agent', fn ($q) => $q->where('commune_id', $this->communeId()))
            ->with([
                'agent', 'points',
                'controles' => fn ($q) => $q->orderBy('date_controle')->with('etablissement.activite'),
                'paiements' => fn ($q) => $q->orderBy('date_paiement')->with('etablissement.activite'),
            ])
            ->firstOrFail();

        return response()->json(['data' => $this->resumeService($s) + [
            'agent' => $s->agent->only(['id', 'matricule', 'nom', 'telephone']),
            'points' => $s->points->map(fn ($p) => [
                'lat' => $p->lat, 'lng' => $p->lng, 'precision' => $p->precision_m,
                'dans_commune' => $p->dans_commune, 'at' => $p->enregistre_at->toIso8601String(),
            ]),
            'controles' => $s->controles->map(fn (Controle $c) => [
                'id' => $c->id,
                'date' => $c->date_controle->toIso8601String(),
                'etablissement' => ['id' => $c->etablissement->id, 'code' => $c->etablissement->code, 'nom' => $c->etablissement->nom],
                'resultat' => $c->resultat,
                'type_constat' => $c->type_constat,
                'montant_du' => $c->montant_du,
                'mise_en_demeure' => $c->mise_en_demeure,
                'position' => $c->lat ? ['lat' => $c->lat, 'lng' => $c->lng] : null,
            ]),
            'paiements' => $s->paiements->map(fn (Paiement $p) => [
                'uuid' => $p->uuid,
                'numero_recu' => $p->numero_recu,
                'date' => $p->date_paiement->toIso8601String(),
                'etablissement' => ['id' => $p->etablissement->id, 'code' => $p->etablissement->code, 'nom' => $p->etablissement->nom],
                'operateur' => $p->operateur->value,
                'operateur_libelle' => $p->operateur->libelle(),
                'statut' => $p->statut->value,
                'total' => $p->total,
                'position' => $p->lat ? ['lat' => $p->lat, 'lng' => $p->lng] : null,
            ]),
        ]]);
    }

    // ------------------------------------------------------------------

    private function agent(int $id): Agent
    {
        return Agent::where('commune_id', $this->communeId())->findOrFail($id);
    }

    private function resumeService(ServiceAgent $s): array
    {
        return [
            'uuid' => $s->uuid,
            'debut' => $s->debut->toIso8601String(),
            'fin' => $s->fin?->toIso8601String(),
            'en_cours' => $s->en_cours,
            'duree_secondes' => $s->duree_secondes,
            'source' => $s->source,
            'distance_m' => $s->distance_m,
            'nb_points' => $s->nb_points,
            'nb_points_hors_commune' => $s->nb_points_hors_commune,
            'derniere_position' => $s->dernier_lat ? ['lat' => $s->dernier_lat, 'lng' => $s->dernier_lng, 'at' => $s->dernier_point_at?->toIso8601String()] : null,
            'motif_fin' => $s->motif_fin,
        ];
    }

    /** @return array<int, array{encaisse:int, especes:int, nb_recus:int, nb_controles:int}> */
    private function activiteDuJour(array $ids): array
    {
        $paiements = Paiement::whereIn('agent_id', $ids)->where('statut', 'confirme')
            ->whereDate('date_paiement', now()->toDateString())->get(['agent_id', 'operateur', 'total']);
        $controles = Controle::whereIn('agent_id', $ids)->whereDate('date_controle', now()->toDateString())
            ->selectRaw('agent_id, count(*) as nb')->groupBy('agent_id')->pluck('nb', 'agent_id');

        $res = [];
        foreach ($ids as $id) {
            $p = $paiements->where('agent_id', $id);
            $res[$id] = [
                'encaisse' => (int) $p->sum('total'),
                'especes' => (int) $p->where('operateur', Operateur::Especes)->sum('total'),
                'nb_recus' => $p->count(),
                'nb_controles' => (int) ($controles[$id] ?? 0),
            ];
        }

        return $res;
    }

    private function valider(Request $request, ?Agent $agent): array
    {
        $req = $agent ? 'sometimes' : 'required';

        return $request->validate([
            'matricule' => ['nullable', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/', Rule::unique('agents', 'matricule')->ignore($agent?->id)],
            'nom' => [$req, 'string', 'max:150'],
            'telephone' => [$req, 'string', 'max:20'],
            'pin' => [$agent ? 'nullable' : 'required', 'digits_between:4,6'],
            'fonction' => ['nullable', 'string', 'max:150'],
            'objectif_controles' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'objectif_montant' => ['sometimes', 'integer', 'min:0'],
            'plaques_restantes' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'autorise_especes' => ['sometimes', 'boolean'],
            'plafond_especes' => ['sometimes', 'integer', 'min:0'],
            'actif' => ['sometimes', 'boolean'],
            'quartiers' => ['sometimes', 'nullable', 'array'],
            'quartiers.*' => ['integer', Rule::exists('quartiers', 'id')->where('commune_id', $this->communeId())],
        ], [
            'nom.required' => 'Saisissez le nom de l’agent.',
            'telephone.required' => 'Saisissez le téléphone de l’agent.',
            'pin.required' => 'Choisissez un PIN de 4 à 6 chiffres.',
            'pin.digits_between' => 'Le PIN doit comporter 4 à 6 chiffres.',
            'matricule.unique' => 'Ce matricule est déjà utilisé.',
        ]);
    }

    private function prochainMatricule(): string
    {
        $max = Agent::withTrashed()->pluck('matricule')
            ->map(fn ($m) => (int) preg_replace('/\D/', '', $m))->max() ?? 0;

        return sprintf('AGT-%04d', $max + 1);
    }
}
