<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            // Null means unlimited.
            $table->unsignedInteger('max_shops')->nullable();
            $table->unsignedInteger('max_users')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('slug', 100)->unique();
            $table->string('logo_path')->nullable();
            $table->string('vat_number', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 30)->nullable();
            $table->text('address')->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->string('timezone', 64)->default('Europe/London');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('code', 20);
            $table->text('address')->nullable();
            $table->string('postcode', 10)->nullable();
            $table->string('phone', 30)->nullable();
            $table->boolean('prices_include_vat')->default(true);
            $table->boolean('allow_pay_later')->default(false);
            $table->boolean('block_out_of_stock')->default(false);
            $table->string('receipt_footer')->nullable();
            // Kitchen timers turn amber at half of this and red once it has passed.
            $table->unsignedSmallInteger('prep_minutes')->default(10);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code']);
            // Target for the composite keys that stop cross-tenant references.
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            // Null only for GOD users.
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('email');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('role', 20);
            // Hashed, never the plain PIN.
            $table->string('pin_code')->nullable();
            // Cashiers only: lets a till check their PIN while it is offline.
            $table->string('pin_offline')->nullable();
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();

            // NULLs are distinct in a unique index, so GOD emails need a non-null scope.
            $table->unsignedBigInteger('tenant_scope')->storedAs('coalesce(tenant_id, 0)');
            $table->unique(['tenant_scope', 'email']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'role']);
        });

        Schema::create('shop_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();

            $table->unique(['shop_id', 'user_id']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        // Keyed by tenant because one email can exist under several brands. 0 = GOD.
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_scope')->default(0);
            $table->string('email');
            $table->string('token');
            $table->timestamp('created_at')->nullable();
            $table->primary(['tenant_scope', 'email']);
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('shop_user');
        Schema::dropIfExists('users');
        Schema::dropIfExists('shops');
        Schema::dropIfExists('tenants');
        Schema::dropIfExists('plans');
    }
};
