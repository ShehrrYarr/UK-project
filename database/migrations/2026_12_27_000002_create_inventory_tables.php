<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('contact_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 30)->nullable();
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'name']);
        });

        // Every stock quantity is held in the ingredient's own `unit`.
        Schema::create('ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('sku', 50)->nullable();
            $table->string('unit', 5); // g | kg | ml | L | pcs
            // Weighted average, ex VAT. Six decimals because 1 g costs a fraction of a penny.
            $table->decimal('cost_per_unit', 14, 6)->default(0);
            $table->decimal('low_stock_threshold', 14, 4)->default(0);
            $table->json('allergens')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'name']);
            $table->unique(['tenant_id', 'sku']);
        });

        Schema::create('ingredient_packs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('ingredient_id');
            $table->string('name'); // e.g. "Box 6 kg"
            // How many of the ingredient's own units one pack holds.
            $table->decimal('units_per_pack', 14, 4);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['ingredient_id', 'name']);
            $table->foreign(['tenant_id', 'ingredient_id'])->references(['tenant_id', 'id'])->on('ingredients')->cascadeOnDelete();
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('ingredient_id');
            $table->decimal('quantity', 14, 4)->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'ingredient_id']);
            $table->foreign(['tenant_id', 'ingredient_id'])->references(['tenant_id', 'id'])->on('ingredients')->restrictOnDelete();
        });

        Schema::create('shop_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('ingredient_id');
            // Signed: sales may take stock below zero unless the shop blocks it.
            $table->decimal('quantity', 14, 4)->default(0);
            // Null = use the ingredient's threshold.
            $table->decimal('low_stock_threshold', 14, 4)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'ingredient_id']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
            $table->foreign(['tenant_id', 'ingredient_id'])->references(['tenant_id', 'id'])->on('ingredients')->restrictOnDelete();
        });

        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('supplier_id');
            $table->string('reference_no', 50);
            $table->date('purchase_date');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('vat_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('status', 15)->default('draft'); // draft | received | cancelled
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'reference_no']);
            $table->index(['tenant_id', 'purchase_date']);
            $table->foreign(['tenant_id', 'supplier_id'])->references(['tenant_id', 'id'])->on('suppliers')->restrictOnDelete();
        });

        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('purchase_id');
            $table->unsignedBigInteger('ingredient_id');
            // Snapshot of the pack bought; 1 when bought in base units.
            $table->string('pack_name')->nullable();
            $table->decimal('pack_quantity', 14, 4);
            $table->decimal('units_per_pack', 14, 4)->default(1);
            $table->decimal('pack_cost', 14, 4); // ex VAT
            // Derived, in the ingredient's own unit.
            $table->decimal('quantity', 14, 4);
            $table->decimal('unit_cost', 14, 6);
            $table->decimal('vat_rate', 5, 2)->default(0);
            $table->decimal('line_total', 12, 2); // ex VAT
            $table->string('batch_no', 50)->nullable();
            $table->date('expiry_date')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'expiry_date']);
            $table->foreign(['tenant_id', 'purchase_id'])->references(['tenant_id', 'id'])->on('purchases')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'ingredient_id'])->references(['tenant_id', 'id'])->on('ingredients')->restrictOnDelete();
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shop_id');
            $table->string('transfer_no', 50);
            $table->string('status', 15)->default('pending'); // pending | dispatched | received | rejected
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'transfer_no']);
            $table->index(['shop_id', 'status']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('stock_transfer_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->decimal('quantity', 14, 4);
            // Null until the shop receives; less than `quantity` means a shortage.
            $table->decimal('received_quantity', 14, 4)->nullable();
            $table->timestamps();

            $table->unique(['stock_transfer_id', 'ingredient_id']);
            $table->foreign(['tenant_id', 'stock_transfer_id'])->references(['tenant_id', 'id'])->on('stock_transfers')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'ingredient_id'])->references(['tenant_id', 'id'])->on('ingredients')->restrictOnDelete();
        });

        // Append-only ledger. shop_id null = central warehouse.
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shop_id')->nullable();
            $table->unsignedBigInteger('ingredient_id');
            $table->string('type', 20);
            $table->decimal('quantity_change', 14, 4);
            $table->decimal('balance_after', 14, 4);
            $table->decimal('unit_cost', 14, 6)->default(0);
            $table->nullableMorphs('reference');
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'shop_id', 'ingredient_id', 'id'], 'stock_movements_ledger_index');
            $table->index(['tenant_id', 'type', 'created_at']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
            $table->foreign(['tenant_id', 'ingredient_id'])->references(['tenant_id', 'id'])->on('ingredients')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach ([
            'stock_movements', 'stock_transfer_items', 'stock_transfers', 'purchase_items', 'purchases',
            'shop_stocks', 'warehouse_stocks', 'ingredient_packs', 'ingredients', 'suppliers',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
