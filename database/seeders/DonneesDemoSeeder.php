<?php

namespace Database\Seeders;

use App\Enums\Frequence;
use App\Enums\Operateur;
use App\Models\Activite;
use App\Models\Agent;
use App\Models\Assujettissement;
use App\Models\ClotureCaisse;
use App\Models\Commune;
use App\Models\Contribuable;
use App\Models\Controle;
use App\Models\Etablissement;
use App\Models\Marche;
use App\Models\Paiement;
use App\Models\PeriodePayee;
use App\Models\ProjetCommunal;
use App\Models\Quartier;
use App\Models\Reclamation;
use App\Models\Sequence;
use App\Models\ServiceAgent;
use App\Models\Signalement;
use App\Services\Echeances\EcheanceService;
use App\Services\Echeances\Periodes;
use App\Support\Geo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Données de démonstration pour le site d'administration : établissements répartis dans les quartiers,
 * paiements sur 6 mois, tournées et tracés GPS des agents, contrôles, clôtures de caisse,
 * réclamations, signalements et projets communaux. À NE PAS lancer en production.
 *
 *   php artisan db:seed --class=DonneesDemoSeeder
 */
class DonneesDemoSeeder extends Seeder
{
    private const NB_ETABLISSEMENTS = 160;

    private const NOMS = ['Coulibaly', 'Ouattara', 'Koné', 'Soro', 'Silué', 'Yéo', 'Traoré', 'Diarrassouba', 'Tuo', 'Sékongo', 'Fofana', 'Camara', 'Touré', 'Bamba', 'Kouassi'];

    private const PRENOMS = ['Awa', 'Ibrahim', 'Mariam', 'Salif', 'Fatou', 'Adama', 'Aminata', 'Drissa', 'Kadi', 'Moussa', 'Nanga', 'Seydou', 'Rokia', 'Lassina', 'Djénéba'];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Données de démonstration interdites en production.');

