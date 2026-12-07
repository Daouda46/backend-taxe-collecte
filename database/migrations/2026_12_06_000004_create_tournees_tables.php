<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tournées des agents : un service va de « Démarrer » à « Arrêter mon service »,
 * avec les points GPS enregistrés pendant cet intervalle uniquement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services_agent', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->dateTime('debut');
            $table->dateTime('fin')->nullable();
            $table->enum('source', ['GPS', 'Simulation'])->default('GPS');
            $table->decimal('distance_m', 10, 1)->default(0);
            $table->unsignedInteger('nb_points')->default(0);
            $table->unsignedInteger('nb_points_hors_commune')->default(0);
            $table->decimal('dernier_lat', 10, 7)->nullable();
            $table->decimal('dernier_lng', 10, 7)->nullable();
            $table->dateTime('dernier_point_at')->nullable();
            $table->enum('motif_fin', ['arret', 'deconnexion', 'automatique'])->nullable();
            $table->timestamps();
            $table->index(['agent_id', 'debut']);
        });

        Schema::create('points_trace', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_agent_id')->constrained('services_agent')->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->decimal('precision_m', 6, 2);
            $table->boolean('dans_commune')->default(true);
            $table->dateTime('enregistre_at', 3);
            $table->timestamp('created_at')->nullable();
            $table->unique(['service_agent_id', 'enregistre_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('points_trace');
        Schema::dropIfExists('services_agent');
    }
};
