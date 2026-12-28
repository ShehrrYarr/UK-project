<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps every screen as fast after years of orders as on the first day, with many brands in the same tables.
 * docs/DECISIONS.md says which screen each index is for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['shop_id', 'status', 'completed_at']);
            $table->index(['shop_id', 'cancelled_at']);
            $table->index(['shop_id', 'payment_status', 'placed_at']);
            $table->index(['tenant_id', 'business_date', 'shop_id']);
            $table->index(['tenant_id', 'review_reason']);
        });
        // The first one above does its work, and nothing sorts open orders by this alone.
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex(['shop_id', 'status', 'placed_at']));

        Schema::table('online_orders', function (Blueprint $table) {
            $table->index(['shop_id', 'state', 'due_at']);
            $table->index(['shop_id', 'placed_at']);
            $table->index(['tenant_id', 'delivered_at']);
            // For the every-minute check over all brands: payments and couriers that are not finished.
            $table->index(['payment_state', 'updated_at']);
            $table->index(['delivered_at', 'courier']);
        });

        Schema::table('refunds', fn (Blueprint $table) => $table->index(['tenant_id', 'created_at']));
    }

    public function down(): void
    {
        Schema::table('refunds', fn (Blueprint $table) => $table->dropIndex(['tenant_id', 'created_at']));

        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'state', 'due_at']);
            $table->dropIndex(['shop_id', 'placed_at']);
            $table->dropIndex(['tenant_id', 'delivered_at']);
            $table->dropIndex(['payment_state', 'updated_at']);
            $table->dropIndex(['delivered_at', 'courier']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->index(['shop_id', 'status', 'placed_at']);
            $table->dropIndex(['shop_id', 'status', 'completed_at']);
            $table->dropIndex(['shop_id', 'cancelled_at']);
            $table->dropIndex(['shop_id', 'payment_status', 'placed_at']);
            $table->dropIndex(['tenant_id', 'business_date', 'shop_id']);
            $table->dropIndex(['tenant_id', 'review_reason']);
        });
    }
};
