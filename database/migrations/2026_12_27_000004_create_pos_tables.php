<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tills', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->string('name');
            // Prefixes order numbers so tills that are offline never clash.
            $table->string('code', 5);
            // The browser currently using this till.
            $table->uuid('device_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['shop_id', 'code']);
        });

        // Every version of the menu a till has been given, so an offline sale can be
        // priced exactly as it was sold without trusting prices sent by the browser.
        Schema::create('menu_snapshots', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->char('hash', 64);
            $table->longText('data');
            $table->timestamps();
            $table->unique(['shop_id', 'hash']);
        });

        Schema::create('shifts', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('till_id');
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->decimal('opening_cash', 12, 2);
            $table->decimal('expected_cash', 12, 2)->nullable();
            $table->decimal('actual_cash', 12, 2)->nullable();
            $table->string('status', 10)->default('open'); // open | closed
            $table->text('notes')->nullable();
            $table->timestamps();

            // Null once closed, so the unique index allows one open shift per till.
            $table->unsignedBigInteger('open_till_id')->nullable()->storedAs("case when status = 'open' then till_id end");
            $table->unique('open_till_id');
            $table->index(['shop_id', 'opened_at']);
            $table->foreign(['tenant_id', 'shop_id', 'till_id'])->references(['tenant_id', 'shop_id', 'id'])->on('tills')->restrictOnDelete();
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('shift_id');
            $table->string('type', 5); // in | out
            $table->decimal('amount', 12, 2);
            $table->string('reason');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->foreign(['tenant_id', 'shop_id', 'shift_id'])->references(['tenant_id', 'shop_id', 'id'])->on('shifts')->restrictOnDelete();
        });

        Schema::create('orders', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('shift_id')->nullable(); // null for future online orders
            // Generated on the till, so an offline order that syncs twice is stored once.
            $table->uuid('client_uuid');
            $table->string('order_no', 30);
            $table->date('business_date');
            $table->string('order_source', 10)->default('pos'); // pos | online | delivery
            $table->string('order_type', 10); // eat_in | takeaway
            $table->string('status', 10)->default('pending'); // pending | preparing | ready | completed | cancelled
            $table->string('payment_status', 20)->default('unpaid'); // unpaid | paid | partially_refunded | refunded
            $table->boolean('prices_include_vat');
            // Gross of discount and fees, as the customer sees prices.
            $table->decimal('subtotal', 12, 2);
            $table->unsignedBigInteger('discount_id')->nullable();
            $table->string('discount_name')->nullable();
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('fee_amount', 12, 2)->default(0);
            $table->decimal('net_amount', 12, 2);
            $table->decimal('vat_amount', 12, 2);
            $table->decimal('total_amount', 12, 2);
            $table->text('kitchen_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('placed_at');
            $table->timestamp('synced_at')->nullable(); // set when it arrived from an offline till
            $table->timestamp('stock_deducted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            // Set when a synced sale does not match the current menu or VAT rates.
            $table->string('review_reason')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'client_uuid']);
            $table->unique(['shop_id', 'business_date', 'order_no']);
            $table->index(['shop_id', 'status', 'placed_at']);
            $table->index(['tenant_id', 'placed_at']);
            $table->foreign(['tenant_id', 'shop_id', 'shift_id'])->references(['tenant_id', 'shop_id', 'id'])->on('shifts')->restrictOnDelete();
            $table->foreign(['tenant_id', 'discount_id'])->references(['tenant_id', 'id'])->on('discounts')->restrictOnDelete();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('order_id');
            // Combo components point at their combo line.
            $table->unsignedBigInteger('parent_id')->nullable();
            // item | combo | component. A combo line repeats the sum of its components, so
            // order totals use parent_id null and VAT breakdowns use type <> combo.
            $table->string('type', 10)->default('item');
            $table->unsignedBigInteger('menu_item_id')->nullable();
            $table->string('item_name');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 12, 2); // including modifiers
            $table->decimal('discount_amount', 12, 2)->default(0);
            // Snapshots: later changes to VAT rates never alter an old receipt.
            $table->string('tax_name')->nullable();
            $table->decimal('tax_rate', 5, 2)->nullable(); // null on combo lines, which can mix rates
            $table->decimal('net_amount', 12, 2);
            $table->decimal('vat_amount', 12, 2);
            $table->decimal('line_total', 12, 2); // gross, after discount
            $table->json('modifiers_json')->nullable();
            $table->json('allergens_json')->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->foreign(['tenant_id', 'shop_id', 'order_id'])->references(['tenant_id', 'shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign('parent_id')->references('id')->on('order_items')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'shop_id', 'menu_item_id'])->references(['tenant_id', 'shop_id', 'id'])->on('menu_items')->restrictOnDelete();
        });

        Schema::create('order_fees', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('service_fee_id')->nullable();
            $table->string('name');
            $table->decimal('tax_rate', 5, 2);
            $table->decimal('net_amount', 12, 2);
            $table->decimal('vat_amount', 12, 2);
            $table->decimal('total_amount', 12, 2);
            $table->timestamps();

            $table->foreign(['tenant_id', 'shop_id', 'order_id'])->references(['tenant_id', 'shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'service_fee_id'])->references(['tenant_id', 'id'])->on('service_fees')->restrictOnDelete();
        });

        // A split payment is one cash row and one card row, so there is no "mixed" method to unpick.
        Schema::create('payments', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->string('method', 10); // cash | card
            $table->decimal('amount', 12, 2);
            $table->decimal('tendered', 12, 2)->nullable();
            $table->decimal('change_given', 12, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at');
            $table->timestamps();

            $table->foreign(['tenant_id', 'shop_id', 'order_id'])->references(['tenant_id', 'shop_id', 'id'])->on('orders')->restrictOnDelete();
            $table->foreign(['tenant_id', 'shop_id', 'shift_id'])->references(['tenant_id', 'shop_id', 'id'])->on('shifts')->restrictOnDelete();
        });

        Schema::create('refunds', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->string('method', 10); // cash | card
            $table->decimal('amount', 12, 2);
            $table->decimal('vat_amount', 12, 2);
            $table->string('reason');
            $table->boolean('returned_to_stock')->default(false);
            $table->json('items_json')->nullable(); // [{order_item_id, quantity, amount}]
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->foreign(['tenant_id', 'shop_id', 'order_id'])->references(['tenant_id', 'shop_id', 'id'])->on('orders')->restrictOnDelete();
            $table->foreign(['tenant_id', 'shop_id', 'shift_id'])->references(['tenant_id', 'shop_id', 'id'])->on('shifts')->restrictOnDelete();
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
            'refunds', 'payments', 'order_fees', 'order_items', 'orders', 'cash_movements', 'shifts', 'menu_snapshots', 'tills',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
