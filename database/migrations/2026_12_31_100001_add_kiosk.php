<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a customer ordered at a kiosk and how it is paid. The sale itself is a row in "orders": at once when it
        // will be paid at the counter, and after the payment when it is paid by card at the kiosk.
        Schema::create('kiosk_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('promo_code_id')->nullable();
            $table->uuid('client_uuid');
            $table->char('request_hash', 64);
            $table->string('state', 10); // paying | waiting | done | closed
            $table->string('payment', 10); // card | counter
            $table->string('order_type', 10); // eat_in | takeaway
            $table->json('priced'); // OrderPricer's answer, so the sale is stored exactly as the customer saw it
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2);
            $table->string('gateway', 20)->nullable();
            $table->string('payment_ref')->nullable();
            $table->string('payment_state', 10)->nullable(); // pending | approved | declined | cancelled
            $table->unsignedInteger('points_spent')->default(0);
            $table->boolean('points_returned')->default(false);
            $table->unsignedSmallInteger('points_rate')->nullable();
            $table->timestamp('expires_at'); // not paid by then
            $table->timestamps();
            $table->unique(['shop_id', 'client_uuid']);
            $table->index(['state', 'expires_at']); // the every-minute check over all brands
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['tenant_id', 'promo_code_id'])->references(['tenant_id', 'id'])->on('promo_codes')->restrictOnDelete();
        });

        Schema::table('loyalty_entries', function (Blueprint $table) {
            $table->foreignId('kiosk_order_id')->nullable()->after('online_order_id')->constrained()->nullOnDelete();
            $table->unique(['kiosk_order_id', 'type']);
        });
        Schema::table('menu_items', fn (Blueprint $table) => $table->boolean('is_on_kiosk')->default(true)->after('is_on_tv'));
        Schema::table('devices', fn (Blueprint $table) => $table->timestamp('paused_at')->nullable()->after('last_seen_at'));
    }

    public function down(): void
    {
        Schema::table('devices', fn (Blueprint $table) => $table->dropColumn('paused_at'));
        Schema::table('menu_items', fn (Blueprint $table) => $table->dropColumn('is_on_kiosk'));
        Schema::table('loyalty_entries', function (Blueprint $table) {
            $table->dropForeign(['kiosk_order_id']);
            $table->dropUnique(['kiosk_order_id', 'type']);
            $table->dropColumn('kiosk_order_id');
        });
        Schema::dropIfExists('kiosk_orders');
    }
};
