<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A branch with its own optical lab glazes for the clinic's other branches: a branch sends a
 * spectacle order there, the lab works it and sends the glasses back. The order, its bill and
 * the collection stay with the branch that took it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('is_lab')->default(false)->after('is_active');
        });

        Schema::table('lens_orders', function (Blueprint $table) {
            $table->foreignId('lab_branch_id')->nullable()->after('lab_supplier_id')->constrained('branches')->nullOnDelete();
            // sent → bench → returned (the sending branch then marks it Ready as usual)
            $table->string('branch_lab_status', 12)->nullable()->after('lab_branch_id');
            $table->timestamp('branch_lab_sent_at')->nullable()->after('branch_lab_status');
            $table->timestamp('branch_lab_returned_at')->nullable()->after('branch_lab_sent_at');
            $table->index(['lab_branch_id', 'branch_lab_status']);
        });
    }

    public function down(): void
    {
        Schema::table('lens_orders', function (Blueprint $table) {
            $table->dropIndex(['lab_branch_id', 'branch_lab_status']);
            $table->dropConstrainedForeignId('lab_branch_id');
            $table->dropColumn(['branch_lab_status', 'branch_lab_sent_at', 'branch_lab_returned_at']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('is_lab');
        });
    }
};
