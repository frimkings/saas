<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The patient folder before its Dec 2026 redesign stays available. One switch covers the whole folder (header, tab bar
// and all five tabs). The clinic sets the default (Settings → Prescribing); each person can choose for themselves
// from the folder's "…" menu (null = follow the clinic).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table): void {
            $table->renameColumn('history_classic_layout', 'classic_patient_folder');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('classic_patient_folder')->nullable()->after('sidebar_hint_seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('classic_patient_folder'));
        Schema::table('settings', function (Blueprint $table): void {
            $table->renameColumn('classic_patient_folder', 'history_classic_layout');
        });
    }
};
