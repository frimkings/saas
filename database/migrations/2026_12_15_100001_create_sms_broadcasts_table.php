<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Communications → Broadcast send. The patients are worked through in batches in the
 * background (or by the open page on installs with no queue), so a big list no longer dies with the
 * request, and the page can show how far it has got. last_patient_id is where the next batch starts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('message');
            $table->string('occasion')->nullable();
            $table->string('audience', 30)->default('all');
            $table->unsignedSmallInteger('custom_months')->nullable();
            $table->string('status', 20)->default('running');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('already_had')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedBigInteger('last_patient_id')->default(0);
            $table->string('stop_reason')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['clinic_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_broadcasts');
    }
};
