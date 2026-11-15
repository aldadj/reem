<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 30)->nullable()->unique();
            $table->text('bio')->nullable();
            $table->string('website')->nullable();
            // Compte créé avec Google : pas de mot de passe connu de la personne
            $table->boolean('signed_up_with_google')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn(['username', 'bio', 'website', 'signed_up_with_google']);
        });
    }
};
