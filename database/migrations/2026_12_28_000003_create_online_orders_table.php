<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A brand's own accounts with other companies: Stripe, Uber Direct, Twilio.
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->text('credentials'); // encrypted JSON
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'provider']);
        });

        // What a customer sent. It becomes a row in orders only once the shop accepts it.
        Schema::create('online_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('order_id')->nullable()->unique();
            $table->char('token', 40)->unique(); // the customer's private link
            $table->uuid('client_uuid');
            $table->char('request_hash', 64);
            $table->string('state', 20); // App\Enums\OnlineOrderState
            $table->string('service', 10); // collection | delivery

            $table->string('customer_name', 100);
            $table->string('customer_phone', 30);
            $table->string('customer_email');
            $table->string('address_line1')->nullable();
            $table->string('address_line2')->nullable();
            $table->string('town', 100)->nullable();
            $table->string('postcode', 10)->nullable();
            $table->double('latitude')->nullable();
            $table->double('longitude')->nullable();
            $table->string('delivery_notes')->nullable();
            $table->string('notes', 500)->nullable();

            $table->longText('cart'); // what was chosen, so it can be ordered again
            $table->longText('priced'); // OrderPricer's result, so accepting never changes the price
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('delivery_fee', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2);
            $table->decimal('tip_amount', 12, 2)->default(0); // on top of the total, not a sale
            $table->boolean('tip_refunded')->default(false);

            $table->string('payment_method', 10); // card | in_person
            $table->string('payment_state', 12)->default('none'); // none | pending | authorised | captured | released
            $table->string('payment_gateway', 12)->nullable();
            $table->string('payment_ref')->nullable()->index();
            $table->string('payment_error')->nullable();

            $table->unsignedSmallInteger('minutes'); // estimate shown at checkout
            $table->timestamp('placed_at')->nullable();
            $table->timestamp('accept_by')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'shop_id', 'id']);
            $table->unique(['shop_id', 'client_uuid']);
            $table->index(['shop_id', 'state', 'accept_by']);
            $table->index(['state', 'created_at']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
            $table->foreign(['tenant_id', 'shop_id', 'order_id'])->references(['tenant_id', 'shop_id', 'id'])->on('orders')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_orders');
        Schema::dropIfExists('integrations');
    }
};
