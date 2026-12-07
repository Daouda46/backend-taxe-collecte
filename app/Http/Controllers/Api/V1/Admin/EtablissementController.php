<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\Frequence;
use App\Enums\StatutEtablissement;
use App\Exceptions\ErreurMetier;
use App\Http\Resources\EtablissementResource;
use App\Http\Resources\PaiementResource;
use App\Models\Activite;
use App\Models\Assujettissement;
use App\Models\Etablissement;
use App\Models\JournalAudit;
use App\Models\Marche;
use App\Models\NotificationContribuable;
use App\Models\Quartier;
use App\Models\Sequence;
use App\Models\Taxe;
use App\Services\Admin\SituationCommune;
use App\Services\Echeances\EcheanceService;
use App\Services\Echeances\Periodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Établissements vus par le bureau : liste filtrable, fiche complète, création,
 * correction, validation / rejet des déclarations, fermeture, taxes et exonérations.
 */
class EtablissementController extends AdminController
{
    public function __construct(
        private readonly SituationCommune $situation,
        private readonly EcheanceService $echeances,
    ) {}

    /**
     * GET /admin/etablissements?q=&statut=&quartier_id=&marche_id=&categorie_id=&agent_id=&rattache=&origine=&tri=&page=&par_page=
     */
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'statut' => ['nullable', Rule::enum(StatutEtablissement::class)],
            'quartier_id' => ['nullable', 'integer'],
            'marche_id' => ['nullable', 'integer'],
            'categorie_id' => ['nullable', 'integer'],
            'agent_id' => ['nullable', 'integer'],
            'contribuable_id' => ['nullable', 'integer'],
            'rattache' => ['nullable', 'boolean'],
            'origine' => ['nullable', 'in:recensement_agent,declaration_contribuable,import'],
            'tri' => ['nullable', 'in:priorite,recent,code,montant'],
        ]);

        $q = $this->situation->requete($this->communeId())
            ->when($d['q'] ?? null, function ($q, $t) {
                $t = '%'.str_replace(['%', '_'], ['\%', '\_'], $t).'%';
                $q->where(fn ($w) => $w->where('code', 'like', $t)
                    ->orWhere('proprietaire_nom', 'like', $t)
                    ->orWhere('proprietaire_tel', 'like', $t)
                    ->orWhere('emplacement', 'like', $t)
                    ->orWhereHas('activite', fn ($a) => $a->where('libelle', 'like', $t)));
            })
            ->when($d['quartier_id'] ?? null, fn ($q, $v) => $q->where('quartier_id', $v))
            ->when($d['marche_id'] ?? null, fn ($q, $v) => $q->where('marche_id', $v))
            ->when($d['agent_id'] ?? null, fn ($q, $v) => $q->where('recense_par_agent_id', $v))
            ->when($d['contribuable_id'] ?? null, fn ($q, $v) => $q->where('contribuable_id', $v))
            ->when($d['origine'] ?? null, fn ($q, $v) => $q->where('origine', $v))
            ->when($d['categorie_id'] ?? null, fn ($q, $v) => $q->whereHas('activite', fn ($a) => $a->where('categorie_id', $v)))
            ->when(isset($d['rattache']), fn ($q) => $d['rattache'] ? $q->whereNotNull('contribuable_id') : $q->whereNull('contribuable_id'));

        $lignes = $this->situation->lignes($q);
        $compteurs = $this->situation->compteurs($lignes);
        $totalDu = $lignes->sum('du');

        if (isset($d['statut'])) {
            $lignes = $lignes->where('statut', StatutEtablissement::from($d['statut']));
        }
        $lignes = match ($d['tri'] ?? 'priorite') {
            'recent' => $lignes->sortByDesc(fn ($l) => $l['e']->date_recensement),
            'code' => $lignes->sortBy(fn ($l) => $l['e']->code),
            'montant' => $lignes->sortByDesc('du'),
            default => $lignes->sort(fn ($a, $b) => [$a['statut']->priorite(), -$a['du']] <=> [$b['statut']->priorite(), -$b['du']]),
        };

        return $this->pagine(
            $this->paginerCollection($lignes->values(), $request),
            fn ($l) => SituationCommune::resumeLeger($l),
            ['par_statut' => $compteurs, 'montant_total_du' => $totalDu],
        );
    }

    /** GET /admin/etablissements/en-validation — déclarations des contribuables à valider. */
    public function enValidation(Request $request): JsonResponse
    {
        $request->merge(['statut' => 'en_validation', 'tri' => 'recent']);

        return $this->index($request);
    }

    /** GET /admin/etablissements/{id} — fiche complète. */
    public function show(int $id): JsonResponse
    {
        $e = $this->situation->requete($this->communeId())->findOrFail($id);
        $e->load([
            'paiements' => fn ($q) => $q->latest('date_paiement')->limit(50)->with('lignes.taxe', 'agent'),
            'controles' => fn ($q) => $q->latest('date_controle')->limit(30)->with('agent:id,matricule,nom'),
            'reclamations' => fn ($q) => $q->latest()->limit(20),
        ]);

        return response()->json(['data' => (new EtablissementResource($e))->resolve() + [
            'origine' => $e->origine,
            'photo_facade' => $e->photo_facade,
            'motif_rejet' => $e->motif_rejet,
            'valide_at' => $e->valide_at?->toIso8601String(),
            'ferme_depuis' => $e->ferme_depuis?->toDateString(),
            'contribuable' => $e->contribuable ? [
                'id' => $e->contribuable->id, 'code' => $e->contribuable->code,
                'nom' => $e->contribuable->nom_complet, 'telephone' => $e->contribuable->telephone,
            ] : null,
            'recenseur' => $e->recenseur?->only(['id', 'matricule', 'nom']),
            'assujettissements' => $e->assujettissements->map(fn (Assujettissement $a) => [
                'id' => $a->id,
                'taxe' => ['id' => $a->taxe->id, 'code' => $a->taxe->code, 'libelle' => $a->taxe->libelle],
                'frequence' => $a->frequence->value,
                'frequences_autorisees' => array_map(fn ($f) => $f->value, $a->taxe->frequences()),
                'date_debut' => $a->date_debut->toDateString(),
                'exonere' => $a->exonere,
                'motif_exoneration' => $a->motif_exoneration,
                'actif' => $a->actif,
                'nb_periodes_payees' => $a->periodesPayees->count(),
            ]),
            'paiements' => PaiementResource::collection($e->paiements)->resolve(),
            'controles' => $e->controles->map(fn ($c) => [
                'id' => $c->id,
                'date' => $c->date_controle->toIso8601String(),
                'resultat' => $c->resultat,
                'type_constat' => $c->type_constat,
                'montant_du' => $c->montant_du,
                'commentaire' => $c->commentaire,
                'mise_en_demeure' => $c->mise_en_demeure,
                'echeance_demeure' => $c->echeance_demeure?->toDateString(),
                'agent' => $c->agent?->only(['matricule', 'nom']),
            ]),
            'reclamations' => $e->reclamations->map(fn ($r) => $r->only(['id', 'numero', 'type', 'statut', 'created_at'])),
        ]]);
    }

    /**
     * POST /admin/etablissements — saisie par le bureau (établissement validé d'office).
     * {activite_id, quartier_id, marche_id?, emplacement?, lat, lng, superficie?, proprietaire_nom, proprietaire_tel,
     *  contribuable_id?, taxes?: [{taxe_id, frequence}]}  (taxes absentes = taxes par défaut de la catégorie)
     */
    public function store(Request $request): JsonResponse
    {
        $d = $this->valider($request, true);
        $commune = $this->commune();

        $e = DB::transaction(function () use ($d, $commune, $request) {
            $activite = Activite::with('categorie.taxes.frequencesAutorisees')->findOrFail($d['activite_id']);
            $numero = Sequence::suivante($commune->id, 'plaque');

            $e = Etablissement::create([
                'commune_id' => $commune->id,
                'code' => sprintf('ETB-%s-%05d', $commune->prefixe_code, $numero),
                'activite_id' => $activite->id,
                'quartier_id' => $d['quartier_id'],
                'marche_id' => $d['marche_id'] ?? null,
                'emplacement' => $d['emplacement'] ?? null,
                'lat' => $d['lat'],
                'lng' => $d['lng'],
                'precision_gps' => $d['precision_gps'] ?? 5,
                'superficie' => $d['superficie'] ?? 4,
                'proprietaire_nom' => $d['proprietaire_nom'],
                'proprietaire_tel' => \App\Models\Contribuable::normaliserTelephone($d['proprietaire_tel']),
                'contribuable_id' => $d['contribuable_id'] ?? null,
                'origine' => 'import',
                'valide' => true,
                'valide_par_type' => 'administrateur',
                'valide_par_id' => $request->user()->id,
                'valide_at' => now(),
                'date_recensement' => now(),
            ]);

            $taxes = $d['taxes'] ?? $activite->categorie->taxes->map(fn (Taxe $t) => [
                'taxe_id' => $t->id, 'frequence' => $t->pivot->frequence_defaut,
            ])->all();
            foreach ($taxes as $t) {
                $this->creerAssujettissement($e, (int) $t['taxe_id'], Frequence::from($t['frequence']));
            }
            JournalAudit::noter('etablissement.creation', $e, null, $e->only(['code', 'activite_id', 'quartier_id']));

            return $e;
        });

        return $this->fiche($e->id, 201);
    }

    /** PATCH /admin/etablissements/{id} — correction des informations. */
    public function update(Request $request, int $id): JsonResponse
    {
        $e = Etablissement::where('commune_id', $this->communeId())->findOrFail($id);
        $d = $this->valider($request, false);
        if (isset($d['proprietaire_tel'])) {
            $d['proprietaire_tel'] = \App\Models\Contribuable::normaliserTelephone($d['proprietaire_tel']);
        }
        unset($d['taxes']);

        $avant = $e->only(array_keys($d));
        $e->update($d);
        JournalAudit::noter('etablissement.modification', $e, $avant, $e->only(array_keys($d)));

        return $this->fiche($e->id);
    }

    /** POST /admin/etablissements/{id}/valider */
    public function approuver(Request $request, int $id): JsonResponse
    {
        $e = Etablissement::where('commune_id', $this->communeId())->findOrFail($id);
        if ($e->valide) {
            throw new ErreurMetier('Cet établissement est déjà validé.', 'deja_valide');
        }

        DB::transaction(function () use ($e, $request) {
            $e->update([
                'valide' => true,
                'valide_par_type' => 'administrateur',
                'valide_par_id' => $request->user()->id,
                'valide_at' => now(),
                'motif_rejet' => null,
            ]);
            // Les taxes commencent à la période en cours au moment de la validation.
            foreach ($e->assujettissements as $a) {
                $debut = Periodes::courante($a->frequence, now())->debut;
                if ($a->periodesPayees()->doesntExist() && $a->date_debut->lt($debut)) {
                    $a->update(['date_debut' => $debut]);
                }
            }
            JournalAudit::noter('etablissement.validation', $e);
            $this->notifier($e, 'Établissement validé', "Votre établissement {$e->code} ({$e->nom}) a été validé par la mairie.", 'information');
        });

        return $this->fiche($e->id);
    }

    /** POST /admin/etablissements/{id}/rejeter {motif} */
    public function rejeter(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'max:255']], ['motif.required' => 'Indiquez le motif du rejet.']);
        $e = Etablissement::where('commune_id', $this->communeId())->findOrFail($id);
        if ($e->valide) {
            throw new ErreurMetier('Un établissement validé ne peut pas être rejeté.', 'deja_valide');
        }

        DB::transaction(function () use ($e, $d) {
            $e->update(['motif_rejet' => $d['motif']]);
            JournalAudit::noter('etablissement.rejet', $e, null, ['motif' => $d['motif']]);
            $this->notifier($e, 'Déclaration rejetée', "Votre déclaration {$e->code} a été rejetée : {$d['motif']}", 'information');
            $e->delete();
        });

        return response()->json(['message' => 'Déclaration rejetée.']);
    }

    /** PATCH /admin/etablissements/{id}/fermeture {ferme, depuis?} */
    public function fermeture(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['ferme' => ['required', 'boolean'], 'depuis' => ['nullable', 'date']]);
        $e = Etablissement::where('commune_id', $this->communeId())->findOrFail($id);
        $e->update(['ferme' => $d['ferme'], 'ferme_depuis' => $d['ferme'] ? ($d['depuis'] ?? now()->toDateString()) : null]);
        JournalAudit::noter($d['ferme'] ? 'etablissement.fermeture' : 'etablissement.reouverture', $e);

        return $this->fiche($e->id);
    }

    /** DELETE /admin/etablissements/{id} — suppression (sans paiement confirmé uniquement). */
    public function destroy(int $id): JsonResponse
    {
        $e = Etablissement::where('commune_id', $this->communeId())->findOrFail($id);
        if ($e->paiements()->where('statut', 'confirme')->exists()) {
            throw new ErreurMetier('Cet établissement a des paiements : fermez-le plutôt que de le supprimer.', 'suppression_impossible');
        }
        JournalAudit::noter('etablissement.suppression', $e, $e->only(['code', 'proprietaire_nom']));
        $e->delete();

        return response()->json(['message' => 'Établissement supprimé.']);
    }

    /** POST /admin/etablissements/{id}/taxes {taxe_id, frequence, date_debut?} — ajoute une taxe. */
    public function ajouterTaxe(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'taxe_id' => ['required', 'integer'],
            'frequence' => ['required', Rule::enum(Frequence::class)],
            'date_debut' => ['nullable', 'date'],
        ]);
        $e = Etablissement::where('commune_id', $this->communeId())->findOrFail($id);
        if ($e->assujettissements()->where('taxe_id', $d['taxe_id'])->exists()) {
            throw new ErreurMetier('Cette taxe est déjà appliquée à l’établissement.', 'taxe_deja_appliquee');
        }
        $a = $this->creerAssujettissement($e, (int) $d['taxe_id'], Frequence::from($d['frequence']), $d['date_debut'] ?? null);
        JournalAudit::noter('assujettissement.ajout', $a, null, $a->only(['taxe_id', 'frequence', 'date_debut']));

        return $this->fiche($e->id, 201);
    }

    /**
     * PATCH /admin/assujettissements/{id} {exonere?, motif_exoneration?, frequence?, date_debut?, actif?}
     * Exonération (motif obligatoire), correction de la fréquence ou de la date de début.
     */
    public function modifierAssujettissement(Request $request, int $id): JsonResponse
    {
        $a = Assujettissement::with('taxe.frequencesAutorisees', 'etablissement')
            ->whereHas('etablissement', fn ($q) => $q->where('commune_id', $this->communeId()))
            ->findOrFail($id);
        $d = $request->validate([
            'exonere' => ['sometimes', 'boolean'],
            'motif_exoneration' => ['required_if:exonere,true', 'nullable', 'string', 'max:255'],
            'frequence' => ['sometimes', Rule::enum(Frequence::class)],
            'date_debut' => ['sometimes', 'date'],
            'actif' => ['sometimes', 'boolean'],
        ], ['motif_exoneration.required_if' => 'Indiquez le motif de l’exonération.']);

        if (isset($d['frequence']) && ! $a->taxe->autorise(Frequence::from($d['frequence']))) {
            throw new ErreurMetier('Cette fréquence n’est pas autorisée pour cette taxe.', 'frequence_non_autorisee');
        }
        if (array_key_exists('exonere', $d) && ! $d['exonere']) {
            $d['motif_exoneration'] = null;
        }

        $avant = [
            'exonere' => $a->exonere, 'motif_exoneration' => $a->motif_exoneration,
            'frequence' => $a->frequence->value, 'date_debut' => $a->date_debut->toDateString(), 'actif' => $a->actif,
        ];
        if (isset($d['frequence'])) {
            $d['frequence_a_venir'] = null;
            $d['date_effet_changement'] = null;
        }
        $a->update($d);
        JournalAudit::noter(isset($d['exonere']) ? 'assujettissement.exoneration' : 'assujettissement.modification', $a, $avant, $d);

        return $this->fiche($a->etablissement_id);
    }

    // ------------------------------------------------------------------

    private function creerAssujettissement(Etablissement $e, int $taxeId, Frequence $f, ?string $debut = null): Assujettissement
    {
        $taxe = Taxe::with('frequencesAutorisees')->where('commune_id', $e->commune_id)->findOrFail($taxeId);
        if (! $taxe->autorise($f)) {
            throw new ErreurMetier("La fréquence « {$f->libelle()} » n’est pas autorisée pour la taxe {$taxe->code}.", 'frequence_non_autorisee');
        }

        return $e->assujettissements()->create([
            'taxe_id' => $taxe->id,
            'frequence' => $f,
            'date_debut' => $debut ?? Periodes::courante($f, now())->debut->toDateString(),
        ]);
    }

    private function valider(Request $request, bool $creation): array
    {
        $req = $creation ? 'required' : 'sometimes';
        $communeId = $this->communeId();
        $d = $request->validate([
            'activite_id' => [$req, 'integer', Rule::exists('activites', 'id')],
            'quartier_id' => [$req, 'integer', Rule::exists('quartiers', 'id')->where('commune_id', $communeId)],
            'marche_id' => ['nullable', 'integer', Rule::exists('marches', 'id')->where('commune_id', $communeId)],
            'emplacement' => ['nullable', 'string', 'max:255'],
            'lat' => [$req, 'numeric', 'between:-90,90'],
            'lng' => [$req, 'numeric', 'between:-180,180'],
            'precision_gps' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'superficie' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'proprietaire_nom' => [$req, 'string', 'max:150'],
            'proprietaire_tel' => [$req, 'string', 'max:20'],
            'contribuable_id' => ['nullable', 'integer', Rule::exists('contribuables', 'id')],
            'taxes' => ['sometimes', 'array'],
            'taxes.*.taxe_id' => ['required', 'integer'],
            'taxes.*.frequence' => ['required', Rule::enum(Frequence::class)],
        ], [
            'activite_id.required' => 'Choisissez l’activité.',
            'quartier_id.required' => 'Choisissez le quartier.',
            'lat.required' => 'Placez l’établissement sur la carte.',
            'proprietaire_nom.required' => 'Saisissez le nom du propriétaire.',
            'proprietaire_tel.required' => 'Saisissez le téléphone du propriétaire.',
        ]);

        if (isset($d['lat'], $d['lng']) && ! $this->commune()->contient((float) $d['lat'], (float) $d['lng'])) {
            throw new ErreurMetier('La position est en dehors du territoire de la commune.', 'hors_commune');
        }
        if (! empty($d['marche_id']) && isset($d['quartier_id'])) {
            $m = Marche::find($d['marche_id']);
            if ($m && $m->quartier_id !== (int) $d['quartier_id']) {
                throw new ErreurMetier('Ce marché n’appartient pas au quartier choisi.', 'marche_incoherent');
            }
        }

        return $d;
    }

    private function notifier(Etablissement $e, string $titre, string $message, string $type): void
    {
        if ($e->contribuable_id) {
            NotificationContribuable::create([
                'contribuable_id' => $e->contribuable_id,
                'type' => $type,
                'titre' => $titre,
                'message' => $message,
                'donnees' => ['etablissement_id' => $e->id],
            ]);
        }
    }

    private function fiche(int $id, int $statut = 200): JsonResponse
    {
        return $this->show($id)->setStatusCode($statut);
    }
}
