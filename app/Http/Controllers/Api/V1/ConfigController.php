<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Activite;
use App\Models\CategorieEtablissement;
use App\Models\Marche;
use App\Models\Quartier;
use App\Models\Taxe;
use App\Services\Echeances\Periodes;
use App\Support\CommuneCourante;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/config — tout le paramétrage de la mairie, dans la même forme
 * que assets/config/mairie.json de l'application. Gère l'ETag (cache hors ligne).
 */
class ConfigController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $commune = CommuneCourante::get();

        $taxes = Taxe::where('commune_id', $commune->id)->where('actif', true)
            ->with('frequencesAutorisees')->orderBy('code')->get();
        $categories = CategorieEtablissement::where('commune_id', $commune->id)->where('actif', true)
            ->with('taxes')->orderBy('libelle')->get();

        $donnees = [
            'commune' => [
                'id' => $commune->id,
                'code' => $commune->code,
                'nom' => $commune->nom,
                'region' => $commune->region,
                'maire' => $commune->maire,
                'receveur' => $commune->receveur,
                'prefixeRecu' => $commune->prefixe_recu,
                'prefixeCode' => $commune->prefixe_code,
                'sourceContour' => $commune->source_contour,
                'contour' => $commune->contour,
                'parametres' => [
                    'tauxPenalite' => $commune->taux_penalite,
                    'delaiPenaliteJours' => $commune->delai_penalite_jours,
                    'fraisALaChargeDuContribuable' => $commune->frais_a_charge_contribuable,
                    'precisionGpsMaxRecensement' => $commune->precision_gps_max_recensement,
                    'precisionGpsMaxTrace' => $commune->precision_gps_max_trace,
                    'telephoneService' => $commune->telephone_service,
                    'codeUssd' => $commune->code_ussd,
                    'whatsapp' => $commune->whatsapp,
                    'inactiviteSessionMinutes' => config('taxe.session.inactivite_minutes'),
                ],
            ],
            'quartiers' => Quartier::where('commune_id', $commune->id)->orderBy('nom')->get()->map(fn (Quartier $q) => [
                'id' => $q->code,
                'nom' => $q->nom,
                'centre' => $q->centre(),
                'contour' => $q->contour,
            ]),
            'marches' => Marche::where('commune_id', $commune->id)->with('quartier')->orderBy('nom')->get()->map(fn (Marche $m) => [
                'id' => $m->code,
                'nom' => $m->nom,
                'quartierId' => $m->quartier->code,
                'position' => [$m->lat, $m->lng],
            ]),
            'taxes' => $taxes->map(fn (Taxe $t) => [
                'code' => $t->code,
                'libelle' => $t->libelle,
                'description' => $t->description,
                'baseLegale' => $t->base_legale,
                'tarifMensuel' => $t->tarif_mensuel,
                'frequences' => array_map(fn ($f) => $f->value, $t->frequences()),
                'tarifs' => Periodes::tarifs($t->tarif_mensuel, $t->frequences()),
                'icone' => $t->icone,
            ]),
            'categories' => $categories->map(fn (CategorieEtablissement $k) => [
                'id' => $k->code,
                'libelle' => $k->libelle,
                'icone' => $k->icone,
                'auMarche' => $k->au_marche,
                'taxes' => (object) $k->taxes->mapWithKeys(fn (Taxe $t) => [$t->code => $t->pivot->frequence_defaut])->all(),
            ]),
            'activites' => Activite::whereIn('categorie_id', $categories->pluck('id'))->where('actif', true)
                ->with('categorie')->orderBy('libelle')->get()
                ->map(fn (Activite $a) => ['id' => $a->code, 'libelle' => $a->libelle, 'categorieId' => $a->categorie->code]),
        ];

        $etag = '"'.md5(json_encode($donnees)).'"';
        if ($request->header('If-None-Match') === $etag) {
            return response()->json(null, 304)->setEtag(trim($etag, '"'));
        }

        return response()->json(['version' => trim($etag, '"')] + $donnees)->setEtag(trim($etag, '"'));
    }
}
