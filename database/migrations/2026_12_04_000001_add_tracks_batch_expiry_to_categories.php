<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a category's products carry a batch number, manufacture date and expiry date.
 * Drug categories always do (Category::tracksBatchExpiry()); the owner can switch it on for others
 * (solutions, consumables). Off means the three fields are left empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('categories', 'tracks_batch_expiry')) return;

        Schema::table('categories', function (Blueprint $table) {
            $table->boolean('tracks_batch_expiry')->default(false)->after('type');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('categories', 'tracks_batch_expiry')) return;

        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('tracks_batch_expiry');
        });
    }
};
