<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\ErreurMetier;
use App\Models\Agent;
use App\Models\Controle;
use App\Models\JournalAudit;
use App\Models\NotificationContribuable;
use App\Models\Reclamation;
use App\Models\Signalement;
use App\Models\SmsEnvoye;
use App\Services\Sms\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Contrôles terrain, réclamations, signalements, journal d'audit et journal des SMS. */
class SuiviController extends AdminController
{
    // ------------------------------------------------------------------
    // Contrôles et constats
    // ------------------------------------------------------------------

    /** GET /admin/controles?agent_id=&type_constat=&mise_en_demeure=&du=&au=&q= */
    public function controles(Request $request): JsonResponse
    {
        [$du, $au] = $this->periode($request);
        $d = $request->validate([
            'agent_id' => ['nullable', 'integer'],
            'type_constat' => ['nullable', Rule::in(Controle::TYPES_CONSTAT)],
            'mise_en_demeure' => ['nullable', 'boolean'],
            'constat' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $q = Controle::whereHas('agent', fn ($a) => $a->where('commune_id', $this->communeId()))
            ->when($d['agent_id'] ?? null, fn ($q, $v) => $q->where('agent_id', $v))
            ->when($d['type_constat'] ?? null, fn ($q, $v) => $q->where('type_constat', $v))
            ->when(isset($d['mise_en_demeure']), fn ($q) => $q->where('mise_en_demeure', (bool) $d['mise_en_demeure']))
            ->when(isset($d['constat']), fn ($q) => $d['constat'] ? $q->whereNotNull('type_constat') : $q->whereNull('type_constat'))
            ->when($d['q'] ?? null, fn ($q, $t) => $q->whereHas('etablissement', fn ($e) => $e->where('code', 'like', "%$t%")))
            ->when($du, fn ($q) => $q->whereDate('date_controle', '>=', $du))
            ->when($au, fn ($q) => $q->whereDate('date_controle', '<=', $au));

        $meta = [
            'nb_constats' => (clone $q)->whereNotNull('type_constat')->count(),
            'nb_mises_en_demeure' => (clone $q)->where('mise_en_demeure', true)->count(),
            'montant_du_constate' => (int) (clone $q)->sum('montant_du'),
        ];
        $p = $q->with('agent:id,matricule,nom', 'etablissement.activite', 'etablissement.quartier')->latest('date_controle')->paginate($this->parPage($request, 25));

        return $this->pagine($p, fn (Controle $c) => [
            'id' => $c->id,
            'uuid' => $c->uuid,
            'date' => $c->date_controle->toIso8601String(),
            'agent' => $c->agent?->only(['id', 'matricule', 'nom']),
            'etablissement' => [
                'id' => $c->etablissement->id, 'code' => $c->etablissement->code, 'nom' => $c->etablissement->nom,
                'quartier' => $c->etablissement->quartier?->nom,
            ],
            'resultat' => $c->resultat,
            'type_constat' => $c->type_constat,
            'montant_du' => $c->montant_du,
            'commentaire' => $c->commentaire,
            'photo' => $c->photo,
            'mise_en_demeure' => $c->mise_en_demeure,
            'echeance_demeure' => $c->echeance_demeure?->toDateString(),
            'position' => $c->lat ? ['lat' => $c->lat, 'lng' => $c->lng] : null,
            'service' => $c->service_agent_id,
        ], $meta + ['types_constat' => Controle::TYPES_CONSTAT]);
    }

    // ------------------------------------------------------------------
    // Réclamations
    // ------------------------------------------------------------------

    /** GET /admin/reclamations?statut=&type=&q= */
    public function reclamations(Request $request): JsonResponse
    {
        $d = $request->validate([
            'statut' => ['nullable', Rule::in(Reclamation::STATUTS)],
            'type' => ['nullable', Rule::in(Reclamation::TYPES)],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $base = Reclamation::whereHas('contribuable', fn ($c) => $c->where('commune_id', $this->communeId()));
        $parStatut = (clone $base)->selectRaw('statut, count(*) as nb')->groupBy('statut')->pluck('nb', 'statut');

        $p = $base
            ->when($d['statut'] ?? null, fn ($q, $v) => $q->where('statut', $v))
            ->when($d['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($d['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('numero', 'like', "%$t%")
                ->orWhereHas('contribuable', fn ($c) => $c->where('nom', 'like', "%$t%")->orWhere('telephone', 'like', "%$t%"))))
            ->with('contribuable', 'etablissement.activite', 'paiement', 'traitePar')
            ->orderByRaw("case when statut = 'En cours' then 0 else 1 end")
            ->latest()
            ->paginate($this->parPage($request));

        return $this->pagine($p, fn (Reclamation $r) => $this->reclamation($r), [
            'par_statut' => collect(Reclamation::STATUTS)->mapWithKeys(fn ($s) => [$s => (int) ($parStatut[$s] ?? 0)]),
            'types' => Reclamation::TYPES,
        ]);
    }

    /** PATCH /admin/reclamations/{id} {statut, reponse} — notifie le contribuable. */
    public function traiterReclamation(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'statut' => ['required', Rule::in(Reclamation::STATUTS)],
            'reponse' => ['required_unless:statut,En cours', 'nullable', 'string', 'max:2000'],
        ], ['reponse.required_unless' => 'Rédigez la réponse au contribuable.']);

        $r = Reclamation::whereHas('contribuable', fn ($c) => $c->where('commune_id', $this->communeId()))->findOrFail($id);
        $avant = $r->only(['statut', 'reponse']);
        $r->update($d + ['traite_par_admin_id' => $request->user()->id, 'traite_at' => now()]);
        JournalAudit::noter('reclamation.traitement', $r, $avant, $d);

        if ($d['statut'] !== 'En cours' || ! empty($d['reponse'])) {
            NotificationContribuable::create([
                'contribuable_id' => $r->contribuable_id,
                'type' => 'reclamation',
                'titre' => "Réclamation {$r->numero} : {$d['statut']}",
                'message' => $d['reponse'] ?? 'Votre réclamation est en cours de traitement.',
                'donnees' => ['reclamation_id' => $r->id],
            ]);
        }

        return response()->json(['data' => $this->reclamation($r->load('contribuable', 'etablissement.activite', 'paiement', 'traitePar'))]);
    }

    private function reclamation(Reclamation $r): array
    {
        $delai = $r->created_at->diffInHours($r->traite_at ?? now());

        return [
            'id' => $r->id,
            'numero' => $r->numero,
            'type' => $r->type,
            'description' => $r->description,
            'piece_jointe' => $r->piece_jointe,
            'statut' => $r->statut,
            'reponse' => $r->reponse,
            'contribuable' => $r->contribuable ? ['id' => $r->contribuable->id, 'nom' => $r->contribuable->nom_complet, 'telephone' => $r->contribuable->telephone] : null,
            'etablissement' => $r->etablissement ? ['id' => $r->etablissement->id, 'code' => $r->etablissement->code, 'nom' => $r->etablissement->nom] : null,
            'paiement' => $r->paiement ? ['uuid' => $r->paiement->uuid, 'numero_recu' => $r->paiement->numero_recu, 'total' => $r->paiement->total] : null,
            'traite_par' => $r->traitePar?->nom,
            'traite_at' => $r->traite_at?->toIso8601String(),
            'created_at' => $r->created_at->toIso8601String(),
            // Délai cible : 72 h.
            'delai_heures' => (int) $delai,
            'hors_delai' => $r->statut === 'En cours' && $delai > 72,
        ];
    }

    // ------------------------------------------------------------------
    // Signalements
    // ------------------------------------------------------------------

    /** GET /admin/signalements?statut=&type=&agent_id= */
    public function signalements(Request $request): JsonResponse
    {
        $d = $request->validate([
            'statut' => ['nullable', 'in:Nouveau,En enquête,Clos'],
            'type' => ['nullable', Rule::in(Signalement::TYPES)],
            'agent_id' => ['nullable', 'integer'],
        ]);
        $parStatut = Signalement::selectRaw('statut, count(*) as nb')->groupBy('statut')->pluck('nb', 'statut');
        $p = Signalement::query()
            ->when($d['statut'] ?? null, fn ($q, $v) => $q->where('statut', $v))
            ->when($d['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($d['agent_id'] ?? null, fn ($q, $v) => $q->where('agent_id', $v))
            ->with('contribuable', 'agent', 'traitePar')
            ->orderByRaw("case when statut = 'Nouveau' then 0 when statut = 'En enquête' then 1 else 2 end")
            ->latest()
            ->paginate($this->parPage($request));

        return $this->pagine($p, fn (Signalement $s) => $this->signalement($s), [
            'par_statut' => collect(['Nouveau', 'En enquête', 'Clos'])->mapWithKeys(fn ($s) => [$s => (int) ($parStatut[$s] ?? 0)]),
            'types' => Signalement::TYPES,
        ]);
    }

    /** PATCH /admin/signalements/{id} {statut, suite_donnee?, agent_id?} */
    public function traiterSignalement(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'statut' => ['required', 'in:Nouveau,En enquête,Clos'],
            'suite_donnee' => ['required_if:statut,Clos', 'nullable', 'string', 'max:2000'],
            'agent_id' => ['nullable', 'integer', Rule::exists('agents', 'id')->where('commune_id', $this->communeId())],
        ], ['suite_donnee.required_if' => 'Indiquez la suite donnée avant de clore.']);
        $s = Signalement::findOrFail($id);
        $avant = $s->only(['statut', 'suite_donnee', 'agent_id']);
        $s->update($d + ['traite_par_admin_id' => $request->user()->id]);
        JournalAudit::noter('signalement.traitement', $s, $avant, $d);

        return response()->json(['data' => $this->signalement($s->load('contribuable', 'agent', 'traitePar'))]);
    }

    private function signalement(Signalement $s): array
    {
        return [
            'id' => $s->id,
            'reference' => $s->reference,
            'type' => $s->type,
            'description' => $s->description,
            'statut' => $s->statut,
            'suite_donnee' => $s->suite_donnee,
            'anonyme' => $s->contribuable_id === null,
            'contribuable' => $s->contribuable ? ['id' => $s->contribuable->id, 'nom' => $s->contribuable->nom_complet, 'telephone' => $s->contribuable->telephone] : null,
            'agent' => $s->agent?->only(['id', 'matricule', 'nom']),
            'matricule_saisi' => $s->matricule_saisi,
            'traite_par' => $s->traitePar?->nom,
            'created_at' => $s->created_at->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------------
    // Journaux
    // ------------------------------------------------------------------

    /** GET /admin/audit?action=&acteur_type=&cible_type=&du=&au= */
    public function audit(Request $request): JsonResponse
    {
        [$du, $au] = $this->periode($request);
        $d = $request->validate([
            'action' => ['nullable', 'string', 'max:80'],
            'acteur_type' => ['nullable', 'string', 'max:30'],
            'cible_type' => ['nullable', 'string', 'max:60'],
        ]);
        $p = JournalAudit::query()
            ->when($d['action'] ?? null, fn ($q, $v) => $q->where('action', 'like', "$v%"))
            ->when($d['acteur_type'] ?? null, fn ($q, $v) => $q->where('acteur_type', $v))
            ->when($d['cible_type'] ?? null, fn ($q, $v) => $q->where('cible_type', $v))
            ->when($du, fn ($q) => $q->whereDate('created_at', '>=', $du))
            ->when($au, fn ($q) => $q->whereDate('created_at', '<=', $au))
            ->latest('id')
            ->paginate($this->parPage($request, 30));

        $noms = $this->nomsActeurs(collect($p->items()));

        return $this->pagine($p, fn (JournalAudit $j) => [
            'id' => $j->id,
            'action' => $j->action,
            'acteur_type' => $j->acteur_type,
            'acteur' => $noms[$j->acteur_type.':'.$j->acteur_id] ?? ($j->acteur_type === 'systeme' ? 'Système' : null),
            'cible_type' => $j->cible_type,
            'cible_id' => $j->cible_id,
            'avant' => $j->avant,
            'apres' => $j->apres,
            'ip' => $j->ip,
            'created_at' => $j->created_at?->toIso8601String(),
        ], [
            'actions' => JournalAudit::select('action')->distinct()->orderBy('action')->pluck('action'),
        ]);
    }

    /** GET /admin/sms?statut=&q= — SMS envoyés (codes, reçus, rappels, diffusions). */
    public function sms(Request $request): JsonResponse
    {
        $d = $request->validate(['statut' => ['nullable', 'in:en_file,envoye,echoue'], 'q' => ['nullable', 'string', 'max:30'], 'objet' => ['nullable', 'string', 'max:40']]);
        $p = SmsEnvoye::query()
            ->when($d['statut'] ?? null, fn ($q, $v) => $q->where('statut', $v))
            ->when($d['objet'] ?? null, fn ($q, $v) => $q->where('objet', $v))
            ->when($d['q'] ?? null, fn ($q, $v) => $q->where('telephone', 'like', "%$v%"))
            ->latest('id')
            ->paginate($this->parPage($request, 30));

        return $this->pagine($p, fn (SmsEnvoye $s) => [
            'id' => $s->id,
            'telephone' => $s->telephone,
            'objet' => $s->objet,
            // Les codes de connexion ne sont jamais réaffichés.
            'message' => in_array($s->objet, ['connexion', 'inscription', 'changement_telephone', 'otp'], true)
                ? preg_replace('/\d{4,6}/', '••••', $s->message) : $s->message,
            'statut' => $s->statut,
            'erreur' => $s->erreur,
            'created_at' => $s->created_at?->toIso8601String(),
        ], ['objets' => SmsEnvoye::select('objet')->distinct()->pluck('objet')]);
    }

    /** @return array<string,string> "type:id" => nom */
    private function nomsActeurs($lignes): array
    {
        $res = [];
        foreach (['administrateur' => \App\Models\Administrateur::class, 'agent' => Agent::class, 'contribuable' => \App\Models\Contribuable::class] as $type => $classe) {
            $ids = $lignes->where('acteur_type', $type)->pluck('acteur_id')->filter()->unique();
            if ($ids->isEmpty()) {
                continue;
            }
            foreach ($classe::withTrashed()->whereIn('id', $ids)->get() as $m) {
                $res["$type:{$m->id}"] = $m->nom_complet ?? $m->nom;
            }
        }

        return $res;
    }
}
