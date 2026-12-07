<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CanalPaiement;
use App\Enums\Operateur;
use App\Enums\StatutPaiement;
use App\Exceptions\ErreurMetier;
use App\Http\Resources\PaiementResource;
use App\Models\JournalAudit;
use App\Models\NotificationContribuable;
use App\Models\Paiement;
use App\Models\PeriodePayee;
use App\Models\WebhookOperateur;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Paiements de la commune : recherche, détail, annulation / remboursement, rapprochement opérateurs. */
class PaiementController extends AdminController
{
    /**
     * GET /admin/paiements?q=&statut=&operateur=&canal=&agent_id=&quartier_id=&etablissement_id=&du=&au=&page=
     * meta : totaux de la recherche (confirmés), par opérateur.
     */
    public function index(Request $request): JsonResponse
    {
        $q = $this->requete($request);
        $totaux = (clone $q)->where('statut', StatutPaiement::Confirme)
            ->selectRaw('operateur, count(*) as nb, sum(total) as total, sum(frais) as frais, sum(penalites) as penalites')
            ->groupBy('operateur')->get();

        $p = $q->with('etablissement.activite', 'agent', 'contribuable')->latest('date_paiement')->paginate($this->parPage($request, 25));

        return $this->pagine($p, fn (Paiement $x) => (new PaiementResource($x))->resolve() + [
            'contribuable' => $x->contribuable ? ['id' => $x->contribuable->id, 'nom' => $x->contribuable->nom_complet] : null,
        ], [
            'total_confirme' => (int) $totaux->sum('total'),
            'nb_confirme' => (int) $totaux->sum('nb'),
            'frais' => (int) $totaux->sum('frais'),
            'penalites' => (int) $totaux->sum('penalites'),
            'par_operateur' => $totaux->map(fn ($t) => [
                'operateur' => $t->operateur->value, 'libelle' => $t->operateur->libelle(), 'nb' => (int) $t->nb, 'total' => (int) $t->total,
            ])->values(),
        ]);
    }

    /** GET /admin/paiements/{uuid} — détail, historique des notifications opérateur. */
    public function show(string $uuid): JsonResponse
    {
        $p = Paiement::where('commune_id', $this->communeId())->where('uuid', $uuid)
            ->with('lignes.taxe', 'etablissement.activite', 'agent', 'contribuable', 'webhooks', 'service')
            ->firstOrFail();

        return response()->json(['data' => (new PaiementResource($p))->resolve() + [
            'contribuable' => $p->contribuable ? ['id' => $p->contribuable->id, 'nom' => $p->contribuable->nom_complet, 'telephone' => $p->contribuable->telephone] : null,
            'service' => $p->service?->uuid,
            'position' => $p->lat ? ['lat' => $p->lat, 'lng' => $p->lng] : null,
            'synchronise_at' => $p->synchronise_at?->toIso8601String(),
            'annulation' => $p->donnees_operateur['annulation'] ?? null,
            'periodes_deja_payees' => $p->donnees_operateur['periodes_deja_payees'] ?? null,
            'webhooks' => $p->webhooks->map(fn (WebhookOperateur $w) => [
                'id' => $w->id, 'evenement' => $w->evenement, 'signature_valide' => $w->signature_valide,
                'traite' => $w->traite, 'erreur' => $w->erreur, 'recu_at' => $w->recu_at->toIso8601String(),
            ]),
            'historique' => JournalAudit::where('cible_type', 'Paiement')->where('cible_id', $p->id)->latest('id')->get(['action', 'apres', 'created_at']),
        ]]);
    }

