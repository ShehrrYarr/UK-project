<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per time an app was signed in. A new sign-in ends the old one.
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shop_id')->nullable(); // null until a shop was chosen
            $table->foreignId('user_id')->constrained()->restrictOnDelete(); // who signed it in
            $table->string('app', 20); // pos, later also kitchen and kiosk
            $table->uuid('uuid'); // made by the app; the same value as tills.device_id
            $table->string('name', 100);
            $table->string('app_version', 20)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'uuid']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
