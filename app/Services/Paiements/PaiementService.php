<?php

namespace App\Services\Paiements;

use App\Enums\CanalPaiement;
use App\Enums\Operateur;
use App\Enums\StatutPaiement;
use App\Exceptions\ErreurMetier;
use App\Models\Agent;
use App\Models\ClotureCaisse;
use App\Models\Etablissement;
use App\Models\JournalAudit;
use App\Models\NotificationContribuable;
use App\Models\Paiement;
use App\Models\PeriodePayee;
use App\Models\Sequence;
use App\Services\Echeances\EcheanceService;
use App\Services\Echeances\Periodes;
use App\Services\Sms\SmsService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Paiements : initiation, confirmation (webhook opérateur ou espèces), échec, expiration.
 *
 * Règles :
 *  - le montant est toujours recalculé par le serveur (devis) ;
 *  - un paiement porte un uuid envoyé par le téléphone : renvoyer la même demande ne crée pas de doublon ;
 *  - les périodes réglées sont figées à l'initiation et enregistrées seulement à la confirmation ;
 *  - une période ne peut être payée qu'une fois (contrainte unique en base) ;
 *  - le numéro de reçu (KRG-2026-004821) est attribué à la confirmation ;
 *  - mobile money : chaque opérateur a son connecteur (Passerelles) ; une confirmation n'est acceptée
 *    que si elle est authentifiée (signature, jeton) ou relue auprès de l'opérateur, et si le montant concorde.
 */
class PaiementService
{
    public function __construct(
        private readonly EcheanceService $echeances,
        private readonly Passerelles $passerelles,
        private readonly SmsService $sms,
    ) {}

    /**
     * @param  array<string,int>|null  $selection  code de taxe => nombre de périodes (null = tout ce qui est dû)
     * @return array{paiement: Paiement, instructions: ?string, lien_paiement: ?string, existant: bool}
     */
    public function initier(
        Etablissement $e,
        ?array $selection,
        Operateur $operateur,
        CanalPaiement $canal,
        string $telephonePayeur,
        ?Agent $agent = null,
        ?string $uuid = null,
        ?CarbonInterface $date = null,
        ?float $lat = null,
        ?float $lng = null,
    ): array {
        if ($uuid && ($existant = Paiement::where('uuid', $uuid)->first())) {
            if ($existant->etablissement_id !== $e->id) {
                throw new ErreurMetier('Identifiant de paiement déjà utilisé.', 'uuid_deja_utilise', 409);
            }

            return ['paiement' => $existant->load('lignes.taxe'), 'instructions' => null, 'lien_paiement' => null, 'existant' => true];
        }

        if (! $e->valide) {
            throw new ErreurMetier('Cet établissement est en attente de validation par la mairie.', 'etablissement_en_validation');
        }
        if ($e->ferme) {
            throw new ErreurMetier('Cet établissement est déclaré fermé.', 'etablissement_ferme');
        }

        $devis = $this->echeances->devis($e, $selection ?? $this->echeances->selectionParDefaut($e), $operateur);
        if ($devis->vide()) {
            throw new ErreurMetier('Sélectionnez au moins une période à payer.', 'devis_vide');
        }

        if ($operateur === Operateur::Especes) {
            $this->verifierEspeces($agent, $devis->total());
        }

        $paiement = DB::transaction(function () use ($e, $devis, $operateur, $canal, $telephonePayeur, $agent, $uuid, $date, $lat, $lng) {
            $p = Paiement::create([
                'uuid' => $uuid ?? (string) Str::uuid(),
                'commune_id' => $e->commune_id,
                'etablissement_id' => $e->id,
                'contribuable_id' => $e->contribuable_id,
                'agent_id' => $agent?->id,
                'service_agent_id' => $agent?->serviceEnCours()?->id,
                'operateur' => $operateur,
                'canal' => $canal,
                'statut' => StatutPaiement::EnAttente,
                'telephone_payeur' => $telephonePayeur,
                'montant_taxes' => $devis->sousTotal(),
                'penalites' => $devis->penalites(),
                'frais' => $devis->frais,
                'total' => $devis->total(),
                'date_paiement' => $date ?? now(),
                'synchronise' => $date === null || $date->greaterThan(now()->subMinutes(5)),
                'synchronise_at' => now(),
                'lat' => $lat,
                'lng' => $lng,
            ]);

            foreach ($devis->lignes as $l) {
                $p->lignes()->create([
                    'assujettissement_id' => $l->assujettissement->id,
                    'taxe_id' => $l->assujettissement->taxe_id,
                    'frequence' => $l->frequence,
                    'nb_periodes' => $l->nbPeriodes(),
                    'periodes' => array_map(fn ($per) => [
                        'cle' => $per->cle,
                        'penalite' => $l->penaliteParPeriode[$per->cle] ?? 0,
                    ], $l->periodes),
                    'montant_periode' => $l->montantPeriode,
                    'montant' => $l->montant,
                    'penalite' => $l->penalite,
                ]);
            }

            return $p;
        });

        // Espèces : l'agent a l'argent en main, confirmation immédiate.
        if ($operateur === Operateur::Especes) {
            $paiement = $this->confirmer($paiement, 'ESP'.strtoupper(Str::random(10)));

            return ['paiement' => $paiement, 'instructions' => $operateur->consigne(), 'lien_paiement' => null, 'existant' => false];
        }

        try {
            $reponse = $this->passerelles->pour($operateur)->demanderPaiement($paiement);
        } catch (ErreurOperateur $ex) {
            report($ex);
            $this->echouer($paiement, "{$operateur->libelle()} n’a pas pu prendre en charge la demande.", ['erreur' => $ex->getMessage()] + $ex->details);

            throw new ErreurMetier(
                "{$operateur->libelle()} ne répond pas pour le moment. Réessayez dans quelques minutes ou choisissez un autre moyen de paiement.",
                'operateur_indisponible', 502, ['paiement_uuid' => $paiement->uuid],
            );
        }
        $paiement->update([
            'reference_operateur' => $reponse['reference_operateur'] ?? null,
            'donnees_operateur' => ['demande' => $reponse['donnees'] ?? []],
        ]);

        return [
            'paiement' => $paiement->load('lignes.taxe'),
            'instructions' => $reponse['instructions'] ?? $operateur->consigne(),
            'lien_paiement' => $reponse['lien_paiement'] ?? null,
            'existant' => false,
        ];
    }

