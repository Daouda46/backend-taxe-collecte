<?php

namespace App\Services\Paiements;

/** Réponse d'un opérateur (notification ou vérification de statut), dans un format commun. */
final class ResultatOperateur
{
    public const SUCCES = 'succes';

    public const ECHEC = 'echec';

    public const EN_ATTENTE = 'en_attente';

    public function __construct(
        /** succes | echec | en_attente | null (événement sans intérêt) */
        public readonly ?string $statut,
        /** uuid du paiement */
        public readonly ?string $referenceInterne = null,
        /** identifiant de la transaction chez l'opérateur */
        public readonly ?string $referenceOperateur = null,
        public readonly ?int $montant = null,
        public readonly ?string $motif = null,
        public readonly array $donnees = [],
        public readonly ?bool $signatureValide = true,
        public readonly ?string $evenement = null,
        /** jeton de notification à comparer au paiement (Orange Money) ; jamais journalisé */
        public readonly ?string $jeton = null,
    ) {}

    public static function signatureInvalide(array $donnees, ?string $evenement = null): self
    {
        return new self(null, donnees: $donnees, signatureValide: false, evenement: $evenement);
    }
}
