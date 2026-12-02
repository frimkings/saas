<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Prescription slips printed at the front desk: who printed which slip, and whether a later one is a copy. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rx_slip_prints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('consultation_id')->constrained('consultations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 12);
            $table->char('content_hash', 64);
            $table->timestamps();
            $table->index(['consultation_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rx_slip_prints');
    }
};
