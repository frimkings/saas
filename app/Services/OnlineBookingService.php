<?php

namespace App\Services;

use App\Models\Appointments;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\OnlineBooking;
use App\Models\Patient;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\Messaging\AppointmentNotifier;
use App\Support\Feature;
use App\Support\Messaging\PhoneNumber;
use App\Support\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Online booking from start to finish. A patient asks for a day on the clinic's booking page (or
 * its own website's form, via the API); the request waits under Appointments → Online requests,
 * where the front desk either confirms a time (making the patient and the appointment) or
 * declines it. Nothing enters the patient register until a person has confirmed.
 */
class OnlineBookingService
{
    /** Pending requests from one phone at one branch: a second submit updates the first. */
    private const DUPLICATE_HOURS = 24;

    /** Branches of an active clinic that take bookings now (switched on, plan allows, not locked). */
    public function bookableBranches(Clinic $clinic): Collection
    {
        if ($clinic->status !== 'active') {
            return collect();
        }

        return $clinic->branches()->where('is_active', true)->where('online_booking_enabled', true)
            ->orderByDesc('is_default')->orderBy('name')->get()
            ->filter(fn (Branch $branch) => $this->enter($branch))
            ->values();
    }

    /**
     * Work as the branch for a visitor who is not signed in: the branch's first active member
     * stands in as the user (records need one). False when the branch can't take bookings.
     */
    public function enter(Branch $branch): bool
    {
        $clinic = $branch->clinic;
        if (! $clinic || $clinic->status !== 'active' || ! $branch->is_active) {
            return false;
        }
        $user = $branch->users()->wherePivot('status', 'active')->orderBy('users.id')->first();
        if (! $user) {
            return false;
        }
        app(TenantContext::class)->set($user, $clinic, $branch, [$branch->id]);

        $access = app(ClinicAccessService::class);
        if ($access->stage()?->blocksStaff()) {
            return false;
        }
        $state = $access->access(Feature::APPOINTMENTS);

        return $state['allowed'] && ! $state['read_only'];
    }

    /**
     * Save a request (the caller has entered the branch). Returns the request; a repeat from the
     * same phone within a day updates the waiting one rather than adding another.
     */
    public function receive(Branch $branch, array $data, string $source = 'website'): OnlineBooking
    {
        $fields = [
            'name' => trim($data['name']),
            'phone' => trim($data['phone']),
            'email' => $data['email'] ?? null,
            'gender' => $data['gender'] ?? null,
            'dob' => $data['dob'] ?? null,
            'service' => ($data['service'] ?? null) ?: 'Eye examination',
            'preferred_date' => $this->preferredDate($data['preferred_date'] ?? null),
            'preferred_time' => $data['preferred_time'] ?? null,
            'notes' => $data['notes'] ?? null,
            'source' => $source,
        ];

        $waiting = OnlineBooking::where('status', 'pending')
            ->where('created_at', '>=', now()->subHours(self::DUPLICATE_HOURS))
            ->get()
            ->first(fn (OnlineBooking $b) => $this->samePhone($b->phone, $fields['phone']));
        if ($waiting) {
            $waiting->update($fields);

            return $waiting;
        }

        $booking = OnlineBooking::create($fields + ['status' => 'pending']);
        app(AppointmentNotifier::class)->onlineBookingReceived($booking);

        return $booking;
    }

    /** Patients of this clinic with the request's phone number (the desk picks one, or a new patient). */
    public function matchingPatients(OnlineBooking $booking): Collection
    {
        $tail = $this->phoneTail($booking->phone);
        if (strlen($tail) < 7) {
            return collect();
        }

        return Patient::where('contact', 'like', '%'.$tail)->orderByDesc('updated_at')->limit(5)
            ->get(['id', 'name', 'pxnumber', 'contact', 'dob', 'gender']);
    }

