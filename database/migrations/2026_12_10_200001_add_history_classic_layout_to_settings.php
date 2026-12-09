<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Previous Visits redesign (10 Dec 2026): a clinic that prefers the old layout ticks this to keep it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            if (! Schema::hasColumn('settings', 'history_classic_layout')) {
                $table->boolean('history_classic_layout')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            if (Schema::hasColumn('settings', 'history_classic_layout')) {
                $table->dropColumn('history_classic_layout');
            }
        });
    }
};
