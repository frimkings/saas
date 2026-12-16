<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner switch: services the doctor has already seen the patient for (the consultation fee once a
 * consultation is saved) may be refunded. Off by default: those lines stay locked, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('settings', 'refund_earned_services')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->boolean('refund_earned_services')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('settings', 'refund_earned_services')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->dropColumn('refund_earned_services');
            });
        }
    }
};
