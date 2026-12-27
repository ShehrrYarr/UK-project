<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The dish's place in the shop's "Most liked" and "Featured" lists; empty when it is not in the list.
        Schema::table('menu_items', function (Blueprint $table) {
            $table->unsignedTinyInteger('liked_rank')->nullable()->after('is_featured');
            $table->unsignedTinyInteger('featured_rank')->nullable()->after('liked_rank');
        });

        // is_featured is not used any more, but stays so that the previous release still runs after a rollback.
        $featured = DB::table('menu_items')->where('is_featured', true)->whereNull('deleted_at')
            ->orderBy('category_id')->orderBy('sort_order')->orderBy('name')->get(['id', 'shop_id'])->groupBy('shop_id');
        foreach ($featured as $items) {
            foreach ($items->take(8)->values() as $rank => $item) {
                DB::table('menu_items')->where('id', $item->id)->update(['featured_rank' => $rank]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('menu_items', fn (Blueprint $table) => $table->dropColumn(['liked_rank', 'featured_rank']));
    }
};
