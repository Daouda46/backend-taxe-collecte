<?php

namespace App\Http\Controllers\Api\V1\Paiements;

use App\Enums\CanalPaiement;
use App\Enums\Operateur;
use App\Enums\StatutPaiement;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaiementResource;
use App\Models\Agent;
use App\Models\Contribuable;
use App\Models\Etablissement;
use App\Models\Paiement;
use App\Services\Paiements\ErreurOperateur;
use App\Services\Paiements\PaiementService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class PaiementController extends Controller
{
    public function __construct(private readonly PaiementService $paiements) {}

    /**
     * POST /contribuable/paiements et /agent/paiements
     * {uuid?, etablissement_id, operateur, selection?, telephone_payeur?, date?, lat?, lng?}
     * Mobile money → 201 « en_attente » + consigne ; espèces (agent) → 201 « confirme » + reçu.
     */
    public function store(Request $request): JsonResponse
    {
        $u = $request->user();
        $d = $request->validate([
            'uuid' => ['nullable', 'uuid'],
            'etablissement_id' => ['required', 'integer'],
            'operateur' => ['required', Rule::enum(Operateur::class)],
            'selection' => ['nullable', 'array'],
            'selection.*' => ['integer', 'min:0', 'max:400'],
            'telephone_payeur' => ['nullable', 'string', 'max:20'],
            // Heure de l'encaissement sur le téléphone (mode hors connexion de l'agent).
            'date' => [Rule::prohibitedIf(! $u instanceof Agent), 'nullable', 'date', 'before_or_equal:now'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $e = Etablissement::avecEcheances()
            ->when($u instanceof Contribuable, fn ($q) => $q->where('contribuable_id', $u->id))
            ->when($u instanceof Agent, fn ($q) => $q->where('commune_id', $u->commune_id))
            ->findOrFail($d['etablissement_id']);

        $telephone = Contribuable::normaliserTelephone($d['telephone_payeur'] ?? ($u instanceof Contribuable ? $u->telephone : $e->proprietaire_tel));

        $r = $this->paiements->initier(
            $e,
            $d['selection'] ?? null,
            Operateur::from($d['operateur']),
            $u instanceof Agent ? CanalPaiement::Agent : CanalPaiement::Application,
            $telephone,
            $u instanceof Agent ? $u : null,
            $d['uuid'] ?? null,
            isset($d['date']) ? CarbonImmutable::parse($d['date']) : null,
            $d['lat'] ?? null,
            $d['lng'] ?? null,
        );

        return (new PaiementResource($r['paiement']->load('lignes.taxe', 'etablissement.activite')))
            ->additional([
                'instructions' => $r['instructions'],
                'lien_paiement' => $r['lien_paiement'],
                'deja_enregistre' => $r['existant'],
            ])
            ->response()
            ->setStatusCode($r['existant'] ? 200 : 201);
    }

    /** GET /paiements/{uuid} — suivi pendant la validation sur le téléphone. */
    public function show(Request $request, string $uuid): PaiementResource
    {
        $p = $this->visibles($request)->where('uuid', $uuid)->firstOrFail();

        // En attente : relit le statut chez l'opérateur, au plus une fois toutes les 10 secondes.
        if ($p->statut === StatutPaiement::EnAttente && Cache::add("paiement.actualise.{$p->id}", true, 10)) {
            try {
                $this->paiements->actualiser($p);
                $p->refresh();
            } catch (ErreurOperateur $e) {
                report($e);
            }
        }

        return new PaiementResource($p->load('lignes.taxe', 'etablissement.activite', 'agent'));
    }

    /**
     * GET /contribuable/paiements?etablissement_id=&operateur=&statut=&du=2026-01-01&au=2026-12-31
     * Historique avec totaux par mois (paiements confirmés).
     */
    public function historique(Request $request): JsonResponse
    {
        $d = $request->validate([
            'etablissement_id' => ['nullable', 'integer'],
            'operateur' => ['nullable', Rule::enum(Operateur::class)],
            'statut' => ['nullable', 'string'],
            'du' => ['nullable', 'date'],
            'au' => ['nullable', 'date'],
        ]);

        $q = $this->visibles($request)
            ->when($d['etablissement_id'] ?? null, fn ($q, $v) => $q->where('etablissement_id', $v))
            ->when($d['operateur'] ?? null, fn ($q, $v) => $q->where('operateur', $v))
            ->when($d['statut'] ?? null, fn ($q, $v) => $q->where('statut', $v))
            ->when($d['du'] ?? null, fn ($q, $v) => $q->whereDate('date_paiement', '>=', $v))
            ->when($d['au'] ?? null, fn ($q, $v) => $q->whereDate('date_paiement', '<=', $v))
            ->with('lignes.taxe', 'etablissement.activite')
            ->latest('date_paiement');

        $liste = $q->get();
        $parMois = $liste->where('statut.value', 'confirme')
            ->groupBy(fn (Paiement $p) => $p->date_paiement->format('Y-m'))
            ->map(fn ($g, $mois) => ['mois' => $mois, 'nb' => $g->count(), 'total' => $g->sum('total')])
            ->values();

        return response()->json([
            'data' => PaiementResource::collection($liste),
            'meta' => [
                'total_confirme' => $liste->where('statut.value', 'confirme')->sum('total'),
                'par_mois' => $parMois,
            ],
        ]);
    }

    /** Paiements visibles par l'utilisateur connecté. */
    private function visibles(Request $request): Builder
    {
        $u = $request->user();

        return Paiement::query()
            ->when($u instanceof Contribuable, fn ($q) => $q->where(fn ($w) => $w
                ->where('contribuable_id', $u->id)
                ->orWhereIn('etablissement_id', $u->etablissements()->select('id'))))
            ->when($u instanceof Agent, fn ($q) => $q->where('commune_id', $u->commune_id));
    }
}