    /**
     * POST /admin/paiements/{uuid}/annuler {motif, remboursement?}
     * Annule un paiement confirmé (erreur, double paiement) : les périodes redeviennent dues.
     * Un paiement en attente peut aussi être annulé (le contribuable a renoncé).
     */
    public function annuler(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate([
            'motif' => ['required', 'string', 'max:255'],
            'remboursement' => ['sometimes', 'boolean'],
        ], ['motif.required' => 'Indiquez le motif de l’annulation.']);

        $p = Paiement::where('commune_id', $this->communeId())->where('uuid', $uuid)->firstOrFail();

        DB::transaction(function () use ($p, $d, $request) {
            $p = Paiement::whereKey($p->id)->lockForUpdate()->firstOrFail();
            if (! in_array($p->statut, [StatutPaiement::Confirme, StatutPaiement::EnAttente], true)) {
                throw new ErreurMetier('Ce paiement ne peut plus être annulé.', 'annulation_impossible');
            }
            if ($p->cloture_caisse_id && $p->cloture?->statut_versement === 'verse' && $p->operateur === Operateur::Especes) {
                throw new ErreurMetier('Les espèces de ce reçu ont déjà été versées : régularisez par un versement.', 'deja_verse');
            }

            $avant = $p->statut->value;
            $nbPeriodes = PeriodePayee::whereIn('paiement_ligne_id', $p->lignes()->select('id'))->delete();
            $statut = ($d['remboursement'] ?? false) ? StatutPaiement::Rembourse : StatutPaiement::Annule;
            $p->update([
                'statut' => $statut,
                'donnees_operateur' => ($p->donnees_operateur ?? []) + ['annulation' => [
                    'motif' => $d['motif'],
                    'par' => $request->user()->identifiant,
                    'le' => now()->toIso8601String(),
                    'periodes_liberees' => $nbPeriodes,
                ]],
            ]);
            JournalAudit::noter('paiement.annulation', $p, ['statut' => $avant], ['statut' => $statut->value, 'motif' => $d['motif'], 'periodes_liberees' => $nbPeriodes]);

            if ($p->contribuable_id) {
                NotificationContribuable::create([
                    'contribuable_id' => $p->contribuable_id,
                    'type' => 'information',
                    'titre' => $statut === StatutPaiement::Rembourse ? 'Paiement remboursé' : 'Paiement annulé',
                    'message' => "Le paiement ".($p->numero_recu ?? '')." de ".number_format($p->total, 0, ',', ' ')." FCFA a été ".($statut === StatutPaiement::Rembourse ? 'remboursé' : 'annulé')." : {$d['motif']}",
                    'donnees' => ['paiement_uuid' => $p->uuid],
                ]);
            }
        });

        return $this->show($uuid);
    }

    /** GET /admin/webhooks?operateur=&traite=&signature_valide=&du=&au= — notifications reçues des opérateurs. */
    public function webhooks(Request $request): JsonResponse
    {
        [$du, $au] = $this->periode($request);
        $d = $request->validate([
            'operateur' => ['nullable', 'string'],
            'traite' => ['nullable', 'boolean'],
            'signature_valide' => ['nullable', 'boolean'],
        ]);
        $p = WebhookOperateur::query()
            ->when($d['operateur'] ?? null, fn ($q, $v) => $q->where('operateur', $v))
            ->when(isset($d['traite']), fn ($q) => $q->where('traite', (bool) $d['traite']))
            ->when(isset($d['signature_valide']), fn ($q) => $q->where('signature_valide', (bool) $d['signature_valide']))
            ->when($du, fn ($q) => $q->whereDate('recu_at', '>=', $du))
            ->when($au, fn ($q) => $q->whereDate('recu_at', '<=', $au))
            ->with('paiement:id,uuid,numero_recu,total,statut')
            ->latest('recu_at')
            ->paginate($this->parPage($request, 25));

        return $this->pagine($p, fn (WebhookOperateur $w) => [
            'id' => $w->id,
            'operateur' => $w->operateur,
            'reference' => $w->reference,
            'evenement' => $w->evenement,
            'signature_valide' => $w->signature_valide,
            'traite' => $w->traite,
            'erreur' => $w->erreur,
            'recu_at' => $w->recu_at->toIso8601String(),
            'paiement' => $w->paiement ? [
                'uuid' => $w->paiement->uuid, 'numero_recu' => $w->paiement->numero_recu,
                'total' => $w->paiement->total, 'statut' => $w->paiement->statut->value,
            ] : null,
            'payload' => $w->payload,
        ]);
    }