    /** Confirmation (webhook « succès » ou espèces). Sans effet si déjà confirmé. */
    public function confirmer(Paiement $paiement, ?string $referenceOperateur = null, array $donnees = []): Paiement
    {
        [$paiement, $nouveau] = DB::transaction(function () use ($paiement, $referenceOperateur, $donnees) {
            /** @var Paiement $p */
            $p = Paiement::whereKey($paiement->id)->lockForUpdate()->firstOrFail();
            if ($p->statut === StatutPaiement::Confirme) {
                return [$p, false];
            }
            if (! in_array($p->statut, [StatutPaiement::EnAttente, StatutPaiement::Echoue], true)) {
                throw new ErreurMetier('Ce paiement ne peut plus être confirmé.', 'paiement_non_confirmable');
            }

            $dejaPayees = [];
            foreach ($p->lignes()->get() as $ligne) {
                foreach ($ligne->periodes ?? [] as $per) {
                    $existe = PeriodePayee::where('assujettissement_id', $ligne->assujettissement_id)
                        ->where('cle_periode', $per['cle'])->lockForUpdate()->exists();
                    if ($existe) {
                        $dejaPayees[] = $per['cle'];

                        continue;
                    }
                    $bornes = Periodes::depuisCle($per['cle']);
                    PeriodePayee::create([
                        'assujettissement_id' => $ligne->assujettissement_id,
                        'paiement_ligne_id' => $ligne->id,
                        'cle_periode' => $per['cle'],
                        'date_debut' => $bornes->debut,
                        'date_fin' => $bornes->fin,
                        'montant' => $ligne->montant_periode,
                        'penalite' => $per['penalite'] ?? 0,
                    ]);
                }
            }

            $annee = (int) $p->date_paiement->year;
            $commune = $p->commune;
            $numero = Sequence::suivante($commune->id, 'recu', $annee);

            $p->update([
                'statut' => StatutPaiement::Confirme,
                'numero_recu' => sprintf('%s-%d-%06d', $commune->prefixe_recu, $annee, $numero),
                'reference_operateur' => $referenceOperateur ?? $p->reference_operateur,
                'confirme_at' => now(),
                'motif_echec' => null,
                'donnees_operateur' => array_filter(($p->donnees_operateur ?? []) + [
                    'confirmation' => $donnees ?: null,
                    'periodes_deja_payees' => $dejaPayees ?: null,
                ]),
            ]);

            if ($dejaPayees) {
                // Double paiement (deux paiements simultanés) : à rembourser par le bureau.
                JournalAudit::noter('paiement.double_paiement', $p, null, ['periodes' => $dejaPayees]);
            }

            return [$p, true];
        });

        if ($nouveau) {
            $this->informer($paiement);
        }

        return $paiement->load('lignes.taxe', 'etablissement.activite');
    }

