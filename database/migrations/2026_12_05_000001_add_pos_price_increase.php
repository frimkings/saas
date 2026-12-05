<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Raise price at the POS (paid add-on, 2026-12-05). The owner switches it on per category; at the till
     * staff add a GHS amount per item to a line. Each sale line keeps the list price it started from, the
     * amount added per item, the optional reason and who raised it, so reports can show the increases.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('categories', 'price_increase')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->boolean('price_increase')->default(false);
            });
        }

        if (! Schema::hasColumn('sale_items', 'price_increase')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->decimal('list_price', 12, 2)->nullable();
                $table->decimal('price_increase', 12, 2)->default(0);
                $table->string('price_increase_reason', 255)->nullable();
                $table->unsignedBigInteger('price_raised_by')->nullable();
                $table->index('price_increase');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sale_items', 'price_increase')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->dropIndex(['price_increase']);
                $table->dropColumn(['list_price', 'price_increase', 'price_increase_reason', 'price_raised_by']);
            });
        }

        if (Schema::hasColumn('categories', 'price_increase')) {
            Schema::table('categories', fn (Blueprint $table) => $table->dropColumn('price_increase'));
        }
    }
};
