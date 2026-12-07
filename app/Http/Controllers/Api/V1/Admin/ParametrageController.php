<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\Frequence;
use App\Exceptions\ErreurMetier;
use App\Models\Activite;
use App\Models\CategorieEtablissement;
use App\Models\JournalAudit;
use App\Models\Marche;
use App\Models\Quartier;
use App\Models\Taxe;
use App\Services\Echeances\Periodes;
use Database\Seeders\MairieSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Paramétrage de la mairie : commune (paramètres et contour), quartiers, marchés, taxes,
 * catégories d'établissement, activités, import du fichier mairie.json.
 */
class ParametrageController extends AdminController
{
    /** GET /admin/referentiels — tous les référentiels avec leurs identifiants (y compris inactifs). */
    public function referentiels(): JsonResponse
    {
        $c = $this->commune();

        return response()->json([
            'commune' => $this->commune_($c),
            'quartiers' => Quartier::where('commune_id', $c->id)->withCount(['etablissements', 'marches'])->orderBy('nom')->get()
                ->map(fn (Quartier $q) => [
                    'id' => $q->id, 'code' => $q->code, 'nom' => $q->nom, 'contour' => $q->contour,
                    'centre' => $q->centre(), 'centre_lat' => $q->centre_lat, 'centre_lng' => $q->centre_lng,
                    'source' => $q->source,
                    'nb_etablissements' => $q->etablissements_count, 'nb_marches' => $q->marches_count,
                ]),
            'marches' => Marche::where('commune_id', $c->id)->with('quartier')->withCount('etablissements')->orderBy('nom')->get()
                ->map(fn (Marche $m) => [
                    'id' => $m->id, 'code' => $m->code, 'nom' => $m->nom, 'quartier_id' => $m->quartier_id,
                    'quartier' => $m->quartier?->nom, 'lat' => $m->lat, 'lng' => $m->lng, 'nb_etablissements' => $m->etablissements_count,
                ]),
            'taxes' => Taxe::where('commune_id', $c->id)->with('frequencesAutorisees')->withCount('assujettissements')->orderBy('code')->get()
                ->map(fn (Taxe $t) => $this->taxe($t)),
            'categories' => CategorieEtablissement::where('commune_id', $c->id)->with('taxes')->withCount('activites')->orderBy('libelle')->get()
                ->map(fn (CategorieEtablissement $k) => $this->categorie($k)),
            'activites' => Activite::whereHas('categorie', fn ($q) => $q->where('commune_id', $c->id))->with('categorie')->withCount('etablissements')->orderBy('libelle')->get()
                ->map(fn (Activite $a) => [
                    'id' => $a->id, 'code' => $a->code, 'libelle' => $a->libelle, 'categorie_id' => $a->categorie_id,
                    'categorie' => $a->categorie?->libelle, 'actif' => $a->actif, 'nb_etablissements' => $a->etablissements_count,
                ]),
            'frequences' => collect(Frequence::cases())->map(fn (Frequence $f) => ['valeur' => $f->value, 'libelle' => $f->libelle(), 'avantage' => $f->avantage()]),
        ]);
    }

    // ------------------------------------------------------------------
    // Commune
    // ------------------------------------------------------------------

