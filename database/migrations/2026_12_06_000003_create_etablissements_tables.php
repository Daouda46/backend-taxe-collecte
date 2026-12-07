<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Établissements (plaque QR), taxes qui leur sont appliquées
 * (assujettissements) et historique des changements de fréquence.
 */
return new class extends Migration
{
    public const FREQUENCES = ['journaliere', 'hebdomadaire', 'mensuelle', 'trimestrielle', 'annuelle'];

    public function up(): void
    {
        Schema::create('etablissements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->restrictOnDelete();
            $table->string('code', 30)->unique();
            $table->foreignId('activite_id')->constrained('activites')->restrictOnDelete();
            $table->foreignId('quartier_id')->constrained('quartiers')->restrictOnDelete();
            $table->foreignId('marche_id')->nullable()->constrained('marches')->nullOnDelete();
            $table->string('emplacement')->nullable();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->decimal('precision_gps', 6, 2)->default(6);
            $table->decimal('superficie', 8, 2)->default(4);
            $table->string('photo_facade')->nullable();
            $table->foreignId('contribuable_id')->nullable()->constrained('contribuables')->nullOnDelete();
            $table->string('proprietaire_nom', 150);
            $table->string('proprietaire_tel', 15);
            $table->enum('origine', ['recensement_agent', 'declaration_contribuable', 'import'])->default('recensement_agent');
            $table->boolean('valide')->default(true);
            $table->string('valide_par_type', 30)->nullable();
            $table->unsignedBigInteger('valide_par_id')->nullable();
            $table->timestamp('valide_at')->nullable();
            $table->string('motif_rejet')->nullable();
            $table->boolean('ferme')->default(false);
            $table->date('ferme_depuis')->nullable();
            $table->dateTime('date_recensement');
            $table->foreignId('recense_par_agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['quartier_id', 'valide', 'ferme']);
            $table->index('proprietaire_tel');
        });

        Schema::create('assujettissements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('etablissement_id')->constrained('etablissements')->cascadeOnDelete();
            $table->foreignId('taxe_id')->constrained('taxes')->restrictOnDelete();
            $table->enum('frequence', self::FREQUENCES);
            $table->date('date_debut');
            $table->boolean('exonere')->default(false);
            $table->string('motif_exoneration')->nullable();
            $table->enum('frequence_a_venir', self::FREQUENCES)->nullable();
            $table->date('date_effet_changement')->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamps();
            $table->unique(['etablissement_id', 'taxe_id']);
        });

        Schema::create('changements_frequence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assujettissement_id')->constrained('assujettissements')->cascadeOnDelete();
            $table->enum('ancienne_frequence', self::FREQUENCES);
            $table->enum('nouvelle_frequence', self::FREQUENCES);
            $table->date('date_effet');
            $table->enum('statut', ['programme', 'applique', 'annule'])->default('programme');
            $table->string('demande_par_type', 30)->nullable();
            $table->unsignedBigInteger('demande_par_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('changements_frequence');
        Schema::dropIfExists('assujettissements');
        Schema::dropIfExists('etablissements');
    }
};
