<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One lens choice from doctor to lab (14 Dec 2026): the owner may let the front desk change the lens the
 * doctor chose (Settings → Prescribing). A change keeps the doctor's choice and the reason on the refraction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->boolean('desk_changes_doctor_lens')->default(false)->after('desk_adds_rx_items');
        });
        Schema::table('refractions', function (Blueprint $table) {
            $table->string('lens_change_note', 300)->nullable()->after('lensType');
        });
    }

    public function down(): void
    {
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn('desk_changes_doctor_lens'));
        Schema::table('refractions', fn (Blueprint $table) => $table->dropColumn('lens_change_note'));
    }
};
