<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** Erreur fonctionnelle renvoyée telle quelle à l'application (message en français + code). */
class ErreurMetier extends Exception
{
    public function __construct(
        string $message,
        public readonly string $code_erreur = 'erreur_metier',
        public readonly int $statut = 422,
        public readonly array $donnees = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ['message' => $this->getMessage(), 'code' => $this->code_erreur] + $this->donnees,
            $this->statut,
        );
    }
}
