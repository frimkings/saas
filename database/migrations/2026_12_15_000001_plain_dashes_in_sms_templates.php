<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A long dash (– or —) makes an SMS use the special alphabet: 70 characters per part instead
 * of 160, so a reminder costs 2-3 credits instead of 1. The built-in wording used them; swap
 * them for a plain "-" in every clinic's saved messages. Nothing else in the wording changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sms_templates')
            ->where(fn ($q) => $q->where('message', 'like', '%–%')->orWhere('message', 'like', '%—%'))
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('sms_templates')->where('id', $row->id)
                        ->update(['message' => str_replace(['–', '—'], '-', $row->message), 'updated_at' => now()]);
                }
            });
    }

    public function down(): void
    {
        // The old dashes cost more and are not restored.
    }
};