    /** Échec signalé par l'opérateur ou délai dépassé. */
    public function echouer(Paiement $paiement, string $motif, array $donnees = []): Paiement
    {
        return DB::transaction(function () use ($paiement, $motif, $donnees) {
            $p = Paiement::whereKey($paiement->id)->lockForUpdate()->firstOrFail();
            if ($p->statut !== StatutPaiement::EnAttente) {
                return $p;
            }
            $p->update([
                'statut' => StatutPaiement::Echoue,
                'motif_echec' => mb_substr($motif, 0, 255),
                'donnees_operateur' => ($p->donnees_operateur ?? []) + ['echec' => $donnees ?: $motif],
            ]);

            return $p;
        });
    }

    /**
     * Applique une réponse d'opérateur (notification authentifiée ou statut relu).
     *
     * @return string confirme | echoue | en_attente | montant_incoherent | ignore
     */
    public function appliquer(Paiement $paiement, ResultatOperateur $r): string
    {
        switch ($r->statut) {
            case ResultatOperateur::SUCCES:
                if ($r->montant !== null && $r->montant !== (int) $paiement->total) {
                    JournalAudit::noter('paiement.montant_incoherent', $paiement, null, [
                        'montant_recu' => $r->montant, 'montant_attendu' => $paiement->total, 'reponse' => $r->donnees,
                    ]);

                    return 'montant_incoherent';
                }
                if ($r->montant === null && ! $this->passerelles->pour($paiement->operateur)->estSimulation()) {
                    // Un connecteur direct doit toujours fournir le montant payé.
                    JournalAudit::noter('paiement.montant_absent', $paiement, null, ['reponse' => $r->donnees]);

                    return 'montant_incoherent';
                }
                $this->confirmer($paiement, $r->referenceOperateur, $r->donnees);

                return 'confirme';

            case ResultatOperateur::ECHEC:
                $this->echouer($paiement, $r->motif ?? 'Paiement refusé par l’opérateur.', $r->donnees);

                return $paiement->fresh()->statut === StatutPaiement::Echoue ? 'echoue' : 'ignore';

            case ResultatOperateur::EN_ATTENTE:
                return 'en_attente';

            default:
                return 'ignore';
        }
    }

    /**
     * Relit le statut d'un paiement en attente auprès de l'opérateur et l'applique.
     * Sans effet en simulation ou si le paiement n'est plus en attente.
     *
     * @throws ErreurOperateur
     */
    public function actualiser(Paiement $paiement): string
    {
        if ($paiement->statut !== StatutPaiement::EnAttente || ! $paiement->operateur->estMobileMoney()) {
            return 'ignore';
        }
        $passerelle = $this->passerelles->pour($paiement->operateur);
        if ($passerelle->estSimulation()) {
            return 'en_attente';
        }

        return $this->appliquer($paiement, $passerelle->verifierStatut($paiement));
    }

