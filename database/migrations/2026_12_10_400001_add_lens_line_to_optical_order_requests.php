<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The lens line a clinic picks when it sends glasses to an optical centre (10 Dec 2026), and whether the centre had
 * it in stock for the prescription when it was sent ("in_stock" or "order_in").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('optical_order_requests', function (Blueprint $table) {
            $table->string('lens_line', 120)->nullable()->after('lens_type');
            $table->string('lens_line_label', 160)->nullable()->after('lens_line');
            $table->string('lens_line_stock', 12)->nullable()->after('lens_line_label');
        });
    }

    public function down(): void
    {
        Schema::table('optical_order_requests', function (Blueprint $table) {
            $table->dropColumn(['lens_line', 'lens_line_label', 'lens_line_stock']);
        });
    }
};
