<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tout compte confirme son numéro par SMS :
 *  - contribuable : à l'inscription ;
 *  - agent / bureau : à la première connexion (activation), et à nouveau si le numéro change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contribuables', function (Blueprint $table) {
            $table->timestamp('telephone_verifie_at')->nullable()->after('telephone');
        });
        Schema::table('agents', function (Blueprint $table) {
            $table->timestamp('telephone_verifie_at')->nullable()->after('telephone');
        });
        Schema::table('administrateurs', function (Blueprint $table) {
            $table->string('telephone', 15)->nullable()->after('fonction');
            $table->timestamp('telephone_verifie_at')->nullable()->after('telephone');
        });
    }

    public function down(): void
    {
        Schema::table('administrateurs', fn (Blueprint $t) => $t->dropColumn(['telephone', 'telephone_verifie_at']));
        Schema::table('agents', fn (Blueprint $t) => $t->dropColumn('telephone_verifie_at'));
        Schema::table('contribuables', fn (Blueprint $t) => $t->dropColumn('telephone_verifie_at'));
    }
};
