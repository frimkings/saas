<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner choices for the "Thank you for visiting" SMS sent after a till sale (the message itself is
 * switched on and worded under Communications → Messages): also send it when the bill is only
 * part paid, and also to insurance patients. Both on by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            if (! Schema::hasColumn('settings', 'thank_you_sms_part_paid')) {
                $table->boolean('thank_you_sms_part_paid')->default(true);
            }
            if (! Schema::hasColumn('settings', 'thank_you_sms_insured')) {
                $table->boolean('thank_you_sms_insured')->default(true);
            }
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            foreach (['thank_you_sms_part_paid', 'thank_you_sms_insured'] as $column) {
                if (Schema::hasColumn('settings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
