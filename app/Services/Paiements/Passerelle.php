<?php

namespace App\Services\Paiements;

use App\Models\Paiement;
use Illuminate\Http\Request;

/**
 * Connecteur vers un opérateur mobile money (Wave, MTN MoMo, Orange Money, Moov Money)
 * ou passerelle de simulation pour le développement.
 */
interface Passerelle
{
    /**
     * Demande le paiement à l'opérateur (push USSD, lien Wave ou Orange Money…).
     * La confirmation arrive plus tard par notification ou par vérification du statut.
     *
     * @return array{reference_operateur: ?string, instructions: string, lien_paiement?: ?string, donnees?: array}
     *
     * @throws ErreurOperateur si l'opérateur refuse la demande ou ne répond pas
     */
    public function demanderPaiement(Paiement $paiement): array;

    /**
     * Interroge l'opérateur sur l'état du paiement.
     *
     * @throws ErreurOperateur
     */
    public function verifierStatut(Paiement $paiement): ResultatOperateur;

    /**
     * Lit la notification envoyée par l'opérateur dans son format natif.
     * signatureValide vaut false si la signature est fausse, null si elle se contrôle avec le paiement.
     */
    public function lireNotification(Request $request): ResultatOperateur;

    /** Contrôle d'une notification dont l'authenticité dépend du paiement (jeton Orange Money…). */
    public function notificationAuthentique(ResultatOperateur $notification, Paiement $paiement): bool;

    /**
     * true : la notification n'est qu'un signal, le statut est relu auprès de l'opérateur avant de confirmer
     * (MTN et Moov ne signent pas leurs rappels).
     */
    public function verifierApresNotification(): bool;

    /** true pour la passerelle de simulation (pas d'appel réel). */
    public function estSimulation(): bool;
}
