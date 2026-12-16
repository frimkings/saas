<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's refund choice per category and per product (a product's own choice wins). Empty means
 * the usual rule: items can be refunded; a service fee is locked once the doctor saves a consultation
 * (unless Settings allows it for every service). Yes: can be refunded, a service fee too. No: never.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['categories', 'products'] as $table) {
            if (! Schema::hasColumn($table, 'refundable')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->boolean('refundable')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['categories', 'products'] as $table) {
            if (Schema::hasColumn($table, 'refundable')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('refundable');
                });
            }
        }
    }
};
