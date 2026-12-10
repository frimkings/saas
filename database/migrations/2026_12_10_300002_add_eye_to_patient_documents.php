<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Which eye an uploaded image or report is of (OD, OS, OU), chosen on the redesigned Clinical Documents tab.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_documents', function (Blueprint $table): void {
            $table->string('eye', 2)->nullable()->after('document_type');
        });
    }

    public function down(): void
    {
        Schema::table('patient_documents', fn (Blueprint $table) => $table->dropColumn('eye'));
    }
};
