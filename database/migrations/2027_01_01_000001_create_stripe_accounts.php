<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A brand can have several Stripe accounts. Each branch uses one of them, or takes no cards online.
        Schema::create('stripe_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->text('credentials'); // encrypted JSON
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
            $table->unique(['tenant_id', 'id']);
        });
        foreach (['shops', 'online_orders'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('stripe_account_id')->nullable();
                $table->foreign(['tenant_id', 'stripe_account_id'])->references(['tenant_id', 'id'])->on('stripe_accounts')->restrictOnDelete();
            });
        }

        // The one account a brand had until now served all its branches, so it still does.
        foreach (DB::table('integrations')->where('provider', 'stripe')->get() as $old) {
            $id = DB::table('stripe_accounts')->insertGetId(['tenant_id' => $old->tenant_id, 'name' => 'Main', 'credentials' => $old->credentials,
                'is_active' => $old->is_active, 'created_at' => $old->created_at, 'updated_at' => $old->updated_at]);
            DB::table('shops')->where('tenant_id', $old->tenant_id)->update(['stripe_account_id' => $id]);
            DB::table('online_orders')->where('tenant_id', $old->tenant_id)->where('payment_gateway', 'stripe')->update(['stripe_account_id' => $id]);
        }
        DB::table('integrations')->where('provider', 'stripe')->delete();
    }

    public function down(): void
    {
        // Going back leaves room for one account per brand: the oldest.
        foreach (DB::table('stripe_accounts')->orderBy('id')->get()->unique('tenant_id') as $account) {
            DB::table('integrations')->insert(['tenant_id' => $account->tenant_id, 'provider' => 'stripe', 'credentials' => $account->credentials,
                'is_active' => $account->is_active, 'created_at' => $account->created_at, 'updated_at' => $account->updated_at]);
        }
        foreach (['online_orders', 'shops'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['tenant_id', 'stripe_account_id']);
                $table->dropColumn('stripe_account_id');
            });
        }
        Schema::dropIfExists('stripe_accounts');
    }
};