    /**
     * Relit auprès des opérateurs les paiements en attente depuis plus d'une minute
     * (au cas où une notification se serait perdue). Renvoie le décompte par résultat.
     *
     * @return array<string,int>
     */
    public function verifierEnAttente(): array
    {
        $compte = [];
        Paiement::where('statut', StatutPaiement::EnAttente)
            ->where('operateur', '!=', Operateur::Especes)
            ->where('created_at', '<', now()->subMinute())
            ->orderBy('id')
            ->each(function (Paiement $p) use (&$compte) {
                try {
                    $r = $this->actualiser($p);
                } catch (ErreurOperateur $e) {
                    report($e);
                    $r = 'erreur';
                }
                $compte[$r] = ($compte[$r] ?? 0) + 1;
            });

        return $compte;
    }

    /**
     * Passe en « échoué » les paiements restés sans réponse, après une dernière vérification
     * auprès de l'opérateur. Renvoie le nombre de paiements passés en échec.
     */
    public function expirer(): int
    {
        $limite = now()->subMinutes(config('taxe.paiement.expiration_minutes'));
        $n = 0;
        Paiement::where('statut', StatutPaiement::EnAttente)
            ->where('operateur', '!=', Operateur::Especes)
            ->where('created_at', '<', $limite)
            ->each(function (Paiement $p) use (&$n) {
                try {
                    $resultat = $this->actualiser($p);
                    if ($resultat === 'confirme') {
                        return;
                    }
                    if ($resultat === 'echoue') {
                        $n++;

                        return;
                    }
                } catch (ErreurOperateur $e) {
                    report($e);
                }
                // Une confirmation tardive reste possible : confirmer() accepte un paiement « échoué ».
                $this->echouer($p, 'Aucune confirmation de l’opérateur dans le délai.');
                $n++;
            });

        return $n;
    }

    // ------------------------------------------------------------------

    private function verifierEspeces(?Agent $agent, int $montant): void
    {
        if (! $agent) {
            throw new ErreurMetier('Le paiement en espèces se fait uniquement auprès d’un agent.', 'especes_agent_uniquement');
        }
        if (! $agent->autorise_especes) {
            throw new ErreurMetier('Vous n’êtes pas autorisé à encaisser des espèces.', 'especes_non_autorisees', 403);
        }
        if (ClotureCaisse::where('agent_id', $agent->id)->whereDate('date_journee', today())->exists()) {
            throw new ErreurMetier('Votre caisse du jour est clôturée.', 'caisse_cloturee');
        }
        $dejaEncaisse = (int) Paiement::where('agent_id', $agent->id)
            ->where('operateur', Operateur::Especes)
            ->where('statut', StatutPaiement::Confirme)
            ->whereDate('date_paiement', today())
            ->sum('total');
        if ($dejaEncaisse + $montant > $agent->plafond_especes) {
            $reste = max($agent->plafond_especes - $dejaEncaisse, 0);
            throw new ErreurMetier(
                "Plafond d’espèces atteint : vous pouvez encore encaisser {$reste} FCFA aujourd’hui. Proposez le mobile money.",
                'plafond_especes', 422, ['reste_autorise' => $reste],
            );
        }
    }

    /** Notification dans l'app + SMS de reçu. */
    private function informer(Paiement $p): void
    {
        $e = $p->etablissement()->with('activite')->first();
        $montant = number_format($p->total, 0, ',', ' ');

        if ($p->contribuable_id) {
            NotificationContribuable::create([
                'contribuable_id' => $p->contribuable_id,
                'type' => 'paiement_confirme',
                'titre' => 'Paiement confirmé',
                'message' => "{$montant} FCFA payés pour {$e->nom} via {$p->operateur->libelle()}. Reçu n° {$p->numero_recu}.",
                'icone' => 'check_circle',
                'couleur' => 'vert',
                'donnees' => ['paiement_uuid' => $p->uuid, 'etablissement_id' => $e->id],
            ]);
        }

        $this->sms->envoyer(
            $p->telephone_payeur,
            'recu',
            "Mairie de {$p->commune->nom} : paiement de {$montant} FCFA reçu pour {$e->nom} ({$e->code}). Reçu n° {$p->numero_recu}.",
        );
    }
}
