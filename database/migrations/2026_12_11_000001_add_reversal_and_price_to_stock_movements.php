<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock Receiving (11 Dec 2026): a delivery remembers the stock batch it made and the cost/price it
 * replaced, so a mistaken delivery can be reversed exactly; a reversal row points at the delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('stock_movements', 'reverses_id')) return;

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('inventory_lot_id')->nullable()->after('product_id');
            $table->unsignedBigInteger('reverses_id')->nullable()->after('inventory_lot_id');
            $table->decimal('cost_price_before', 12, 2)->nullable()->after('cost_price');
            $table->decimal('selling_price_before', 12, 2)->nullable()->after('cost_price_before');
            $table->decimal('selling_price_after', 12, 2)->nullable()->after('selling_price_before');
            $table->index('reverses_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('stock_movements', 'reverses_id')) return;

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['reverses_id']);
            $table->dropColumn(['inventory_lot_id', 'reverses_id', 'cost_price_before', 'selling_price_before', 'selling_price_after']);
        });
    }
};
