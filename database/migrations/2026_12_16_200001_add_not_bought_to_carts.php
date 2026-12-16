<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Till "Didn't buy" (2026-12-16). The till's waiting list shows today's patients only; staff close a
     * doctor's bill the patient will not pay (carts.status = 'not_bought'). Each closed line keeps when,
     * who and the optional reason; the lines stay in the patient's file and come back if the bill is opened.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('carts', 'not_bought_at')) {
            Schema::table('carts', function (Blueprint $table) {
                $table->timestamp('not_bought_at')->nullable();
                $table->unsignedBigInteger('not_bought_by')->nullable();
                $table->string('not_bought_reason', 255)->nullable();
                $table->index('not_bought_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('carts', 'not_bought_at')) {
            Schema::table('carts', function (Blueprint $table) {
                $table->dropIndex(['not_bought_at']);
                $table->dropColumn(['not_bought_at', 'not_bought_by', 'not_bought_reason']);
            });
        }
    }
};
