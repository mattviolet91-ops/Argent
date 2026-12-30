<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Banques en direct (Qonto, myPOS) : un lien par compte de banque, et l'opération de la banque derrière chaque mouvement. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_bank_links', function (Blueprint $table) {
            $table->id();
            // qonto ou mypos
            $table->string('provider', 10);
            // Identifiant du compte chez la banque
            $table->string('external_id', 64);
            $table->string('name', 120);
            $table->string('iban_end', 4)->nullable();
            // Compte de l'app qui reçoit les opérations (null : pas suivi)
            $table->foreignId('account_id')->nullable()->unique()->constrained('money_accounts')->nullOnDelete();
            // Opérations reprises à partir de ce jour
            $table->date('since')->nullable();
            // Dernier solde connu à la banque, en centimes
            $table->bigInteger('balance')->nullable();
            // Opérations supprimées à la main : elles ne reviennent pas
            $table->json('ignored')->nullable();
            // Solde de départ du compte avant la liaison (pour l'annuler)
            $table->json('opening_before')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'external_id']);
        });

        Schema::table('money_transactions', function (Blueprint $table) {
            $table->string('bank_ref', 80)->nullable()->unique();
            $table->unsignedBigInteger('bank_link_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('money_transactions', function (Blueprint $table) {
            $table->dropUnique(['bank_ref']);
            $table->dropIndex(['bank_link_id']);
            $table->dropColumn(['bank_ref', 'bank_link_id']);
        });
        Schema::dropIfExists('money_bank_links');
    }
};
