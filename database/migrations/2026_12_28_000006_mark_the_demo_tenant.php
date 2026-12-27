<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The brand visitors try out. Only this one may be reset or use test payments on a live server.
        Schema::table('tenants', fn (Blueprint $table) => $table->boolean('is_demo')->default(false));
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('is_demo'));
    }
};
