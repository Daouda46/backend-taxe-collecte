<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Les trois profils de l'application : contribuables (connexion par SMS),
 * agents collecteurs (matricule + PIN) et administrateurs du bureau.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contribuables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->restrictOnDelete();
            $table->string('code', 20)->unique();
            $table->string('nom', 100);
            $table->string('prenoms', 150);
            $table->string('telephone', 15)->unique();
            $table->string('cni', 30)->nullable();
            $table->string('langue', 30)->default('Français');
            $table->boolean('notif_push')->default(true);
            $table->boolean('notif_sms')->default(true);
            $table->string('fcm_token')->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamp('derniere_connexion_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('otp_codes', function (Blueprint $table) {
            $table->id();
            $table->string('telephone', 15);
            $table->string('code_hash');
            $table->enum('objet', ['connexion', 'inscription', 'changement_telephone'])->default('connexion');
            $table->unsignedTinyInteger('tentatives')->default(0);
            $table->timestamp('expire_at');
            $table->timestamp('utilise_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
            $table->index(['telephone', 'expire_at']);
        });

        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->restrictOnDelete();
            $table->string('matricule', 20)->unique();
            $table->string('nom', 150);
            $table->string('telephone', 15);
            $table->string('pin_hash');
            $table->string('fonction', 150);
            $table->unsignedSmallInteger('objectif_controles')->default(25);
            $table->unsignedInteger('objectif_montant')->default(60000);
            $table->unsignedSmallInteger('plaques_restantes')->default(40);
            $table->boolean('autorise_especes')->default(true);
            $table->unsignedInteger('plafond_especes')->default(150000);
            $table->boolean('actif')->default(true);
            $table->string('device_id', 100)->nullable();
            $table->timestamp('derniere_connexion_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('agent_quartier', function (Blueprint $table) {
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('quartier_id')->constrained('quartiers')->cascadeOnDelete();
            $table->primary(['agent_id', 'quartier_id']);
        });

        Schema::create('administrateurs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commune_id')->constrained('communes')->restrictOnDelete();
            $table->string('identifiant', 30)->unique();
            $table->string('nom', 150);
            $table->string('fonction', 150);
            $table->string('email', 150)->nullable()->unique();
            $table->string('password');
            $table->enum('role', ['super_admin', 'recouvrement', 'receveur', 'superviseur', 'lecture'])->default('recouvrement');
            $table->boolean('actif')->default(true);
            $table->timestamp('derniere_connexion_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('administrateurs');
        Schema::dropIfExists('agent_quartier');
        Schema::dropIfExists('agents');
        Schema::dropIfExists('otp_codes');
        Schema::dropIfExists('contribuables');
    }
};
