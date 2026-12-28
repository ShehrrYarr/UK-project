<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When the kitchen noticed that an order was cancelled. Older cancellations are old news.
        Schema::table('orders', fn (Blueprint $table) => $table->timestamp('cancel_seen_at')->nullable()->after('cancelled_at'));
        DB::table('orders')->whereNotNull('cancelled_at')->update(['cancel_seen_at' => DB::raw('cancelled_at')]);
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('cancel_seen_at'));
    }
};