    /** PATCH /admin/commune */
    public function modifierCommune(Request $request): JsonResponse
    {
        $c = $this->commune();
        $d = $request->validate([
            'nom' => ['sometimes', 'string', 'max:120'],
            'region' => ['sometimes', 'string', 'max:120'],
            'maire' => ['sometimes', 'string', 'max:150'],
            'receveur' => ['sometimes', 'string', 'max:150'],
            'taux_penalite' => ['sometimes', 'numeric', 'between:0,1'],
            'delai_penalite_jours' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'frais_a_charge_contribuable' => ['sometimes', 'boolean'],
            'precision_gps_max_recensement' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'precision_gps_max_trace' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'telephone_service' => ['nullable', 'string', 'max:30'],
            'code_ussd' => ['nullable', 'string', 'max:30'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
            'contour' => ['sometimes', 'array', 'min:3'],
            'contour.*' => ['array', 'size:2'],
            'contour.*.*' => ['numeric'],
            'source_contour' => ['nullable', 'string', 'max:255'],
        ]);
        $avant = $c->only(array_diff(array_keys($d), ['contour']));
        $c->update($d);
        JournalAudit::noter('parametrage.commune', $c, $avant, collect($d)->except('contour')->all() + (isset($d['contour']) ? ['contour' => count($d['contour']).' points'] : []));

        return response()->json(['data' => $this->commune_($c->fresh())]);
    }

    // ------------------------------------------------------------------
    // Quartiers
    // ------------------------------------------------------------------

    public function creerQuartier(Request $request): JsonResponse
    {
        $q = Quartier::create($this->validerQuartier($request, null) + ['commune_id' => $this->communeId()]);
        JournalAudit::noter('parametrage.quartier.creation', $q, null, $q->only(['code', 'nom']));

        return response()->json(['data' => $q], 201);
    }

    public function modifierQuartier(Request $request, int $id): JsonResponse
    {
        $q = Quartier::where('commune_id', $this->communeId())->findOrFail($id);
        $d = $this->validerQuartier($request, $q);
        $q->update($d);
        JournalAudit::noter('parametrage.quartier.modification', $q, null, collect($d)->except('contour')->all());

        return response()->json(['data' => $q]);
    }

    public function supprimerQuartier(int $id): JsonResponse
    {
        $q = Quartier::where('commune_id', $this->communeId())->findOrFail($id);
        if ($q->etablissements()->withTrashed()->exists() || $q->marches()->exists()) {
            throw new ErreurMetier('Ce quartier contient des établissements ou des marchés : il ne peut pas être supprimé.', 'suppression_impossible');
        }
        JournalAudit::noter('parametrage.quartier.suppression', $q, $q->only(['code', 'nom']));
        $q->delete();

        return response()->json(['message' => 'Quartier supprimé.']);
    }

    private function validerQuartier(Request $request, ?Quartier $q): array
    {
        $req = $q ? 'sometimes' : 'required';
        $d = $request->validate([
            'code' => [$req, 'string', 'max:60', 'regex:/^[a-z0-9-]+$/', Rule::unique('quartiers', 'code')->where('commune_id', $this->communeId())->ignore($q?->id)],
            'nom' => [$req, 'string', 'max:120'],
            'contour' => [$req, 'array', 'min:3'],
            'contour.*' => ['array', 'size:2'],
            'contour.*.*' => ['numeric'],
            'centre_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'centre_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'source' => ['nullable', 'string', 'max:255'],
        ], ['code.regex' => 'Code en minuscules, chiffres et tirets (ex. petit-paris).', 'contour.required' => 'Dessinez le contour du quartier sur la carte.']);

        return $d;
    }

    // ------------------------------------------------------------------
    // Marchés
    // ------------------------------------------------------------------

    public function creerMarche(Request $request): JsonResponse
    {
        $m = Marche::create($this->validerMarche($request, null) + ['commune_id' => $this->communeId()]);
        JournalAudit::noter('parametrage.marche.creation', $m, null, $m->only(['code', 'nom']));

        return response()->json(['data' => $m], 201);
    }

    public function modifierMarche(Request $request, int $id): JsonResponse
    {
        $m = Marche::where('commune_id', $this->communeId())->findOrFail($id);
        $d = $this->validerMarche($request, $m);
        $m->update($d);
        JournalAudit::noter('parametrage.marche.modification', $m, null, $d);

        return response()->json(['data' => $m]);
    }

    public function supprimerMarche(int $id): JsonResponse
    {
        $m = Marche::where('commune_id', $this->communeId())->findOrFail($id);
        if ($m->etablissements()->exists()) {
            throw new ErreurMetier('Des établissements sont rattachés à ce marché.', 'suppression_impossible');
        }
        JournalAudit::noter('parametrage.marche.suppression', $m, $m->only(['code', 'nom']));
        $m->delete();

        return response()->json(['message' => 'Marché supprimé.']);
    }

    private function validerMarche(Request $request, ?Marche $m): array
    {
        $req = $m ? 'sometimes' : 'required';
        $d = $request->validate([
            'code' => [$req, 'string', 'max:60', 'regex:/^[a-z0-9-]+$/', Rule::unique('marches', 'code')->where('commune_id', $this->communeId())->ignore($m?->id)],
            'nom' => [$req, 'string', 'max:150'],
            'quartier_id' => [$req, 'integer', Rule::exists('quartiers', 'id')->where('commune_id', $this->communeId())],
            'lat' => [$req, 'numeric', 'between:-90,90'],
            'lng' => [$req, 'numeric', 'between:-180,180'],
        ], ['code.regex' => 'Code en minuscules, chiffres et tirets.', 'lat.required' => 'Placez le marché sur la carte.']);
        if (isset($d['lat'], $d['lng']) && ! $this->commune()->contient((float) $d['lat'], (float) $d['lng'])) {
            throw new ErreurMetier('Le marché doit être situé dans la commune.', 'hors_commune');
        }

        return $d;
    }

    // ------------------------------------------------------------------
    // Taxes
    // ------------------------------------------------------------------

    public function creerTaxe(Request $request): JsonResponse
    {
        $d = $this->validerTaxe($request, null);
        $t = DB::transaction(function () use ($d) {
            $t = Taxe::create(collect($d)->except('frequences')->all() + ['commune_id' => $this->communeId()]);
            foreach ($d['frequences'] as $f) {
                $t->frequencesAutorisees()->create(['frequence' => $f]);
            }
            JournalAudit::noter('parametrage.taxe.creation', $t, null, $d);

            return $t;
        });

        return response()->json(['data' => $this->taxe($t->load('frequencesAutorisees')->loadCount('assujettissements'))], 201);
    }

    public function modifierTaxe(Request $request, int $id): JsonResponse
    {
        $t = Taxe::where('commune_id', $this->communeId())->with('frequencesAutorisees')->findOrFail($id);
        $d = $this->validerTaxe($request, $t);

        DB::transaction(function () use ($t, $d) {
            $avant = $t->only(['libelle', 'tarif_mensuel', 'actif']) + ['frequences' => array_map(fn ($f) => $f->value, $t->frequences())];
            $t->update(collect($d)->except('frequences')->all());
            if (isset($d['frequences'])) {
                $utilisees = $t->assujettissements()->distinct()->pluck('frequence')->map(fn ($f) => $f instanceof Frequence ? $f->value : $f)->all();
                $retirees = array_diff($utilisees, $d['frequences']);
                if ($retirees) {
                    throw new ErreurMetier('Fréquence(s) encore utilisée(s) par des établissements : '.implode(', ', $retirees).'.', 'frequence_utilisee');
                }
                $t->frequencesAutorisees()->delete();
                foreach ($d['frequences'] as $f) {
                    $t->frequencesAutorisees()->create(['frequence' => $f]);
                }
            }
            // Le changement de tarif est une action sensible : toujours journalisé.
            JournalAudit::noter(isset($d['tarif_mensuel']) && $d['tarif_mensuel'] !== $avant['tarif_mensuel'] ? 'parametrage.taxe.tarif' : 'parametrage.taxe.modification', $t, $avant, $d);
        });

        return response()->json(['data' => $this->taxe($t->fresh()->load('frequencesAutorisees')->loadCount('assujettissements'))]);
    }

    public function supprimerTaxe(int $id): JsonResponse
    {
        $t = Taxe::where('commune_id', $this->communeId())->findOrFail($id);
        if ($t->assujettissements()->exists()) {
            throw new ErreurMetier('Cette taxe est appliquée à des établissements : désactivez-la plutôt.', 'suppression_impossible');
        }
        JournalAudit::noter('parametrage.taxe.suppression', $t, $t->only(['code', 'libelle', 'tarif_mensuel']));
        $t->delete();

        return response()->json(['message' => 'Taxe supprimée.']);
    }

    private function validerTaxe(Request $request, ?Taxe $t): array
    {
        $req = $t ? 'sometimes' : 'required';

        return $request->validate([
            'code' => [$req, 'string', 'max:20', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('taxes', 'code')->where('commune_id', $this->communeId())->ignore($t?->id)],
            'libelle' => [$req, 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'base_legale' => ['nullable', 'string', 'max:255'],
            'tarif_mensuel' => [$req, 'integer', 'min:0', 'max:100000000'],
            'icone' => ['nullable', 'string', 'max:60'],
            'actif' => ['sometimes', 'boolean'],
            'frequences' => [$req, 'array', 'min:1'],
            'frequences.*' => [Rule::enum(Frequence::class)],
        ], ['code.regex' => 'Code en majuscules (ex. TFPCA).', 'frequences.required' => 'Choisissez au moins une fréquence.']);
    }

    private function taxe(Taxe $t): array
    {
        $f = $t->frequences();

        return [
            'id' => $t->id, 'code' => $t->code, 'libelle' => $t->libelle, 'description' => $t->description,
            'base_legale' => $t->base_legale, 'tarif_mensuel' => $t->tarif_mensuel, 'icone' => $t->icone, 'actif' => $t->actif,
            'frequences' => array_map(fn ($x) => $x->value, $f),
            'tarifs' => Periodes::tarifs($t->tarif_mensuel, $f),
            'nb_assujettis' => $t->assujettissements_count ?? null,
        ];
    }

    // ------------------------------------------------------------------
    // Catégories et activités
    // ------------------------------------------------------------------

    public function creerCategorie(Request $request): JsonResponse
    {
        $d = $this->validerCategorie($request, null);
        $k = DB::transaction(function () use ($d) {
            $k = CategorieEtablissement::create(collect($d)->except('taxes')->all() + ['commune_id' => $this->communeId()]);
            $this->syncTaxes($k, $d['taxes'] ?? []);
            JournalAudit::noter('parametrage.categorie.creation', $k, null, $d);

            return $k;
        });

        return response()->json(['data' => $this->categorie($k->load('taxes')->loadCount('activites'))], 201);
    }

    public function modifierCategorie(Request $request, int $id): JsonResponse
    {
        $k = CategorieEtablissement::where('commune_id', $this->communeId())->findOrFail($id);
        $d = $this->validerCategorie($request, $k);
        DB::transaction(function () use ($k, $d) {
            $k->update(collect($d)->except('taxes')->all());
            if (array_key_exists('taxes', $d)) {
                $this->syncTaxes($k, $d['taxes'] ?? []);
            }
            JournalAudit::noter('parametrage.categorie.modification', $k, null, $d);
        });

        return response()->json(['data' => $this->categorie($k->fresh()->load('taxes')->loadCount('activites'))]);
    }

    public function supprimerCategorie(int $id): JsonResponse
    {
        $k = CategorieEtablissement::where('commune_id', $this->communeId())->findOrFail($id);
        if ($k->activites()->exists()) {
            throw new ErreurMetier('Cette catégorie contient des activités : désactivez-la plutôt.', 'suppression_impossible');
        }
        JournalAudit::noter('parametrage.categorie.suppression', $k, $k->only(['code', 'libelle']));
        $k->delete();

        return response()->json(['message' => 'Catégorie supprimée.']);
    }

    private function syncTaxes(CategorieEtablissement $k, array $taxes): void
    {
        $sync = [];
        foreach ($taxes as $t) {
            $taxe = Taxe::with('frequencesAutorisees')->where('commune_id', $this->communeId())->findOrFail($t['taxe_id']);
            if (! $taxe->autorise(Frequence::from($t['frequence_defaut']))) {
                throw new ErreurMetier("Fréquence non autorisée pour la taxe {$taxe->code}.", 'frequence_non_autorisee');
            }
            $sync[$taxe->id] = ['frequence_defaut' => $t['frequence_defaut']];
        }
        $k->taxes()->sync($sync);
    }

    private function validerCategorie(Request $request, ?CategorieEtablissement $k): array
    {
        $req = $k ? 'sometimes' : 'required';

        return $request->validate([
            'code' => [$req, 'string', 'max:60', 'regex:/^[a-z0-9-]+$/', Rule::unique('categories_etablissement', 'code')->where('commune_id', $this->communeId())->ignore($k?->id)],
            'libelle' => [$req, 'string', 'max:120'],
            'icone' => ['nullable', 'string', 'max:60'],
            'au_marche' => ['sometimes', 'boolean'],
            'actif' => ['sometimes', 'boolean'],
            'taxes' => ['sometimes', 'nullable', 'array'],
            'taxes.*.taxe_id' => ['required', 'integer'],
            'taxes.*.frequence_defaut' => ['required', Rule::enum(Frequence::class)],
        ], ['code.regex' => 'Code en minuscules, chiffres et tirets.']);
    }

    private function categorie(CategorieEtablissement $k): array
    {
        return [
            'id' => $k->id, 'code' => $k->code, 'libelle' => $k->libelle, 'icone' => $k->icone,
            'au_marche' => $k->au_marche, 'actif' => $k->actif,
            'taxes' => $k->taxes->map(fn (Taxe $t) => ['taxe_id' => $t->id, 'code' => $t->code, 'libelle' => $t->libelle, 'frequence_defaut' => $t->pivot->frequence_defaut])->values(),
            'nb_activites' => $k->activites_count ?? null,
        ];
    }

    public function creerActivite(Request $request): JsonResponse
    {
        $a = Activite::create($this->validerActivite($request, null));
        JournalAudit::noter('parametrage.activite.creation', $a, null, $a->only(['code', 'libelle']));

        return response()->json(['data' => $a], 201);
    }

    public function modifierActivite(Request $request, int $id): JsonResponse
    {
        $a = Activite::whereHas('categorie', fn ($q) => $q->where('commune_id', $this->communeId()))->findOrFail($id);
        $d = $this->validerActivite($request, $a);
        $a->update($d);
        JournalAudit::noter('parametrage.activite.modification', $a, null, $d);

        return response()->json(['data' => $a]);
    }

    public function supprimerActivite(int $id): JsonResponse
    {
        $a = Activite::whereHas('categorie', fn ($q) => $q->where('commune_id', $this->communeId()))->findOrFail($id);
        if ($a->etablissements()->withTrashed()->exists()) {
            throw new ErreurMetier('Des établissements exercent cette activité : désactivez-la plutôt.', 'suppression_impossible');
        }
        JournalAudit::noter('parametrage.activite.suppression', $a, $a->only(['code', 'libelle']));
        $a->delete();

        return response()->json(['message' => 'Activité supprimée.']);
    }

    private function validerActivite(Request $request, ?Activite $a): array
    {
        $req = $a ? 'sometimes' : 'required';

        return $request->validate([
            'code' => [$req, 'string', 'max:120', 'regex:/^[a-z0-9.-]+$/', Rule::unique('activites', 'code')->ignore($a?->id)],
            'libelle' => [$req, 'string', 'max:150'],
            'categorie_id' => [$req, 'integer', Rule::exists('categories_etablissement', 'id')->where('commune_id', $this->communeId())],
            'actif' => ['sometimes', 'boolean'],
        ], ['code.regex' => 'Code en minuscules (ex. boutique.cosmetiques).']);
    }

    // ------------------------------------------------------------------
    // Import mairie.json
    // ------------------------------------------------------------------

    /** POST /admin/config/import (fichier mairie.json) — met à jour les référentiels (clé = code), ne supprime rien. */
    public function importer(Request $request): JsonResponse
    {
        $request->validate(['fichier' => ['required', 'file', 'max:5120']], ['fichier.required' => 'Choisissez le fichier mairie.json.']);
        $contenu = json_decode((string) file_get_contents($request->file('fichier')->getRealPath()), true);
        foreach (['commune', 'quartiers', 'marches', 'taxes', 'categories', 'activites'] as $cle) {
            if (! is_array($contenu[$cle] ?? null)) {
                throw new ErreurMetier("Fichier invalide : la rubrique « $cle » est absente.", 'fichier_invalide');
            }
        }
        if (strtoupper($contenu['commune']['prefixeCode'] ?? '') !== $this->commune()->code) {
            throw new ErreurMetier('Ce fichier concerne une autre commune.', 'fichier_invalide');
        }

        $chemin = tempnam(sys_get_temp_dir(), 'mairie');
        file_put_contents($chemin, json_encode($contenu));
        try {
            (new MairieSeeder)->depuis($chemin)->run();
        } finally {
            @unlink($chemin);
        }
        JournalAudit::noter('parametrage.import', $this->commune(), null, [
            'quartiers' => count($contenu['quartiers']), 'marches' => count($contenu['marches']),
            'taxes' => count($contenu['taxes']), 'categories' => count($contenu['categories']), 'activites' => count($contenu['activites']),
        ]);

        return response()->json(['message' => 'Paramétrage importé.']);
    }

    private function commune_($c): array
    {
        return [
            'id' => $c->id, 'code' => $c->code, 'nom' => $c->nom, 'region' => $c->region, 'maire' => $c->maire,
            'receveur' => $c->receveur, 'prefixe_recu' => $c->prefixe_recu, 'prefixe_code' => $c->prefixe_code,
            'contour' => $c->contour, 'source_contour' => $c->source_contour,
            'taux_penalite' => $c->taux_penalite, 'delai_penalite_jours' => $c->delai_penalite_jours,
            'frais_a_charge_contribuable' => $c->frais_a_charge_contribuable,
            'precision_gps_max_recensement' => $c->precision_gps_max_recensement,
            'precision_gps_max_trace' => $c->precision_gps_max_trace,
            'telephone_service' => $c->telephone_service, 'code_ussd' => $c->code_ussd, 'whatsapp' => $c->whatsapp,
        ];
    }
}
