<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When staff first dealt with the order. Empty on an automatically accepted order that nobody has noticed yet.
        Schema::table('online_orders', fn (Blueprint $table) => $table->timestamp('seen_at')->nullable()->after('accepted_at'));
        DB::table('online_orders')->whereNotNull('accepted_at')->update(['seen_at' => DB::raw('accepted_at')]);
    }

    public function down(): void
    {
        Schema::table('online_orders', fn (Blueprint $table) => $table->dropColumn('seen_at'));
    }
};
