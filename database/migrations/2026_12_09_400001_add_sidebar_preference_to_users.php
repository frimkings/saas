<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The side menu as each person left it: full, or shrunk to icons. Plus when they were last told
// (once) that it can be shrunk, so the hint never comes back.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('sidebar_collapsed')->default(false)->after('preferred_workspace');
            $table->timestamp('sidebar_hint_seen_at')->nullable()->after('sidebar_collapsed');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['sidebar_collapsed', 'sidebar_hint_seen_at']));
    }
};
