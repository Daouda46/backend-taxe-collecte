<?php

namespace App\Services\Paiements\Operateurs;

use App\Models\Paiement;
use App\Services\Paiements\ErreurOperateur;
use App\Services\Paiements\Passerelle;
use App\Services\Paiements\ResultatOperateur;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Base commune des connecteurs directs. */
abstract class Connecteur implements Passerelle
{
    /** Clé de l'opérateur dans config/taxe.php (wave, mtn_momo…). */
    abstract protected function cle(): string;

    public function notificationAuthentique(ResultatOperateur $notification, Paiement $paiement): bool
    {
        return (bool) $notification->signatureValide;
    }

    public function verifierApresNotification(): bool
    {
        return false;
    }

    public function estSimulation(): bool
    {
        return false;
    }

    protected function config(string $nom, mixed $defaut = null): mixed
    {
        return config("taxe.paiement.operateurs.{$this->cle()}.$nom", $defaut);
    }

    /** Valeur obligatoire de la configuration (sinon erreur claire). */
    protected function requis(string $nom): string
    {
        $v = $this->config($nom);
        if ($v === null || $v === '') {
            throw new ErreurOperateur("Configuration manquante : taxe.paiement.operateurs.{$this->cle()}.$nom (voir .env).");
        }

        return (string) $v;
    }

    protected function http(): PendingRequest
    {
        return Http::acceptJson()->timeout((int) config('taxe.paiement.delai_http', 30));
    }

    /**
     * Exécute un appel HTTP et transforme les erreurs réseau ou HTTP en ErreurOperateur.
     *
     * @param  callable(): Response  $appel
     */
    protected function appeler(string $quoi, callable $appel): Response
    {
        try {
            $r = $appel();
        } catch (ConnectionException $e) {
            throw new ErreurOperateur("{$quoi} : opérateur injoignable.", [], $e);
        }
        if ($r->failed()) {
            throw new ErreurOperateur("{$quoi} : refusé par l'opérateur (HTTP {$r->status()}).", [
                'http' => $r->status(),
                'reponse' => $r->json() ?? mb_substr($r->body(), 0, 1000),
            ]);
        }

        return $r;
    }

    /** 0707070707 → 2250707070707 (format international sans « + »). */
    protected function msisdn(string $telephone): string
    {
        $chiffres = preg_replace('/\D/', '', $telephone);

        return str_starts_with($chiffres, '225') && strlen($chiffres) > 10 ? $chiffres : '225'.$chiffres;
    }

    protected function urlWebhook(string $operateur, array $query = []): string
    {
        $url = rtrim((string) config('taxe.paiement.url_webhooks'), '/').'/'.$operateur;

        return $query ? $url.'?'.http_build_query($query) : $url;
    }

    /** Données de la demande enregistrées à l'initiation (donnees_operateur.demande). */
    protected function demande(Paiement $paiement, string $cle): mixed
    {
        return data_get($paiement->donnees_operateur, "demande.$cle");
    }
}
