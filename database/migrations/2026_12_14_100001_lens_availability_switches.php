<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lens availability on the doctor's Refraction tab (14 Dec 2026) is the owners' choice, off until turned on:
 * the clinic owner shows it to doctors, and separately its in-house and Optical Suite lens prices (Settings → Prescribing); an optical centre lets each linked clinic's doctors see its stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->boolean('doctors_see_lens_stock')->default(false)->after('desk_changes_doctor_lens');
            // Lens prices on the doctor's Refraction tab, each its own choice: the clinic's till lenses and the Optical Suite's.
            $table->boolean('doctors_see_inhouse_lens_prices')->default(false)->after('doctors_see_lens_stock');
            $table->boolean('doctors_see_optical_lens_prices')->default(false)->after('doctors_see_inhouse_lens_prices');
        });
        Schema::table('optical_partner_clinics', function (Blueprint $table) {
            $table->boolean('share_lens_stock')->default(false)->after('page_show_prices');
        });
    }

    public function down(): void
    {
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn(['doctors_see_lens_stock', 'doctors_see_inhouse_lens_prices', 'doctors_see_optical_lens_prices']));
        Schema::table('optical_partner_clinics', fn (Blueprint $table) => $table->dropColumn('share_lens_stock'));
    }
};
