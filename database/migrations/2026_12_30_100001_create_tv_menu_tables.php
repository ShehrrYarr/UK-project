<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What one TV shows. The TV itself is a row in "devices", so a broken one can be replaced without losing this.
        Schema::create('tv_screens', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->string('name', 60);
            $table->unsignedSmallInteger('turn')->default(0); // 0 lying wide; 90 or 270 standing upright
            $table->unsignedTinyInteger('seconds')->default(12); // per menu page
            $table->json('playlist'); // in order: "liked", "featured", "category:12", "poster:3"
            $table->timestamps();
        });

        Schema::create('tv_posters', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->string('name', 60);
            $table->string('image_path');
            $table->unsignedTinyInteger('seconds')->default(10);
            $table->timestamps();
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->foreignId('tv_screen_id')->nullable()->after('shop_id')->constrained()->nullOnDelete();
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->boolean('is_on_tv')->default(true)->after('is_online');
        });
    }

    private function shopOwned(Blueprint $table): void
    {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->unsignedBigInteger('shop_id');
        $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
    }

    public function down(): void
    {
        Schema::table('menu_items', fn (Blueprint $table) => $table->dropColumn('is_on_tv'));
        Schema::table('devices', fn (Blueprint $table) => $table->dropConstrainedForeignId('tv_screen_id'));
        Schema::dropIfExists('tv_posters');
        Schema::dropIfExists('tv_screens');
    }
};
