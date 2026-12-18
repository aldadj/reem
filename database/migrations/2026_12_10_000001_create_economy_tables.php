<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Portefeuille : pièces (achetées, à dépenser) et gains (en F CFA, retirables)
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->onDelete('cascade');
            $table->unsignedBigInteger('coins')->default(0);
            $table->unsignedBigInteger('earnings')->default(0);
            $table->timestamps();
        });

        // Grand livre : chaque mouvement est enregistré (jamais modifié)
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('currency', 8); // coins | xof
            $table->bigInteger('amount'); // positif = entrée, négatif = sortie
            $table->bigInteger('balance_after');
            $table->string('type', 32);
            $table->string('description')->nullable();
            $table->string('ref_type', 32)->nullable();
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('pack_key', 24);
            $table->unsignedInteger('coins');
            $table->unsignedInteger('amount_xof');
            $table->string('status', 16)->default('pending'); // pending | completed | failed | cancelled
            $table->string('provider', 16)->default('paydunya');
            $table->string('provider_token')->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('gift_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('receiver_id')->constrained('users')->onDelete('cascade');
            $table->string('gift_key', 24);
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->unsignedInteger('coins');
            $table->unsignedInteger('earnings_xof');
            $table->string('target_type', 16);
            $table->unsignedBigInteger('target_id');
            $table->timestamps();
            $table->index(['receiver_id', 'id']);
        });

        Schema::create('withdrawals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->unsignedInteger('amount_xof'); // débité des gains
            $table->unsignedInteger('fee_xof')->default(0);
            $table->unsignedInteger('payout_xof'); // reçu sur le téléphone
            $table->string('method', 32);
            $table->string('phone', 20);
            $table->string('status', 16)->default('pending'); // pending | processing | success | failed
            $table->string('disburse_token')->nullable()->unique();
            $table->string('provider_ref')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained('users')->onDelete('cascade');
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedInteger('price_xof');
            $table->unsignedInteger('stock')->default(1);
            $table->json('images')->nullable();
            $table->string('city', 80)->nullable();
            $table->string('status', 12)->default('active'); // active | hidden
            $table->timestamps();
            $table->index(['status', 'id']);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            $table->foreignId('buyer_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('seller_id')->constrained('users')->onDelete('cascade');
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->unsignedInteger('total_xof');
            $table->unsignedInteger('coins_paid');
            $table->unsignedInteger('seller_amount_xof');
            $table->string('status', 16)->default('paid'); // paid | shipped | completed | cancelled
            $table->string('delivery_name', 120);
            $table->string('delivery_phone', 24);
            $table->string('delivery_city', 80)->nullable();
            $table->string('delivery_note', 255)->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['buyer_id', 'id']);
            $table->index(['seller_id', 'id']);
        });

        Schema::table('series', function (Blueprint $table) {
            $table->unsignedInteger('price_coins')->default(0); // prix de la saison (0 = gratuite)
            $table->unsignedSmallInteger('free_episodes')->default(1); // épisodes gratuits au début
        });

        Schema::create('series_unlocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->foreignId('series_id')->constrained('series')->onDelete('cascade');
            $table->unsignedInteger('coins_paid');
            $table->timestamps();
            $table->unique(['user_id', 'series_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('series_unlocks');
        Schema::table('series', function (Blueprint $table) {
            $table->dropColumn(['price_coins', 'free_episodes']);
        });
        Schema::dropIfExists('orders');
        Schema::dropIfExists('products');
        Schema::dropIfExists('withdrawals');
        Schema::dropIfExists('gift_events');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallets');
    }
};
