<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contrôles et constats des agents, réclamations et signalements
 * des contribuables, attestations de régularité.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('controles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('agent_id')->constrained('agents')->restrictOnDelete();
            $table->foreignId('etablissement_id')->constrained('etablissements')->cascadeOnDelete();
            $table->foreignId('service_agent_id')->nullable()->constrained('services_agent')->nullOnDelete();
            $table->dateTime('date_controle');
            $table->string('resultat', 60);
            $table->enum('type_constat', [
                'Non-paiement',
                'Occupation non déclarée',
                'Superficie supérieure à la déclaration',
                'Refus de présenter le reçu',
                'Établissement fermé',
                'Autre infraction',
            ])->nullable();
            $table->unsignedInteger('montant_du')->default(0);
            $table->text('commentaire')->nullable();
            $table->boolean('mise_en_demeure')->default(false);
            $table->date('echeance_demeure')->nullable();
            $table->string('photo')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->boolean('synchronise')->default(true);
            $table->timestamps();

            $table->index(['agent_id', 'date_controle']);
            $table->index(['etablissement_id', 'date_controle']);
        });

        Schema::create('reclamations', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 30)->unique();
            $table->foreignId('contribuable_id')->constrained('contribuables')->cascadeOnDelete();
            $table->foreignId('etablissement_id')->nullable()->constrained('etablissements')->nullOnDelete();
            $table->foreignId('paiement_id')->nullable()->constrained('paiements')->nullOnDelete();
            $table->enum('type', [
                'Montant contesté',
                'Paiement débité mais non reçu',
                'Demande d’exonération',
                'Fermeture temporaire',
                'Erreur sur mon établissement',
                'Autre',
            ]);
            $table->text('description');
            $table->string('piece_jointe')->nullable();
            $table->enum('statut', ['En cours', 'Traitée', 'Rejetée'])->default('En cours');
            $table->text('reponse')->nullable();
            $table->foreignId('traite_par_admin_id')->nullable()->constrained('administrateurs')->nullOnDelete();
            $table->dateTime('traite_at')->nullable();
            $table->timestamps();
            $table->index(['statut', 'created_at']);
        });

        Schema::create('signalements', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 30)->unique();
            $table->foreignId('contribuable_id')->nullable()->constrained('contribuables')->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->string('matricule_saisi', 30)->nullable();
            $table->enum('type', [
                'Agent qui exige des espèces',
                'Ticket non officiel',
                'Montant supérieur au tarif',
                'Comportement inapproprié',
                'Autre',
            ]);
            $table->text('description');
            $table->enum('statut', ['Nouveau', 'En enquête', 'Clos'])->default('Nouveau');
            $table->text('suite_donnee')->nullable();
            $table->foreignId('traite_par_admin_id')->nullable()->constrained('administrateurs')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('attestations', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 40)->unique();
            $table->foreignId('contribuable_id')->constrained('contribuables')->cascadeOnDelete();
            $table->dateTime('date_emission');
            $table->date('valable_jusqu_au');
            $table->string('code_verification', 64)->unique();
            $table->json('etablissements');
            $table->string('fichier_pdf')->nullable();
            $table->boolean('revoquee')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attestations');
        Schema::dropIfExists('signalements');
        Schema::dropIfExists('reclamations');
        Schema::dropIfExists('controles');
    }
};
