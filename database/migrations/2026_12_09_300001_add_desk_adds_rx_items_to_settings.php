<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner switch (9 Dec 2026): the front desk may add drugs and lenses to a patient's bill at the till,
 * not only what the doctor prescribed. Off, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('settings', 'desk_adds_rx_items')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->boolean('desk_adds_rx_items')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('settings', 'desk_adds_rx_items')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->dropColumn('desk_adds_rx_items');
            });
        }
    }
};
