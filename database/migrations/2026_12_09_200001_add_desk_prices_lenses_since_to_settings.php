<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the owner turned on "Front desk chooses the lens" (9 Dec 2026). Only prescriptions saved from then
 * on wait at the till as "Lens to price"; older glasses prescriptions without a lens stay as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('settings', 'desk_prices_lenses_since')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->timestamp('desk_prices_lenses_since')->nullable();
            });
        }
        // A clinic that already switched it on counts from now.
        DB::table('settings')->where('desk_prices_lenses', true)->whereNull('desk_prices_lenses_since')
            ->update(['desk_prices_lenses_since' => now()]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('settings', 'desk_prices_lenses_since')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->dropColumn('desk_prices_lenses_since');
            });
        }
    }
};
