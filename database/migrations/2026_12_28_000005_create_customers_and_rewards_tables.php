<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', fn (Blueprint $table) => $table->json('loyalty')->nullable()); // App\Support\LoyaltyRules

        // People who order from one brand. The same person has a separate account with each brand.
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('phone', 30);
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
            $table->unique(['tenant_id', 'email']);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_id');
            $table->string('address_line1');
            $table->string('address_line2')->nullable();
            $table->string('town', 100);
            $table->string('postcode', 10);
            $table->string('delivery_notes')->nullable();
            $table->timestamps();
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers')->cascadeOnDelete();
        });

        Schema::create('promo_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('type', 10); // percent | fixed
            $table->decimal('value', 12, 2);
            $table->decimal('min_spend', 12, 2)->default(0);
            $table->date('last_day')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->string('for_whom', 10)->default('all'); // all | once | first
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::table('online_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->after('order_id');
            $table->unsignedBigInteger('promo_code_id')->nullable()->after('customer_id');
            $table->unsignedInteger('points_spent')->default(0);
            $table->boolean('points_returned')->default(false);
            $table->unsignedSmallInteger('points_rate')->nullable(); // per £1, as promised at checkout
            $table->index(['tenant_id', 'customer_email']);
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['tenant_id', 'promo_code_id'])->references(['tenant_id', 'id'])->on('promo_codes')->restrictOnDelete();
        });

        // Points arrive in lots that expire on their own date. The balance is what remains in lots that are still valid.
        Schema::create('loyalty_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_id');
            $table->foreignId('online_order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 10); // earned | spent | returned
            $table->integer('points'); // negative when spent
            $table->unsignedInteger('remaining')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['online_order_id', 'type']);
            $table->index(['customer_id', 'remaining', 'expires_at']);
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers')->cascadeOnDelete();
        });

        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->foreignId('online_order_id')->unique()->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->unsignedTinyInteger('rating');
            $table->string('comment', 500)->nullable();
            $table->boolean('is_shown')->default(false);
            $table->timestamps();
            $table->index(['tenant_id', 'is_shown', 'created_at']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
        Schema::dropIfExists('loyalty_entries');
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'customer_id']);
            $table->dropForeign(['tenant_id', 'promo_code_id']);
            $table->dropIndex(['tenant_id', 'customer_email']);
            $table->dropColumn(['customer_id', 'promo_code_id', 'points_spent', 'points_returned', 'points_rate']);
        });
        Schema::dropIfExists('promo_codes');
        Schema::dropIfExists('customer_addresses');
        Schema::dropIfExists('customers');
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('loyalty'));
    }
};