    /**
     * Confirm a time: book the existing patient picked, or register the requester as a new patient,
     * then create the appointment and tell the patient. Returns the appointment and the confirmation
     * text (for a WhatsApp link when that is the channel).
     *
     * @param  array{patient_id?: int|string|null, gender?: ?string, dob?: ?string, scheduled_at: string, doctor_id?: ?int, reminder_channel?: string, duration_minutes?: int}  $choice
     * @return array{0: Appointments, 1: string}
     */
    public function confirm(OnlineBooking $booking, User $by, array $choice): array
    {
        if ($booking->status !== 'pending') {
            throw ValidationException::withMessages(['booking' => 'This request has already been handled.']);
        }
        $scheduledAt = Carbon::parse($choice['scheduled_at']);
        $channel = $choice['reminder_channel'] ?? 'sms';

        [$appointment, $created] = DB::transaction(function () use ($booking, $by, $choice, $scheduledAt, $channel) {
            $patient = null;
            if (! empty($choice['patient_id'])) {
                $patient = Patient::findOrFail($choice['patient_id']);
            }
            $created = false;
            if (! $patient) {
                $gender = $choice['gender'] ?? $booking->gender;
                if (! in_array($gender, ['Male', 'Female'], true)) {
                    throw ValidationException::withMessages(['gender' => 'Choose Male or Female for the new patient.']);
                }
                $patient = Patient::createWithGeneratedPxNumber([
                    'user_id' => $by->id,
                    'name' => $booking->name,
                    'contact' => $booking->phone,
                    'email' => $booking->email,
                    'gender' => $gender,
                    'dob' => ($choice['dob'] ?? null) ?: $booking->dob,
                    'notes' => 'Registered from online booking request #'.$booking->id.'. Check the details at the first visit.',
                ]);
                $created = true;
            }

            $appointment = Appointments::create([
                'patient_id' => $patient->id,
                'user_id' => $by->id,
                'doctor_id' => $choice['doctor_id'] ?? null,
                'title' => $booking->service ?: 'Eye examination',
                'recall_category' => 'Online booking',
                'scheduled_at' => $scheduledAt,
                'duration_minutes' => (int) ($choice['duration_minutes'] ?? 30),
                'notes' => trim(collect([
                    'Booked online'.($booking->preferred_time ? ' (asked for '.strtolower(OnlineBooking::TIMES[$booking->preferred_time] ?? $booking->preferred_time).')' : '').'.',
                    $booking->notes ? 'Patient wrote: '.$booking->notes : null,
                ])->filter()->implode("\n")),
                'status' => 'Confirmed',
                'reminder_channel' => $channel,
                'reminder_status' => 'not_sent',
            ]);

            $booking->forceFill([
                'status' => 'converted',
                'converted_patient_id' => $patient->id,
                'converted_appointment_id' => $appointment->id,
                'handled_by' => $by->id,
                'handled_at' => now(),
            ])->save();

            return [$appointment, $created];
        });

        $appointment->load('patient');
        $message = app(AppointmentNotifier::class)->confirmed($appointment, sendSms: ! in_array($channel, ['whatsapp', 'none'], true));

        return [$appointment, $message];
    }

    /** Decline a request, telling the requester by SMS when asked to (and the message is on). */
    public function decline(OnlineBooking $booking, User $by, ?string $reason, bool $tellPatient): void
    {
        if ($booking->status !== 'pending') {
            throw ValidationException::withMessages(['booking' => 'This request has already been handled.']);
        }
        $booking->forceFill([
            'status' => 'cancelled',
            'decline_reason' => $reason ? mb_substr($reason, 0, 255) : null,
            'handled_by' => $by->id,
            'handled_at' => now(),
        ])->save();

        if (! $tellPatient) {
            return;
        }
        try {
            $message = SmsTemplate::render('online_booking_declined', [
                '[NAME]' => $booking->name,
                '[DATE]' => $booking->preferred_date?->format('M d, Y') ?? '',
                '[REASON]' => $reason ?: 'we could not fit you in',
            ]);
            if ($message) {
                app(SmsService::class)->send($booking->phone, $message, null, 'online_booking_declined');
            }
        } catch (\Throwable $e) {
            Log::warning('Online booking decline message failed.', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }
    }

    private function preferredDate($value): Carbon
    {
        try {
            $date = $value ? Carbon::parse($value)->startOfDay() : null;
        } catch (\Throwable) {
            $date = null;
        }

        return $date && $date->gte(today()) ? $date : today()->addDay();
    }

    private function samePhone(?string $a, ?string $b): bool
    {
        $a = $this->phoneTail((string) $a);

        return strlen($a) >= 7 && $a === $this->phoneTail((string) $b);
    }

    /** Last nine digits: the same number whether written 0551234567 or +233 55 123 4567. */
    private function phoneTail(string $phone): string
    {
        return substr(PhoneNumber::normalize($phone), -9);
    }
}
