<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Patient alerts (10 Dec 2026): allergies, drug resistance, chronic conditions and important notes
 * kept on the patient (not the visit), shown as a pop-up when a record is opened, a strip in the
 * patient header, and a check when a matching drug is prescribed. Owner switch in Settings → Prescribing.
 * Alerts are never deleted: they are resolved with who, when and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('patient_alerts')) {
            Schema::create('patient_alerts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('clinic_id')->nullable()->index();
                $table->unsignedBigInteger('patient_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->string('type', 20);
                $table->string('level', 10)->default('critical');
                $table->string('title', 150);
                $table->text('details')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->unsignedBigInteger('resolved_by')->nullable();
                $table->string('resolve_reason', 255)->nullable();
                $table->timestamps();
                $table->index(['patient_id', 'resolved_at']);
            });
        }

        if (! Schema::hasTable('patient_alert_reads')) {
            Schema::create('patient_alert_reads', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('patient_id');
                $table->unsignedBigInteger('user_id');
                $table->string('visit_key', 40);
                $table->timestamp('read_at');
                $table->unique(['patient_id', 'user_id', 'visit_key']);
            });
        }

        Schema::table('settings', function (Blueprint $table) {
            if (! Schema::hasColumn('settings', 'patient_alerts_enabled')) {
                $table->boolean('patient_alerts_enabled')->default(false);
            }
            if (! Schema::hasColumn('settings', 'patient_alerts_require_ack')) {
                $table->boolean('patient_alerts_require_ack')->default(true);
            }
            if (! Schema::hasColumn('settings', 'patient_alerts_front_desk')) {
                $table->boolean('patient_alerts_front_desk')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_alert_reads');
        Schema::dropIfExists('patient_alerts');
        Schema::table('settings', function (Blueprint $table) {
            foreach (['patient_alerts_enabled', 'patient_alerts_require_ack', 'patient_alerts_front_desk'] as $column) {
                if (Schema::hasColumn('settings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
