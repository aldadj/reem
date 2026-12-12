<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Codes de confirmation (inscription Google, mot de passe oublié) + numéro de téléphone facultatif
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->unique();
        });

        Schema::create('auth_codes', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('purpose', 30);               // google_signup | reset
            $table->string('ticket_hash', 64)->unique(); // le client garde le "ticket", nous seulement son empreinte
            $table->string('code_hash', 64);             // jamais le code en clair
            $table->unsignedBigInteger('user_id')->nullable();
            $table->json('payload')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index(['email', 'purpose', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_codes');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('phone');
        });
    }
};
