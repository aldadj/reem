<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Paiement manuel Orange Money / Moov : colonnes de suivi (référence de transaction, validation par l'admin).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('operator', 40)->nullable();
            $table->string('payer_phone', 20)->nullable();
            $table->string('tx_ref', 40)->nullable()->unique(); // une référence ne sert qu'une seule fois
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('reject_reason')->nullable();
        });
        Schema::table('withdrawals', function (Blueprint $table) {
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('admin_ref', 40)->nullable(); // référence de l'envoi fait par l'admin
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['operator', 'payer_phone', 'tx_ref', 'submitted_at', 'reviewed_by', 'reviewed_at', 'reject_reason']);
        });
        Schema::table('withdrawals', function (Blueprint $table) {
            $table->dropColumn(['paid_by', 'paid_at', 'admin_ref']);
        });
    }
};
