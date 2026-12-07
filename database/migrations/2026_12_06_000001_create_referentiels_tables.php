<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Référentiels paramétrés par la mairie : commune, quartiers, marchés,
 * taxes (et fréquences autorisées), catégories d'établissement, activités.
 */
return new class extends Migration
{
    public const FREQUENCES = ['journaliere', 'hebdomadaire', 'mensuelle', 'trimestrielle', 'annuelle'];

    public function up(): void
    {
        Schema::create('communes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('nom', 120);
            $table->string('region', 120);
            $table->string('maire', 150);
            $table->string('receveur', 150);
            $table->string('prefixe_recu', 10);
            $table->string('prefixe_code', 10);
            $table->json('contour');
            $table->string('source_contour')->nullable();
            $table->boolean('frais_a_charge_contribuable')->default(true);
            $table->decimal('taux_penalite', 5, 4)->default(0.10);
            $table->unsignedSmallInteger('delai_penalite_jours')->default(30);
            $table->unsignedSmallInteger('precision_gps_max_recensement')->default(20);
            $table->unsignedSmallInteger('precision_gps_max_trace')->default(50);
            $table->string('telephone_service', 30)->nullable();
            $table->string('code_ussd', 30)->nullable();
            $table->string('whatsapp', 30)->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });

        Schema::create('quartiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->cascadeOnDelete();
            $table->string('code', 60);
            $table->string('nom', 120);
            $table->json('contour');
            $table->decimal('centre_lat', 10, 7)->nullable();
            $table->decimal('centre_lng', 10, 7)->nullable();
            $table->string('source')->nullable();
            $table->timestamps();
            $table->unique(['commune_id', 'code']);
        });

        Schema::create('marches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->cascadeOnDelete();
            $table->foreignId('quartier_id')->constrained('quartiers')->restrictOnDelete();
            $table->string('code', 60);
            $table->string('nom', 150);
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->timestamps();
            $table->unique(['commune_id', 'code']);
        });

        Schema::create('taxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('libelle', 150);
            $table->text('description')->nullable();
            $table->string('base_legale')->nullable();
            $table->unsignedInteger('tarif_mensuel');
            $table->string('icone', 60)->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamps();
            $table->unique(['commune_id', 'code']);
        });

        Schema::create('taxe_frequences', function (Blueprint $table) {
            $table->foreignId('taxe_id')->constrained('taxes')->cascadeOnDelete();
            $table->enum('frequence', self::FREQUENCES);
            $table->primary(['taxe_id', 'frequence']);
        });

        Schema::create('categories_etablissement', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->cascadeOnDelete();
            $table->string('code', 60);
            $table->string('libelle', 120);
            $table->string('icone', 60)->nullable();
            $table->boolean('au_marche')->default(false);
            $table->boolean('actif')->default(true);
            $table->timestamps();
            $table->unique(['commune_id', 'code']);
        });

        Schema::create('categorie_taxes', function (Blueprint $table) {
            $table->foreignId('categorie_id')->constrained('categories_etablissement')->cascadeOnDelete();
            $table->foreignId('taxe_id')->constrained('taxes')->cascadeOnDelete();
            $table->enum('frequence_defaut', self::FREQUENCES);
            $table->primary(['categorie_id', 'taxe_id']);
        });

        Schema::create('activites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('categorie_id')->constrained('categories_etablissement')->restrictOnDelete();
            $table->string('code', 120)->unique();
            $table->string('libelle', 150);
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activites');
        Schema::dropIfExists('categorie_taxes');
        Schema::dropIfExists('categories_etablissement');
        Schema::dropIfExists('taxe_frequences');
        Schema::dropIfExists('taxes');
        Schema::dropIfExists('marches');
        Schema::dropIfExists('quartiers');
        Schema::dropIfExists('communes');
    }
};
