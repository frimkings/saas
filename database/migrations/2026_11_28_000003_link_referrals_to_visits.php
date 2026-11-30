<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A referral starts from a visit and is filled from it: the visit it came from, how urgent it is,
 * the patient's history, and room for findings longer than one line. Where patients are sent is
 * remembered per clinic, so a hospital typed once is offered next time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('referrals', function (Blueprint $table) {
            $table->foreignId('consultation_id')->nullable()->after('patient_id')->constrained('consultations')->nullOnDelete();
            $table->string('urgency', 20)->nullable()->after('referral_to'); // routine | urgent | emergency
            $table->text('history')->nullable()->after('complaint');
            foreach (['va_od', 'va_os', 'refraction', 'anterior_segment', 'posterior_segment', 'iop'] as $column) {
                $table->text($column)->nullable()->change();
            }
        });

        Schema::create('referral_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('times_used')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->unique(['clinic_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_destinations');
        Schema::table('referrals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('consultation_id');
            $table->dropColumn(['urgency', 'history']);
        });
    }
};
