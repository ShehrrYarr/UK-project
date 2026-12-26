<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->boolean('online_ordering')->default(false)->after('max_users');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->string('domain')->nullable()->unique()->after('slug');
            // Off until the domain's DNS points here; until then the brand keeps using its /slug address.
            $table->boolean('domain_live')->default(false)->after('domain');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->decimal('latitude', 9, 6)->nullable()->after('postcode');
            $table->decimal('longitude', 9, 6)->nullable()->after('latitude');
            $table->boolean('online_enabled')->default(false);
            $table->boolean('collection_enabled')->default(true);
            $table->boolean('delivery_enabled')->default(false);
            $table->boolean('pay_on_collection')->default(true);
            $table->boolean('pay_on_delivery')->default(false);
            $table->boolean('auto_accept')->default(false);
            // How long staff have to answer before the order is rejected for them.
            $table->unsignedSmallInteger('accept_minutes')->default(10);
            $table->unsignedSmallInteger('delivery_minutes')->default(30); // added to prep_minutes
            $table->string('delivery_by', 10)->default('distance'); // distance | postcode
            $table->timestamp('online_paused_until')->nullable();
            $table->json('closed_dates')->nullable();
        });

        Schema::create('shop_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->string('service', 10); // collection | delivery
            $table->unsignedTinyInteger('weekday'); // ISO: 1 = Monday
            $table->time('opens');
            $table->time('closes'); // at or before "opens" means the next morning
            $table->timestamps();

            $table->unique(['shop_id', 'service', 'weekday']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->cascadeOnDelete();
        });

        Schema::create('delivery_areas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->string('type', 10); // distance | postcode
            $table->decimal('max_miles', 4, 1)->nullable();
            $table->string('postcode', 8)->nullable(); // NW1, or NW1 8 for one sector
            $table->decimal('fee', 12, 2)->default(0);
            $table->decimal('min_order', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'type', 'max_miles']);
            $table->unique(['shop_id', 'type', 'postcode']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_areas');
        Schema::dropIfExists('shop_hours');
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['latitude', 'longitude', 'online_enabled', 'collection_enabled',
            'delivery_enabled', 'pay_on_collection', 'pay_on_delivery', 'auto_accept', 'accept_minutes', 'delivery_minutes', 'delivery_by',
            'online_paused_until', 'closed_dates']));
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn(['domain', 'domain_live']));
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('online_ordering'));
    }
};
