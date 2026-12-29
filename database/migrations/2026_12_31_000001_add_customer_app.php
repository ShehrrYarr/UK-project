<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Shown in the customer app.
        Schema::table('categories', function (Blueprint $table) {
            $table->string('description', 160)->nullable()->after('name');
            $table->string('image_path')->nullable()->after('description');
        });

        // One row per phone a customer is signed in on. Staff devices are in "devices", so neither token opens the other's routes.
        Schema::create('customer_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_id');
            $table->char('token_hash', 64)->unique();
            $table->string('device_name', 100)->nullable();
            $table->timestamp('last_used_at');
            $table->timestamps();
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_tokens');
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn(['description', 'image_path']));
    }
};
