<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Online booking, finished: each branch switches it on, every branch has a booking key (branches
 * made after the first key migration had none), and a request keeps what the patient told us
 * (gender, birth date, time of day) and who handled it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('online_booking_enabled')->default(false)->after('public_booking_key');
        });
        DB::table('branches')->whereNull('public_booking_key')->orderBy('id')->eachById(function ($branch) {
            DB::table('branches')->where('id', $branch->id)->update(['public_booking_key' => Str::random(48)]);
        });

        Schema::table('online_bookings', function (Blueprint $table) {
            $table->string('gender', 20)->nullable()->after('email');
            $table->date('dob')->nullable()->after('gender');
            $table->string('preferred_time', 20)->nullable()->after('preferred_date');
            $table->string('source', 20)->default('website')->after('status');
            $table->foreignId('handled_by')->nullable()->after('converted_appointment_id')->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable()->after('handled_by');
            $table->string('decline_reason')->nullable()->after('handled_at');
        });
    }

    public function down(): void
    {
        Schema::table('online_bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('handled_by');
            $table->dropColumn(['gender', 'dob', 'preferred_time', 'source', 'handled_at', 'decline_reason']);
        });
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('online_booking_enabled'));
    }
};
