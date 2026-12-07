<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Les périodes réglées par une ligne sont figées dès l'initiation du paiement
 * (clés J:/S:/M:/T:/A: et pénalité de chacune) : à la confirmation de l'opérateur,
 * on enregistre exactement ce que le contribuable a vu et payé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paiement_lignes', function (Blueprint $table) {
            $table->json('periodes')->nullable()->after('nb_periodes');
        });
    }

    public function down(): void
    {
        Schema::table('paiement_lignes', fn (Blueprint $t) => $t->dropColumn('periodes'));
    }
};
