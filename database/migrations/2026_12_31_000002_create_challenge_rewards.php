<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('challenge_rewards', function (Blueprint $table) {
            $table->id();
            $table->string('week', 10);
            $table->unsignedTinyInteger('rank');
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('points');
            $table->timestamps();
            $table->unique(['week', 'rank']); // une seule récompense par place et par semaine
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('challenge_rewards');
    }
};
