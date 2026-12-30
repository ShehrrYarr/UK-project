<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Finds a person by PIN alone. Empty for a PIN from before, until it is typed again.
            $table->char('pin_lookup', 64)->nullable();
            $table->index(['tenant_id', 'pin_lookup']);
        });
        // web or app. Unknown for orders from before.
        Schema::table('online_orders', fn (Blueprint $table) => $table->string('placed_with', 10)->nullable());
        // The till's table of all orders of a shop, newest first.
        Schema::table('orders', fn (Blueprint $table) => $table->index(['shop_id', 'placed_at']));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex(['shop_id', 'placed_at']));
        Schema::table('online_orders', fn (Blueprint $table) => $table->dropColumn('placed_with'));
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'pin_lookup']);
            $table->dropColumn('pin_lookup');
        });
    }
};
