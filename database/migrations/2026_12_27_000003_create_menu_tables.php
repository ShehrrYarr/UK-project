<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Menus belong to a shop. (tenant_id, shop_id, id) keys stop an item from one
// shop being linked to another shop's category, group or combo.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['shop_id', 'name']);
        });

        Schema::create('menu_items', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('category_id');
            // Null = the shop's default rate.
            $table->unsignedBigInteger('tax_rate_id')->nullable();
            $table->string('type', 10)->default('item'); // item | combo
            $table->string('name');
            $table->string('sku', 50)->nullable();
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->decimal('price_eat_in', 12, 2);
            $table->decimal('price_takeaway', 12, 2);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['shop_id', 'sku']);
            $table->index(['shop_id', 'is_active', 'category_id']);
            $table->foreign(['tenant_id', 'shop_id', 'category_id'])->references(['tenant_id', 'shop_id', 'id'])->on('categories')->restrictOnDelete();
            $table->foreign(['tenant_id', 'tax_rate_id'])->references(['tenant_id', 'id'])->on('tax_rates')->restrictOnDelete();
        });

        Schema::create('menu_item_recipes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('menu_item_id');
            $table->unsignedBigInteger('ingredient_id');
            // In the ingredient's own unit.
            $table->decimal('quantity_required', 14, 4);
            $table->timestamps();

            $table->unique(['menu_item_id', 'ingredient_id']);
            $table->foreign(['tenant_id', 'shop_id', 'menu_item_id'])->references(['tenant_id', 'shop_id', 'id'])->on('menu_items')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'ingredient_id'])->references(['tenant_id', 'id'])->on('ingredients')->restrictOnDelete();
        });

        Schema::create('modifier_groups', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->string('name');
            // min_select 0 = optional.
            $table->unsignedSmallInteger('min_select')->default(0);
            // Null = no upper limit.
            $table->unsignedSmallInteger('max_select')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('modifiers', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('modifier_group_id');
            $table->unsignedBigInteger('ingredient_id')->nullable();
            $table->string('name');
            $table->decimal('price', 12, 2)->default(0);
            // add = uses ingredient_qty extra; remove = drops the ingredient from the recipe.
            $table->string('action', 10)->default('add');
            $table->decimal('ingredient_qty', 14, 4)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign(['tenant_id', 'shop_id', 'modifier_group_id'])->references(['tenant_id', 'shop_id', 'id'])->on('modifier_groups')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'ingredient_id'])->references(['tenant_id', 'id'])->on('ingredients')->restrictOnDelete();
        });

        Schema::create('menu_item_modifier_group', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('menu_item_id');
            $table->unsignedBigInteger('modifier_group_id');
            $table->unsignedInteger('sort_order')->default(0);

            $table->unique(['menu_item_id', 'modifier_group_id'], 'item_modifier_group_unique');
            $table->foreign(['tenant_id', 'shop_id', 'menu_item_id'], 'item_group_item_foreign')->references(['tenant_id', 'shop_id', 'id'])->on('menu_items')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'shop_id', 'modifier_group_id'], 'item_group_group_foreign')->references(['tenant_id', 'shop_id', 'id'])->on('modifier_groups')->cascadeOnDelete();
        });

        Schema::create('combo_slots', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('menu_item_id'); // the combo
            $table->string('name'); // e.g. "Pick a drink"
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign(['tenant_id', 'shop_id', 'menu_item_id'])->references(['tenant_id', 'shop_id', 'id'])->on('menu_items')->cascadeOnDelete();
        });

        Schema::create('combo_slot_options', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('combo_slot_id');
            $table->unsignedBigInteger('menu_item_id'); // the choice
            $table->decimal('upcharge', 12, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['combo_slot_id', 'menu_item_id']);
            $table->foreign(['tenant_id', 'shop_id', 'combo_slot_id'])->references(['tenant_id', 'shop_id', 'id'])->on('combo_slots')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'shop_id', 'menu_item_id'])->references(['tenant_id', 'shop_id', 'id'])->on('menu_items')->restrictOnDelete();
        });
    }

    private function shopOwned(Blueprint $table): void
    {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->unsignedBigInteger('shop_id');
        $table->unique(['tenant_id', 'shop_id', 'id']);
        $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
    }

    public function down(): void
    {
        foreach ([
            'combo_slot_options', 'combo_slots', 'menu_item_modifier_group', 'modifiers', 'modifier_groups',
            'menu_item_recipes', 'menu_items', 'categories',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
