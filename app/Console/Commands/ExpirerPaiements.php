<?php

namespace App\Console\Commands;

use App\Services\Paiements\PaiementService;
use Illuminate\Console\Command;

class ExpirerPaiements extends Command
{
    protected $signature = 'paiements:expirer';

    protected $description = 'Passe en « échoué » les paiements mobile money restés sans réponse de l’opérateur';

    public function handle(PaiementService $paiements): int
    {
        $n = $paiements->expirer();
        $this->info("$n paiement(s) expiré(s).");

        return self::SUCCESS;
    }
}
