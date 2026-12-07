<?php

namespace App\Http\Controllers\Api\V1\Paiements;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaiementResource;
use App\Models\Paiement;
use App\Services\Paiements\PaiementService;
use Illuminate\Http\Request;

/**
 * POST /dev/paiements/{uuid}/simuler {resultat: "succes"|"echec"}
 * Développement uniquement : joue le rôle de l'opérateur (la route n'existe pas en production).
 */
class SimulationController extends Controller
{
    public function __invoke(Request $request, string $uuid, PaiementService $paiements): PaiementResource
    {
        $d = $request->validate(['resultat' => ['required', 'in:succes,echec']]);
        $p = Paiement::where('uuid', $uuid)->firstOrFail();

        $p = $d['resultat'] === 'succes'
            ? $paiements->confirmer($p, null, ['simulation' => true])
            : $paiements->echouer($p, 'Paiement annulé sur le téléphone (simulation).');

        return new PaiementResource($p->load('lignes.taxe', 'etablissement.activite'));
    }
}
