<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prices agreed on a link (10 Dec 2026): the optical centre switches it on in Partner Clinics → Agreed terms, and the
 * clinic's quotes are approved at once (within its credit limit). The clinic can opt out on its Optical Centres page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('optical_partner_clinics', function (Blueprint $table) {
            $table->boolean('price_agreed')->default(false)->after('auto_approve_limit');
            $table->boolean('price_agreed_opt_out')->default(false)->after('price_agreed');
        });
    }

    public function down(): void
    {
        Schema::table('optical_partner_clinics', function (Blueprint $table) {
            $table->dropColumn(['price_agreed', 'price_agreed_opt_out']);
        });
    }
};
