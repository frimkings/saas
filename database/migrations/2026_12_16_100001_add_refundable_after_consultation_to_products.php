<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner's per-service choice (Products drawer): this service's fee may be refunded even after the
 * doctor has saved a consultation. Off by default: the fee stays locked, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'refundable_after_consultation')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('refundable_after_consultation')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'refundable_after_consultation')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('refundable_after_consultation');
            });
        }
    }
};
