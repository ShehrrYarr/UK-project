<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            // The food has left the shop once the kitchen order is completed.
            $table->foreignId('driver_id')->nullable()->after('order_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('delivered_at')->nullable();

            $table->string('courier', 12)->nullable(); // uber | simulated
            $table->string('courier_status', 20)->nullable(); // booking | pending | pickup | pickup_complete | dropoff | delivered | canceled | returned
            $table->string('courier_ref')->nullable()->index();
            $table->string('courier_url', 500)->nullable();
            $table->string('courier_name')->nullable();
            $table->string('courier_phone', 30)->nullable();
            $table->decimal('courier_fee', 12, 2)->nullable();
            $table->unsignedTinyInteger('courier_tries')->default(0);
            $table->string('courier_problem')->nullable();

            $table->json('told')->nullable(); // stages the customer already got a message about
            $table->index(['driver_id', 'delivered_at']);
        });
    }

    public function down(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('driver_id');
            $table->dropColumn(['delivered_at', 'courier', 'courier_status', 'courier_ref', 'courier_url', 'courier_name', 'courier_phone', 'courier_fee', 'courier_tries', 'courier_problem', 'told']);
        });
    }
};