            return;
        }
        mt_srand(2026);
        $commune = Commune::where('code', config('taxe.commune_code'))->firstOrFail();
        if (Etablissement::where('code', 'like', 'ETB-'.$commune->prefixe_code.'-9%')->exists()) {
            $this->command?->warn('Données de démonstration déjà présentes.');

            return;
        }

        DB::transaction(function () use ($commune) {
            $contribuables = $this->contribuables($commune);
            $etabs = $this->etablissements($commune, $contribuables);
            $this->paiements($commune, $etabs);
            $this->tournees($commune, $etabs);
            $this->relationUsager($commune, $etabs, $contribuables);
            $this->projets($commune);
        });

        $this->command?->info('Données de démonstration créées : '.self::NB_ETABLISSEMENTS.' établissements, paiements, tournées, réclamations.');
    }

    private function hasard(array $t): mixed
    {
        return $t[mt_rand(0, count($t) - 1)];
    }

    private function telephone(): string
    {
        return $this->hasard(['01', '05', '07']).str_pad((string) mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT);
    }

    private function contribuables(Commune $commune)
    {
        $liste = collect([Contribuable::firstWhere('telephone', '0707070707')])->filter();
        for ($i = 0; $i < 40; $i++) {
            $n = Sequence::suivante($commune->id, 'contribuable');
            $liste->push(Contribuable::create([
                'commune_id' => $commune->id,
                'code' => sprintf('CTB-%04d', $n),
                'nom' => $this->hasard(self::NOMS),
                'prenoms' => $this->hasard(self::PRENOMS),
                'telephone' => $this->telephone(),
                'telephone_verifie_at' => now(),
                'created_at' => now()->subDays(mt_rand(1, 200)),
            ]));
        }

        return $liste;
    }

    /** Point au hasard à l'intérieur du contour du quartier. */
    private function pointDans(Quartier $q): array
    {
        $c = $q->contour;
        $lats = array_column($c, 0);
        $lngs = array_column($c, 1);
        for ($i = 0; $i < 200; $i++) {
            $lat = min($lats) + (max($lats) - min($lats)) * mt_rand() / mt_getrandmax();
            $lng = min($lngs) + (max($lngs) - min($lngs)) * mt_rand() / mt_getrandmax();
            if (Geo::pointDansPolygone($lat, $lng, $c)) {
                return [$lat, $lng];
            }
        }

        return $q->centre();
    }

    private function etablissements(Commune $commune, $contribuables)
    {
        $quartiers = Quartier::where('commune_id', $commune->id)->get();
        $marches = Marche::where('commune_id', $commune->id)->get();
        $activites = Activite::with('categorie.taxes.frequencesAutorisees')->get();
        $agents = Agent::where('commune_id', $commune->id)->with('quartiers')->get();
        $etabs = collect();

        for ($i = 1; $i <= self::NB_ETABLISSEMENTS; $i++) {
            $activite = $activites->random();
            $auMarche = $activite->categorie->au_marche && $marches->isNotEmpty();
            $marche = $auMarche ? $marches->random() : null;
            $quartier = $marche ? $quartiers->firstWhere('id', $marche->quartier_id) : $quartiers->random();
            [$lat, $lng] = $marche
                ? [$marche->lat + (mt_rand(-40, 40) / 100000), $marche->lng + (mt_rand(-40, 40) / 100000)]
                : $this->pointDans($quartier);
            $declaration = $i % 23 === 0;
            $contribuable = mt_rand(0, 100) < 45 ? $contribuables->random() : null;
            $agent = $agents->first(fn ($a) => $a->quartiers->contains('id', $quartier->id)) ?? $agents->first();
            $recense = CarbonImmutable::now()->subDays(mt_rand(20, 220));

            $e = Etablissement::create([
                'commune_id' => $commune->id,
                'code' => sprintf('ETB-%s-%05d', $commune->prefixe_code, 90000 + $i),
                'activite_id' => $activite->id,
                'quartier_id' => $quartier->id,
                'marche_id' => $marche?->id,
                'emplacement' => $marche ? 'Allée '.mt_rand(1, 12).', place '.mt_rand(1, 60) : null,
                'lat' => round($lat, 7),
                'lng' => round($lng, 7),
                'precision_gps' => mt_rand(3, 15),
                'superficie' => mt_rand(2, 40),
                'contribuable_id' => $contribuable?->id,
                'proprietaire_nom' => $contribuable?->nom_complet ?? $this->hasard(self::PRENOMS).' '.$this->hasard(self::NOMS),
                'proprietaire_tel' => $contribuable?->telephone ?? $this->telephone(),
                'origine' => $declaration ? 'declaration_contribuable' : 'recensement_agent',
                'valide' => ! $declaration,
                'ferme' => ! $declaration && $i % 31 === 0,
                'ferme_depuis' => ! $declaration && $i % 31 === 0 ? now()->subDays(10)->toDateString() : null,
                'date_recensement' => $recense,
                'recense_par_agent_id' => $declaration ? null : $agent?->id,
                'created_at' => $recense,
            ]);

            foreach ($activite->categorie->taxes as $taxe) {
                $f = Frequence::from($taxe->pivot->frequence_defaut);
                // Taxes journalières : début récent (antériorité limitée).
                $debut = $f === Frequence::Journaliere ? CarbonImmutable::now()->subDays(mt_rand(10, 45)) : $recense;
                $e->assujettissements()->create([
                    'taxe_id' => $taxe->id,
                    'frequence' => $f,
                    'date_debut' => Periodes::courante($f, $debut)->debut->toDateString(),
                    'exonere' => $i % 41 === 0,
                    'motif_exoneration' => $i % 41 === 0 ? 'Personne en situation de handicap' : null,
                ]);
            }
            $etabs->push($e);
        }

        return $etabs;
    }

    private function paiements(Commune $commune, $etabs): void
    {
        $agents = Agent::where('commune_id', $commune->id)->get();
        $operateurs = [Operateur::Wave, Operateur::Wave, Operateur::OrangeMoney, Operateur::MtnMomo, Operateur::MoovMoney, Operateur::Especes, Operateur::Especes];

        foreach ($etabs->where('valide', true) as $e) {
            $profil = mt_rand(0, 100); // < 45 : à jour ; < 75 : à payer ; sinon en retard
            foreach (Assujettissement::with('taxe')->where('etablissement_id', $e->id)->get() as $a) {
                if ($a->exonere) {
                    continue;
                }
                $periodes = Periodes::entre($a->frequence, $a->date_debut, now());
                $n = count($periodes);
                $payees = match (true) {
                    $profil < 45 => $n,
                    $profil < 75 => max($n - 1, 0),
                    default => max($n - mt_rand(2, 4), 0),
                };
                $aPayer = array_slice($periodes, 0, $payees);
                $taille = $a->frequence === Frequence::Journaliere ? mt_rand(5, 12) : mt_rand(1, 3);
                foreach (array_chunk($aPayer, $taille) as $groupe) {
                    $op = $this->hasard($operateurs);
                    $agent = $op === Operateur::Especes || mt_rand(0, 1) ? $agents->random() : null;
                    $date = CarbonImmutable::instance(end($groupe)->debut)->setTime(mt_rand(7, 18), mt_rand(0, 59));
                    $date = $date->isFuture() ? now()->subMinutes(mt_rand(5, 300)) : $date;
                    $mp = Periodes::montant($a->taxe->tarif_mensuel, $a->frequence);
                    $montant = $mp * count($groupe);
                    $frais = $op === Operateur::Especes ? 0 : (int) round($montant * $op->tauxFrais());
                    $annee = (int) $date->year;

                    $p = Paiement::create([
                        'commune_id' => $commune->id,
                        'numero_recu' => sprintf('%s-%d-%06d', $commune->prefixe_recu, $annee, Sequence::suivante($commune->id, 'recu', $annee)),
                        'reference_operateur' => $op->prefixeReference().strtoupper(Str::random(10)),
                        'etablissement_id' => $e->id,
                        'contribuable_id' => $agent ? null : $e->contribuable_id,
                        'agent_id' => $agent?->id,
                        'operateur' => $op,
                        'canal' => $agent ? 'Agent' : 'Application',
                        'statut' => 'confirme',
                        'telephone_payeur' => $e->proprietaire_tel,
                        'montant_taxes' => $montant,
                        'frais' => $frais,
                        'total' => $montant + $frais,
                        'date_paiement' => $date,
                        'confirme_at' => $date,
                        'lat' => $agent ? $e->lat : null,
                        'lng' => $agent ? $e->lng : null,
                    ]);
                    $ligne = $p->lignes()->create([
                        'assujettissement_id' => $a->id,
                        'taxe_id' => $a->taxe_id,
                        'frequence' => $a->frequence,
                        'nb_periodes' => count($groupe),
                        'periodes' => array_map(fn ($x) => ['cle' => $x->cle, 'penalite' => 0], $groupe),
                        'montant_periode' => $mp,
                        'montant' => $montant,
                    ]);
                    foreach ($groupe as $per) {
                        PeriodePayee::create([
                            'assujettissement_id' => $a->id, 'paiement_ligne_id' => $ligne->id, 'cle_periode' => $per->cle,
                            'date_debut' => $per->debut, 'date_fin' => $per->fin, 'montant' => $mp,
                        ]);
                    }
                }
            }
        }

        // Quelques paiements en attente et échoués (rapprochement).
        foreach ($etabs->where('valide', true)->random(6) as $k => $e) {
            Paiement::create([
                'commune_id' => $commune->id, 'etablissement_id' => $e->id, 'contribuable_id' => $e->contribuable_id,
                'operateur' => $this->hasard([Operateur::Wave, Operateur::OrangeMoney, Operateur::MtnMomo]),
                'statut' => $k % 2 ? 'echoue' : 'en_attente', 'motif_echec' => $k % 2 ? 'Solde insuffisant' : null,
                'telephone_payeur' => $e->proprietaire_tel, 'montant_taxes' => 5000, 'frais' => 75, 'total' => 5075,
                'date_paiement' => now()->subMinutes(mt_rand(10, 2000)),
            ]);
        }
    }

    private function tournees(Commune $commune, $etabs): void
    {
        $agents = Agent::where('commune_id', $commune->id)->with('quartiers')->get();
        $echeances = app(EcheanceService::class);

        foreach ($agents as $n => $agent) {
            $secteur = $etabs->filter(fn ($e) => $agent->quartiers->contains('id', $e->quartier_id) && $e->valide)->values();
            if ($secteur->isEmpty()) {
                continue;
            }
            // 6 jours de tournée : les 5 derniers jours ouvrés terminés, aujourd'hui en cours pour le premier agent.
            for ($j = 5; $j >= 0; $j--) {
                $jour = CarbonImmutable::today()->subDays($j);
                $enCours = $j === 0 && $n === 0;
                if ($jour->isSunday() && ! $enCours) {
                    continue;
                }
                $debut = $jour->setTime(7, 30 + mt_rand(0, 20));
                $fin = $enCours ? null : $jour->setTime(16, mt_rand(0, 50));
                $visites = $secteur->random(min(8, $secteur->count()))->sortBy('lat')->values();

                $s = ServiceAgent::create([
                    'agent_id' => $agent->id, 'debut' => $debut, 'fin' => $fin,
                    'motif_fin' => $enCours ? null : 'arret', 'source' => 'GPS',
                ]);
                $t = $debut;
                $distance = 0;
                $prec = null;
                $points = [];
                foreach ($visites as $v) {
                    for ($k = 0; $k < 4; $k++) {
                        $t = $t->addMinutes(mt_rand(4, 9));
                        if ($enCours && $t->isFuture()) {
                            break 2;
                        }
                        $lat = $v->lat + mt_rand(-25, 25) / 100000;
                        $lng = $v->lng + mt_rand(-25, 25) / 100000;
                        if ($prec) {
                            $distance += Geo::distanceMetres($prec[0], $prec[1], $lat, $lng);
                        }
                        $prec = [$lat, $lng];
                        $points[] = [
                            'service_agent_id' => $s->id, 'lat' => $lat, 'lng' => $lng, 'precision_m' => mt_rand(3, 18),
                            'dans_commune' => $commune->contient($lat, $lng), 'enregistre_at' => $t->format('Y-m-d H:i:s.v'), 'created_at' => $t,
                        ];
                    }
                    $e = Etablissement::avecEcheances()->find($v->id);
                    $statut = $echeances->statut($e);
                    $constat = $statut->value === 'en_retard' && mt_rand(0, 2) === 0;
                    Controle::create([
                        'agent_id' => $agent->id, 'etablissement_id' => $v->id, 'service_agent_id' => $s->id,
                        'date_controle' => $t, 'resultat' => $statut->libelle(),
                        'type_constat' => $constat ? 'Non-paiement' : null,
                        'montant_du' => $echeances->montantDu($e),
                        'commentaire' => $constat ? 'Le commerçant demande un délai.' : null,
                        'mise_en_demeure' => $constat,
                        'echeance_demeure' => $constat ? $t->addDays(8)->toDateString() : null,
                        'lat' => $v->lat, 'lng' => $v->lng,
                    ]);
                }
                DB::table('points_trace')->insert($points);
                $dernier = end($points) ?: null;
                $s->update([
                    'distance_m' => round($distance, 1),
                    'nb_points' => count($points),
                    'nb_points_hors_commune' => collect($points)->where('dans_commune', false)->count(),
                    'dernier_lat' => $dernier['lat'] ?? null,
                    'dernier_lng' => $dernier['lng'] ?? null,
                    'dernier_point_at' => $dernier['created_at'] ?? null,
                ]);

                if (! $enCours && $j > 0) {
                    $p = Paiement::where('agent_id', $agent->id)->where('statut', 'confirme')->whereDate('date_paiement', $jour)->get();
                    $especes = (int) $p->where('operateur', Operateur::Especes)->sum('total');
                    $statutVersement = $j > 2 ? ($j === 4 && $n === 1 ? 'ecart' : 'verse') : 'a_verser';
                    ClotureCaisse::create([
                        'agent_id' => $agent->id, 'date_journee' => $jour->toDateString(), 'cloture_at' => $fin,
                        'total_especes' => $especes, 'total_mobile_money' => (int) $p->where('operateur', '!=', Operateur::Especes)->sum('total'),
                        'nb_recus' => $p->count(), 'statut_versement' => $statutVersement,
                        'montant_verse' => $statutVersement === 'a_verser' ? null : ($statutVersement === 'ecart' ? max($especes - 500, 0) : $especes),
                        'verse_at' => $statutVersement === 'a_verser' ? null : $fin->addHour(),
                        'observation' => $statutVersement === 'ecart' ? 'Billet de 500 manquant' : null,
                    ]);
                }
            }
        }
    }

    private function relationUsager(Commune $commune, $etabs, $contribuables): void
    {
        $types = Reclamation::TYPES;
        foreach (range(1, 9) as $i) {
            $c = $contribuables->random();
            $statut = $this->hasard(['En cours', 'En cours', 'Traitée', 'Rejetée']);
            $r = Reclamation::create([
                'numero' => sprintf('REC-%d-%05d', now()->year, Sequence::suivante($commune->id, 'reclamation', now()->year)),
                'contribuable_id' => $c->id,
                'etablissement_id' => $etabs->firstWhere('contribuable_id', $c->id)?->id,
                'type' => $this->hasard($types),
                'description' => $this->hasard([
                    'Le montant demandé ne correspond pas au tarif affiché à la mairie.',
                    'J’ai payé par Wave mais je n’ai pas reçu de reçu.',
                    'Mon magasin est fermé depuis deux semaines pour travaux.',
                    'La superficie indiquée est fausse.',
                ]),
                'statut' => $statut,
                'reponse' => $statut === 'En cours' ? null : 'Votre dossier a été examiné par le service des recettes.',
                'traite_at' => $statut === 'En cours' ? null : now()->subDays(mt_rand(0, 3)),
            ]);
            $r->forceFill(['created_at' => now()->subHours(mt_rand(2, 150))])->save();
        }

        $agents = Agent::where('commune_id', $commune->id)->get();
        foreach (range(1, 4) as $i) {
            $agent = $agents->random();
            Signalement::create([
                'reference' => 'SIG-'.strtoupper(Str::random(6)),
                'contribuable_id' => $i % 2 ? $contribuables->random()->id : null,
                'agent_id' => $i === 1 ? $agent->id : null,
                'matricule_saisi' => $i === 1 ? $agent->matricule : null,
                'type' => $this->hasard(Signalement::TYPES),
                'description' => 'Un collecteur a demandé un paiement en espèces sans remettre de reçu.',
                'statut' => $this->hasard(['Nouveau', 'En enquête', 'Clos']),
                'suite_donnee' => null,
            ]);
        }
    }

    private function projets(Commune $commune): void
    {
        $q = Quartier::where('commune_id', $commune->id)->get()->keyBy('code');
        $projets = [
            ['Réhabilitation du grand marché', 'commerce', 85000000, 0.45, 0.6, 'En cours'],
            ['Éclairage public solaire – Koko', 'koko', 32000000, 0.8, 0.4, 'En cours'],
            ['Construction de latrines publiques', 'soba', 12000000, 1.0, 0.75, 'Terminé'],
            ['Pavage de la voie de la gare routière', 'air-france', 54000000, 0.1, 0.3, 'Démarrage'],
        ];
        foreach ($projets as [$titre, $code, $budget, $avancement, $part, $statut]) {
            $quartier = $q[$code] ?? $q->first();
            [$lat, $lng] = $quartier->centre();
            ProjetCommunal::create([
                'commune_id' => $commune->id, 'quartier_id' => $quartier->id, 'titre' => $titre,
                'description' => 'Financé en partie par les taxes communales collectées.',
                'lat' => $lat, 'lng' => $lng, 'budget' => $budget, 'avancement' => $avancement, 'part_taxes' => $part,
                'statut' => $statut, 'date_debut' => now()->subMonths(4)->toDateString(), 'date_fin_prevue' => now()->addMonths(6)->toDateString(),
            ]);
        }
    }
}
