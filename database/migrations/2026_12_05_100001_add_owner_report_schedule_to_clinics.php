<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the owner gets each sales summary email (daily, weekly, monthly): on or off, the hour
 * (8 AM–7 PM clinic time) and whether it covers that same day/week/month or the one before.
 * Empty means the old timing: 10 AM, for the period before (OwnerReportSchedule).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('clinics', 'owner_report_schedule')) return;

        Schema::table('clinics', function (Blueprint $table) {
            $table->json('owner_report_schedule')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('clinics', 'owner_report_schedule')) return;

        Schema::table('clinics', function (Blueprint $table) {
            $table->dropColumn('owner_report_schedule');
        });
    }
};
