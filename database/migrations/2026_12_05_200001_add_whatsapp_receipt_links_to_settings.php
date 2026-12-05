<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner switch: staff may send a receipt to the patient as a WhatsApp link. Off until the owner turns it on. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('settings', 'whatsapp_receipt_links')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->boolean('whatsapp_receipt_links')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('settings', 'whatsapp_receipt_links')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->dropColumn('whatsapp_receipt_links');
            });
        }
    }
};
