<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Models\Contribuable;
use App\Models\JournalAudit;
use App\Models\NotificationContribuable;
use App\Models\ProjetCommunal;
use App\Services\Sms\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Projets communaux (transparence) et diffusion de notifications aux contribuables. */
class CommunicationController extends AdminController
{
    public const STATUTS_PROJET = ['Démarrage', 'En cours', 'Terminé', 'Suspendu'];

    // ------------------------------------------------------------------
    // Projets communaux
    // ------------------------------------------------------------------

    /** GET /admin/projets */
    public function projets(): JsonResponse
    {
        return response()->json([
            'data' => ProjetCommunal::where('commune_id', $this->communeId())->with('quartier')->latest()->get()->map(fn ($p) => $this->projet($p)),
            'statuts' => self::STATUTS_PROJET,
        ]);
    }

    /** POST /admin/projets */
    public function creerProjet(Request $request): JsonResponse
    {
        $p = ProjetCommunal::create($this->validerProjet($request, true) + ['commune_id' => $this->communeId()]);
        JournalAudit::noter('projet.creation', $p, null, $p->only(['titre', 'budget']));

        return response()->json(['data' => $this->projet($p->load('quartier'))], 201);
    }

    /** PATCH /admin/projets/{id} */
    public function modifierProjet(Request $request, int $id): JsonResponse
    {
        $p = ProjetCommunal::where('commune_id', $this->communeId())->findOrFail($id);
        $d = $this->validerProjet($request, false);
        $avant = $p->only(array_keys($d));
        $p->update($d);
        JournalAudit::noter('projet.modification', $p, $avant, $d);

        return response()->json(['data' => $this->projet($p->load('quartier'))]);
    }

    /** DELETE /admin/projets/{id} */
    public function supprimerProjet(int $id): JsonResponse
    {
        $p = ProjetCommunal::where('commune_id', $this->communeId())->findOrFail($id);
        JournalAudit::noter('projet.suppression', $p, $p->only(['titre', 'budget']));
        $p->delete();

        return response()->json(['message' => 'Projet supprimé.']);
    }

    private function validerProjet(Request $request, bool $creation): array
    {
        $req = $creation ? 'required' : 'sometimes';
        $d = $request->validate([
            'titre' => [$req, 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'quartier_id' => ['nullable', 'integer', Rule::exists('quartiers', 'id')->where('commune_id', $this->communeId())],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'budget' => ['sometimes', 'integer', 'min:0'],
            'avancement' => ['sometimes', 'numeric', 'between:0,1'],
            'part_taxes' => ['sometimes', 'numeric', 'between:0,1'],
            'statut' => ['sometimes', Rule::in(self::STATUTS_PROJET)],
            'icone' => ['nullable', 'string', 'max:60'],
            'date_debut' => ['nullable', 'date'],
            'date_fin_prevue' => ['nullable', 'date'],
            'publie' => ['sometimes', 'boolean'],
        ], ['titre.required' => 'Saisissez le titre du projet.']);

        if (isset($d['lat'], $d['lng']) && ! $this->commune()->contient((float) $d['lat'], (float) $d['lng'])) {
            throw new \App\Exceptions\ErreurMetier('Le projet doit être situé dans la commune.', 'hors_commune');
        }

        return $d;
    }

    private function projet(ProjetCommunal $p): array
    {
        return [
            'id' => $p->id,
            'titre' => $p->titre,
            'description' => $p->description,
            'quartier' => $p->quartier ? ['id' => $p->quartier->id, 'nom' => $p->quartier->nom] : null,
            'quartier_id' => $p->quartier_id,
            'lat' => $p->lat,
            'lng' => $p->lng,
            'budget' => $p->budget,
            'avancement' => $p->avancement,
            'part_taxes' => $p->part_taxes,
            'statut' => $p->statut,
            'icone' => $p->icone,
            'date_debut' => $p->date_debut?->toDateString(),
            'date_fin_prevue' => $p->date_fin_prevue?->toDateString(),
            'publie' => $p->publie,
        ];
    }

    // ------------------------------------------------------------------
    // Notifications de masse
    // ------------------------------------------------------------------

    /** GET /admin/notifications — historique des diffusions. */
    public function notifications(Request $request): JsonResponse
    {
        $p = JournalAudit::where('action', 'notification.diffusion')->latest('id')->paginate($this->parPage($request));

        return $this->pagine($p, fn (JournalAudit $j) => ['id' => $j->id, 'created_at' => $j->created_at?->toIso8601String()] + ($j->apres ?? []));
    }

    /**
     * POST /admin/notifications {cible: tous|quartier|retardataires|contribuable, quartier_id?, contribuable_id?,
     *   titre, message, sms?: bool, type?}
     */
    public function diffuser(Request $request, SmsService $sms, \App\Services\Admin\SituationCommune $situation): JsonResponse
    {
        $d = $request->validate([
            'cible' => ['required', 'in:tous,quartier,retardataires,contribuable'],
            'quartier_id' => ['required_if:cible,quartier', 'nullable', 'integer', Rule::exists('quartiers', 'id')->where('commune_id', $this->communeId())],
            'contribuable_id' => ['required_if:cible,contribuable', 'nullable', 'integer'],
            'titre' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:1000'],
            'sms' => ['sometimes', 'boolean'],
            'type' => ['nullable', 'in:information,echeance,retard,projet'],
        ], ['titre.required' => 'Saisissez un titre.', 'message.required' => 'Saisissez le message.']);

        $communeId = $this->communeId();
        $destinataires = match ($d['cible']) {
            'tous' => Contribuable::where('commune_id', $communeId)->where('actif', true)->get(),
            'quartier' => Contribuable::where('commune_id', $communeId)->where('actif', true)
                ->whereHas('etablissements', fn ($q) => $q->where('quartier_id', $d['quartier_id']))->get(),
            'contribuable' => Contribuable::where('commune_id', $communeId)->whereKey($d['contribuable_id'])->get(),
            'retardataires' => Contribuable::whereIn('id', $situation->lignes($situation->requete($communeId)->whereNotNull('contribuable_id'))
                ->filter(fn ($l) => $l['statut']->value === 'en_retard')->map(fn ($l) => $l['e']->contribuable_id)->unique())->where('actif', true)->get(),
        };

        $nbSms = 0;
        DB::transaction(function () use ($destinataires, $d, $sms, &$nbSms) {
            foreach ($destinataires as $c) {
                NotificationContribuable::create([
                    'contribuable_id' => $c->id,
                    'type' => $d['type'] ?? 'information',
                    'titre' => $d['titre'],
                    'message' => $d['message'],
                    'envoye_sms_at' => ($d['sms'] ?? false) && $c->notif_sms ? now() : null,
                ]);
                if (($d['sms'] ?? false) && $c->notif_sms) {
                    $sms->envoyer($c->telephone, 'diffusion', mb_substr("{$d['titre']} : {$d['message']}", 0, 480));
                    $nbSms++;
                }
            }
        });

        $resume = [
            'cible' => $d['cible'],
            'quartier_id' => $d['quartier_id'] ?? null,
            'titre' => $d['titre'],
            'message' => $d['message'],
            'nb_destinataires' => $destinataires->count(),
            'nb_sms' => $nbSms,
            'par' => $request->user()->nom,
        ];
        JournalAudit::noter('notification.diffusion', null, null, $resume);

        return response()->json(['message' => "Notification envoyée à {$destinataires->count()} contribuable(s).", 'data' => $resume], 201);
    }
}
