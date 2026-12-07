<?php

namespace App\Services\Paiements;

use RuntimeException;

/** L'API de l'opérateur a refusé la demande ou n'a pas répondu. */
class ErreurOperateur extends RuntimeException
{
    public function __construct(string $message, public readonly array $details = [], ?\Throwable $precedente = null)
    {
        parent::__construct($message, 0, $precedente);
    }
}
