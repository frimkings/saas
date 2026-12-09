<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner switch: receipt SMS for bills an insurer pays part or all of. On by default (today's behaviour). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('settings', 'insured_receipt_sms')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->boolean('insured_receipt_sms')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('settings', 'insured_receipt_sms')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->dropColumn('insured_receipt_sms');
            });
        }
    }
};
