<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-up / appointment reasons per clinic (10 Dec 2026): staff add a missing reason or fix a name
 * from the reason picker, like diagnoses in the consultation. A clinic's list starts with the old
 * built-in reasons the first time it is used. "Other" (type your own) is not stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('appointment_reasons')) {
            Schema::create('appointment_reasons', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('clinic_id')->nullable()->index();
                $table->string('name', 100);
                $table->unsignedInteger('sort')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['clinic_id', 'name']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_reasons');
    }
};
