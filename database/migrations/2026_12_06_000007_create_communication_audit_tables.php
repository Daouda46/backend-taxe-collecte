<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notifications des contribuables, journal des SMS, projets communaux
 * (transparence sur l'usage des taxes) et journal d'audit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications_contribuables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contribuable_id')->nullable()->constrained('contribuables')->cascadeOnDelete();
            $table->enum('type', [
                'bienvenue', 'paiement_confirme', 'echeance', 'retard',
                'mise_en_demeure', 'reclamation', 'projet', 'information',
            ])->default('information');
            $table->string('titre', 150);
            $table->text('message');
            $table->string('icone', 60)->nullable();
            $table->string('couleur', 20)->nullable();
            $table->json('donnees')->nullable();
            $table->dateTime('lu_at')->nullable();
            $table->dateTime('envoye_push_at')->nullable();
            $table->dateTime('envoye_sms_at')->nullable();
            $table->timestamps();
            $table->index(['contribuable_id', 'lu_at']);
        });

        Schema::create('sms_envoyes', function (Blueprint $table) {
            $table->id();
            $table->string('telephone', 15);
            $table->string('objet', 40);
            $table->text('message');
            $table->enum('statut', ['en_file', 'envoye', 'echoue'])->default('en_file');
            $table->string('fournisseur_ref', 100)->nullable();
            $table->string('erreur')->nullable();
            $table->timestamps();
            $table->index(['telephone', 'created_at']);
        });

        Schema::create('projets_communaux', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->cascadeOnDelete();
            $table->foreignId('quartier_id')->nullable()->constrained('quartiers')->nullOnDelete();
            $table->string('titre', 200);
            $table->text('description')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->unsignedBigInteger('budget')->default(0);
            $table->decimal('avancement', 5, 4)->default(0);
            $table->decimal('part_taxes', 5, 4)->default(0);
            $table->enum('statut', ['Démarrage', 'En cours', 'Terminé', 'Suspendu'])->default('Démarrage');
            $table->string('icone', 60)->nullable();
            $table->string('photo')->nullable();
            $table->date('date_debut')->nullable();
            $table->date('date_fin_prevue')->nullable();
            $table->boolean('publie')->default(true);
            $table->timestamps();
        });

        Schema::create('journal_audit', function (Blueprint $table) {
            $table->id();
            $table->string('acteur_type', 30)->nullable();
            $table->unsignedBigInteger('acteur_id')->nullable();
            $table->string('action', 80);
            $table->string('cible_type', 60)->nullable();
            $table->unsignedBigInteger('cible_id')->nullable();
            $table->json('avant')->nullable();
            $table->json('apres')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['cible_type', 'cible_id']);
            $table->index(['acteur_type', 'acteur_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_audit');
        Schema::dropIfExists('projets_communaux');
        Schema::dropIfExists('sms_envoyes');
        Schema::dropIfExists('notifications_contribuables');
    }
};
