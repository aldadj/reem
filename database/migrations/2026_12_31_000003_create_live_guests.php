<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_guests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('live_id');
            $table->unsignedBigInteger('user_id');
            $table->string('status', 10)->default('pending');
            $table->timestamps();
            $table->unique(['live_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_guests');
    }
};
