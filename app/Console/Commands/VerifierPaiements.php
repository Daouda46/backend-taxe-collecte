<?php

namespace App\Console\Commands;

use App\Services\Paiements\PaiementService;
use Illuminate\Console\Command;

class VerifierPaiements extends Command
{
    protected $signature = 'paiements:verifier';

    protected $description = 'Relit auprès de chaque opérateur le statut des paiements mobile money en attente';

    public function handle(PaiementService $paiements): int
    {
        $compte = $paiements->verifierEnAttente();
        if (! $compte) {
            $this->info('Aucun paiement en attente.');

            return self::SUCCESS;
        }
        foreach ($compte as $issue => $n) {
            $this->line("$issue : $n");
        }

        return self::SUCCESS;
    }
}
