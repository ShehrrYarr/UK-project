<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storefronts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('is_live')->default(false);
            // What the Super Admin is editing...
            $table->string('template', 20)->default('bold');
            $table->json('content');
            // ...and what customers see.
            $table->string('published_template', 20)->nullable();
            $table->json('published_content')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->boolean('is_online')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->decimal('price_online', 12, 2)->nullable(); // null = the takeaway price
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', fn (Blueprint $table) => $table->dropColumn(['is_online', 'is_featured', 'price_online']));
        Schema::dropIfExists('storefronts');
    }
};
