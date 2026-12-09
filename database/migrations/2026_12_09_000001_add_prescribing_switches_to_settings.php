<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner switches for prescribing (9 Dec 2026):
 * - doctors_see_prices: prices on the doctor's Prescription and Refraction tabs (on, as before).
 * - desk_prices_lenses: the doctor names the lens type only (e.g. Bifocal) and the front desk picks
 *   the lens and its price with the patient at the till (off, as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            if (! Schema::hasColumn('settings', 'doctors_see_prices')) {
                $table->boolean('doctors_see_prices')->default(true);
            }
            if (! Schema::hasColumn('settings', 'desk_prices_lenses')) {
                $table->boolean('desk_prices_lenses')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            foreach (['doctors_see_prices', 'desk_prices_lenses'] as $column) {
                if (Schema::hasColumn('settings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
