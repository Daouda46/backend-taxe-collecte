<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paiements (mobile money et espèces), lignes par taxe, périodes payées,
 * clôtures de caisse des agents, webhooks des opérateurs et compteurs.
 */
return new class extends Migration
{
    public const FREQUENCES = ['journaliere', 'hebdomadaire', 'mensuelle', 'trimestrielle', 'annuelle'];

    public function up(): void
    {
        Schema::create('clotures_caisse', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->restrictOnDelete();
            $table->date('date_journee');
            $table->dateTime('cloture_at');
            $table->unsignedInteger('total_especes')->default(0);
            $table->unsignedInteger('total_mobile_money')->default(0);
            $table->unsignedInteger('nb_recus')->default(0);
            $table->enum('statut_versement', ['a_verser', 'verse', 'ecart'])->default('a_verser');
            $table->unsignedInteger('montant_verse')->nullable();
            $table->dateTime('verse_at')->nullable();
            $table->foreignId('recu_par_admin_id')->nullable()->constrained('administrateurs')->nullOnDelete();
            $table->string('observation')->nullable();
            $table->timestamps();
            $table->unique(['agent_id', 'date_journee']);
        });

        Schema::create('paiements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('commune_id')->constrained('communes')->restrictOnDelete();
            $table->string('numero_recu', 30)->nullable()->unique();
            $table->string('reference_operateur', 60)->nullable();
            $table->foreignId('etablissement_id')->constrained('etablissements')->restrictOnDelete();
            $table->foreignId('contribuable_id')->nullable()->constrained('contribuables')->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->foreignId('service_agent_id')->nullable()->constrained('services_agent')->nullOnDelete();
            $table->foreignId('cloture_caisse_id')->nullable()->constrained('clotures_caisse')->nullOnDelete();
            $table->enum('operateur', ['wave', 'orange_money', 'mtn_momo', 'moov_money', 'especes']);
            $table->enum('canal', ['Application', 'Agent', 'USSD', 'WhatsApp'])->default('Application');
            $table->enum('statut', ['en_attente', 'confirme', 'echoue', 'annule', 'rembourse'])->default('en_attente');
            $table->string('telephone_payeur', 15);
            $table->unsignedInteger('montant_taxes')->default(0);
            $table->unsignedInteger('penalites')->default(0);
            $table->unsignedInteger('frais')->default(0);
            $table->unsignedInteger('total')->default(0);
            $table->dateTime('date_paiement');
            $table->dateTime('confirme_at')->nullable();
            $table->boolean('synchronise')->default(true);
            $table->dateTime('synchronise_at')->nullable();
            $table->string('motif_echec')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->json('donnees_operateur')->nullable();
            $table->timestamps();

            $table->index(['etablissement_id', 'date_paiement']);
            $table->index(['contribuable_id', 'date_paiement']);
            $table->index(['agent_id', 'date_paiement']);
            $table->index(['statut', 'date_paiement']);
            $table->index(['operateur', 'reference_operateur']);
        });

        Schema::create('paiement_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('paiement_id')->constrained('paiements')->cascadeOnDelete();
            $table->foreignId('assujettissement_id')->constrained('assujettissements')->restrictOnDelete();
            $table->foreignId('taxe_id')->constrained('taxes')->restrictOnDelete();
            $table->enum('frequence', self::FREQUENCES);
            $table->unsignedSmallInteger('nb_periodes');
            $table->unsignedInteger('montant_periode');
            $table->unsignedInteger('montant');
            $table->unsignedInteger('penalite')->default(0);
            $table->timestamps();
        });

        Schema::create('periodes_payees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assujettissement_id')->constrained('assujettissements')->cascadeOnDelete();
            $table->foreignId('paiement_ligne_id')->nullable()->constrained('paiement_lignes')->nullOnDelete();
            $table->string('cle_periode', 15);
            $table->date('date_debut');
            $table->date('date_fin');
            $table->unsignedInteger('montant');
            $table->unsignedInteger('penalite')->default(0);
            $table->timestamps();
            $table->unique(['assujettissement_id', 'cle_periode']);
            $table->index(['date_debut', 'date_fin']);
        });

        Schema::create('webhooks_operateur', function (Blueprint $table) {
            $table->id();
            $table->enum('operateur', ['wave', 'orange_money', 'mtn_momo', 'moov_money', 'agregateur']);
            $table->string('reference', 100)->nullable();
            $table->foreignId('paiement_id')->nullable()->constrained('paiements')->nullOnDelete();
            $table->string('evenement', 60)->nullable();
            $table->json('payload');
            $table->boolean('signature_valide')->default(false);
            $table->boolean('traite')->default(false);
            $table->string('erreur')->nullable();
            $table->dateTime('recu_at');
            $table->timestamps();
            $table->index(['operateur', 'reference']);
        });

        Schema::create('sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->cascadeOnDelete();
            $table->string('type', 30);
            $table->unsignedSmallInteger('annee')->default(0);
            $table->unsignedBigInteger('valeur')->default(0);
            $table->timestamp('updated_at')->nullable();
            $table->unique(['commune_id', 'type', 'annee']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
        Schema::dropIfExists('webhooks_operateur');
        Schema::dropIfExists('periodes_payees');
        Schema::dropIfExists('paiement_lignes');
        Schema::dropIfExists('paiements');
        Schema::dropIfExists('clotures_caisse');
    }
};
