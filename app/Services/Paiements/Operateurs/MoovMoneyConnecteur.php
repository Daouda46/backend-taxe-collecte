<?php

namespace App\Services\Paiements\Operateurs;

use App\Models\Paiement;
use App\Services\Paiements\ErreurOperateur;
use App\Services\Paiements\ResultatOperateur;
use Illuminate\Http\Request;

/**
 * Moov Money (Moov Africa Côte d'Ivoire).
 *
 * Moov ne publie pas d'API marchand : l'adresse du service, le jeton et la documentation sont remis
 * à la signature du contrat. Ce connecteur suit l'interface « push USSD » utilisée par Moov Africa
 * (service SOAP, opérations pushWithPendingTransaction et getTransactionStatus, statut 0 = succès,
 * 100 = en attente). À VALIDER avec la documentation fournie par Moov CI ; seuls l'enveloppe et la
 * lecture des réponses (méthodes enveloppe() et lire()) seraient à ajuster.
 *
 * Le client reçoit un push USSD et valide avec son code secret.
 * Moov ne garantit pas de rappel : le statut est relu par la commande paiements:verifier
 * et à chaque consultation du paiement par l'application.
 */
class MoovMoneyConnecteur extends Connecteur
{
    private const SUCCES = '0';

    private const EN_ATTENTE = '100';

    protected function cle(): string
    {
        return 'moov_money';
    }

    public function verifierApresNotification(): bool
    {
        return true;
    }

    public function demanderPaiement(Paiement $paiement): array
    {
        $r = $this->soap('pushWithPendingTransaction', [
            'token' => $this->requis('jeton'),
            'msisdn' => $this->msisdn($paiement->telephone_payeur),
            'message' => mb_substr('Mairie : taxes '.$paiement->etablissement?->code.', '.$paiement->total.' FCFA', 0, 120),
            'amount' => $paiement->total,
            'externaldata1' => $paiement->uuid,
            'externaldata2' => (string) $paiement->etablissement?->code,
            'fee' => (int) $this->config('frais', 0),
        ]);

        $statut = (string) ($r['status'] ?? '');
        if (! in_array($statut, [self::SUCCES, self::EN_ATTENTE], true) || empty($r['referenceid'])) {
            throw new ErreurOperateur('Moov Money : demande refusée ('.($r['description'] ?? 'statut '.$statut).').', ['reponse' => $r]);
        }

        return [
            'reference_operateur' => $r['referenceid'],
            'instructions' => $paiement->operateur->consigne(),
            'lien_paiement' => null,
            'donnees' => ['passerelle' => 'moov_money', 'reference_id' => $r['referenceid'], 'trans_id' => $r['transid'] ?? null],
        ];
    }

    public function verifierStatut(Paiement $paiement): ResultatOperateur
    {
        $r = $this->soap('getTransactionStatus', [
            'token' => $this->requis('jeton'),
            'referenceid' => $this->demande($paiement, 'reference_id') ?? $paiement->reference_operateur,
        ]);
        $code = (string) ($r['status'] ?? '');

        return new ResultatOperateur(
            statut: match ($code) {
                self::SUCCES => ResultatOperateur::SUCCES,
                self::EN_ATTENTE, '' => ResultatOperateur::EN_ATTENTE,
                default => ResultatOperateur::ECHEC,
            },
            referenceInterne: $paiement->uuid,
            referenceOperateur: $r['transid'] ?? $r['referenceid'] ?? null,
            // Le montant est fixé par la demande de push, il n'est pas renvoyé par getTransactionStatus.
            montant: $code === self::SUCCES ? $paiement->total : null,
            motif: in_array($code, [self::SUCCES, self::EN_ATTENTE, ''], true) ? null : 'Paiement Moov Money non abouti ('.($r['description'] ?? $code).').',
            donnees: $r,
            evenement: 'verification',
        );
    }

    public function lireNotification(Request $request): ResultatOperateur
    {
        // Format de rappel non publié : on cherche la référence et on relit le statut chez Moov.
        $p = json_decode($request->getContent(), true) ?: ($request->post() ?: $this->lire($request->getContent()));

        return new ResultatOperateur(
            statut: null,
            referenceInterne: $request->query('ref') ?? $p['externaldata1'] ?? $p['reference_interne'] ?? null,
            referenceOperateur: $p['referenceid'] ?? $p['reference_id'] ?? null,
            donnees: $p ?: ['brut' => mb_substr($request->getContent(), 0, 5000)],
            evenement: 'notification',
        );
    }

    // ------------------------------------------------------------------

    /** Appel SOAP sans l'extension php-soap (enveloppe construite à la main). */
    private function soap(string $operation, array $parametres): array
    {
        $url = $this->requis('url');
        $r = $this->appeler("Moov Money ($operation)", fn () => $this->http()
            ->withHeaders(['Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => '""'])
            ->withBody($this->enveloppe($operation, $parametres), 'text/xml; charset=utf-8')
            ->post($url));

        $lu = $this->lire($r->body());
        if (! $lu) {
            throw new ErreurOperateur("Moov Money ($operation) : réponse illisible.", ['reponse' => mb_substr($r->body(), 0, 1000)]);
        }

        return $lu;
    }

    private function enveloppe(string $operation, array $parametres): string
    {
        $ns = htmlspecialchars((string) $this->config('espace_noms'), ENT_XML1);
        $corps = '';
        foreach ($parametres as $k => $v) {
            $corps .= "<$k>".htmlspecialchars((string) $v, ENT_XML1)."</$k>";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:api="'.$ns.'">'
            ."<soapenv:Header/><soapenv:Body><api:$operation>$corps</api:$operation></soapenv:Body></soapenv:Envelope>";
    }

    /** Extrait les champs simples (<status>, <referenceid>, <transid>, <description>…) d'une réponse SOAP. */
    private function lire(string $xml): array
    {
        if (trim($xml) === '' || ! str_contains($xml, '<')) {
            return [];
        }
        $precedent = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, options: LIBXML_NONET);
        libxml_use_internal_errors($precedent);
        if ($doc === false) {
            return [];
        }

        $champs = [];
        foreach ($doc->xpath('//*[not(*)]') ?: [] as $noeud) {
            $champs[strtolower($noeud->getName())] = trim((string) $noeud);
        }

        return $champs;
    }
}