    /**
     * GET /admin/rapprochement?du=&au= — rapprochement mobile money : par opérateur et par jour,
     * paiements confirmés, montant, frais, références manquantes, notifications non traitées.
     */
    public function rapprochement(Request $request): JsonResponse
    {
        [$du, $au] = $this->periode($request);
        $du ??= now()->startOfMonth()->toDateString();
        $au ??= now()->toDateString();

        $paiements = Paiement::where('commune_id', $this->communeId())
            ->where('operateur', '!=', Operateur::Especes)
            ->whereDate('date_paiement', '>=', $du)->whereDate('date_paiement', '<=', $au)
            ->get(['operateur', 'statut', 'total', 'frais', 'reference_operateur', 'date_paiement']);

        $lignes = $paiements->groupBy(fn ($p) => $p->operateur->value.'|'.$p->date_paiement->toDateString())
            ->map(function ($g, $cle) {
                [$op, $jour] = explode('|', $cle);
                $c = $g->where('statut', StatutPaiement::Confirme);

                return [
                    'operateur' => $op,
                    'libelle' => Operateur::from($op)->libelle(),
                    'jour' => $jour,
                    'nb_confirmes' => $c->count(),
                    'montant' => (int) $c->sum('total'),
                    'frais' => (int) $c->sum('frais'),
                    'nb_echoues' => $g->where('statut', StatutPaiement::Echoue)->count(),
                    'nb_en_attente' => $g->where('statut', StatutPaiement::EnAttente)->count(),
                    'sans_reference' => $c->whereNull('reference_operateur')->count(),
                ];
            })->sortBy([['jour', 'desc'], ['operateur', 'asc']])->values();

        return response()->json([
            'du' => $du,
            'au' => $au,
            'data' => $lignes,
            'totaux' => $lignes->groupBy('operateur')->map(fn ($g, $op) => [
                'operateur' => $op,
                'libelle' => Operateur::from($op)->libelle(),
                'nb_confirmes' => $g->sum('nb_confirmes'),
                'montant' => $g->sum('montant'),
                'frais' => $g->sum('frais'),
                'nb_echoues' => $g->sum('nb_echoues'),
            ])->values(),
            'webhooks_non_traites' => WebhookOperateur::where('traite', false)
                ->whereDate('recu_at', '>=', $du)->whereDate('recu_at', '<=', $au)->count(),
            'doubles_paiements' => JournalAudit::where('action', 'paiement.double_paiement')
                ->whereDate('created_at', '>=', $du)->whereDate('created_at', '<=', $au)->count(),
            'montants_incoherents' => JournalAudit::where('action', 'paiement.montant_incoherent')
                ->whereDate('created_at', '>=', $du)->whereDate('created_at', '<=', $au)->count(),
        ]);
    }

    private function requete(Request $request): Builder
    {
        [$du, $au] = $this->periode($request);
        $d = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'statut' => ['nullable', Rule::enum(StatutPaiement::class)],
            'operateur' => ['nullable', Rule::enum(Operateur::class)],
            'canal' => ['nullable', Rule::enum(CanalPaiement::class)],
            'agent_id' => ['nullable', 'integer'],
            'quartier_id' => ['nullable', 'integer'],
            'etablissement_id' => ['nullable', 'integer'],
            'contribuable_id' => ['nullable', 'integer'],
        ]);

        return Paiement::where('commune_id', $this->communeId())
            ->when($d['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('numero_recu', 'like', "%$t%")
                ->orWhere('reference_operateur', 'like', "%$t%")->orWhere('telephone_payeur', 'like', "%$t%")
                ->orWhereHas('etablissement', fn ($e) => $e->where('code', 'like', "%$t%"))))
            ->when($d['statut'] ?? null, fn ($q, $v) => $q->where('statut', $v))
            ->when($d['operateur'] ?? null, fn ($q, $v) => $q->where('operateur', $v))
            ->when($d['canal'] ?? null, fn ($q, $v) => $q->where('canal', $v))
            ->when($d['agent_id'] ?? null, fn ($q, $v) => $q->where('agent_id', $v))
            ->when($d['etablissement_id'] ?? null, fn ($q, $v) => $q->where('etablissement_id', $v))
            ->when($d['contribuable_id'] ?? null, fn ($q, $v) => $q->where('contribuable_id', $v))
            ->when($d['quartier_id'] ?? null, fn ($q, $v) => $q->whereHas('etablissement', fn ($e) => $e->where('quartier_id', $v)))
            ->when($du, fn ($q) => $q->whereDate('date_paiement', '>=', $du))
            ->when($au, fn ($q) => $q->whereDate('date_paiement', '<=', $au));
    }

    /** Requête réutilisée par les exports. */
    public function requetePourExport(Request $request): Builder
    {
        return $this->requete($request);
    }
}
