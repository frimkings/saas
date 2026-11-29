<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\OnlineBooking;
use App\Services\OnlineBookingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * For a clinic's own website form: posts a booking request with the branch's booking key
 * (Appointments → Settings shows it). Requests wait under Appointments → Online requests.
 */
class PublicBookingController extends Controller
{
    public function store(Request $request, OnlineBookingService $bookings): JsonResponse
    {
        $bookingKey = (string) ($request->header('X-Clinic-Booking-Key') ?: $request->input('booking_key'));
        $branch = $bookingKey === '' ? null : Branch::query()->where('public_booking_key', $bookingKey)->where('is_active', true)->first();
        abort_unless($branch, 404);
        if (! $branch->online_booking_enabled || ! $bookings->enter($branch)) {
            return response()->json(['success' => false, 'message' => 'This clinic is not accepting online bookings at the moment. Please call the clinic directly.'], 503);
        }

        $validated = $request->validate([
            'booking_key' => 'nullable|string|max:64',
            'name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:50', 'regex:/^[0-9+()\s-]{9,}$/'],
            'email' => 'nullable|email|max:255',
            'gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'dob' => 'nullable|date|before:today',
            'service' => 'nullable|string|max:255',
            'preferred_date' => 'nullable|date',
            'preferred_time' => ['nullable', Rule::in(array_keys(OnlineBooking::TIMES))],
            'notes' => 'nullable|string|max:1000',
        ]);

        $booking = $bookings->receive($branch, $validated, 'website');

        return response()->json([
            'success' => true,
            'message' => 'Online booking request received successfully!',
            'data' => [
                'booking_id' => $booking->id,
                'uuid' => $booking->uuid,
                'name' => $booking->name,
                'phone' => $booking->phone,
                'service' => $booking->service,
                'preferred_date' => $booking->preferred_date->toDateTimeString(),
                'status' => $booking->status,
            ],
        ], 201);
    }

    /** Confirm a request on its preferred day (staff of its branch, signed in through the API). */
    public function convert(Request $request, string $booking, OnlineBookingService $bookings): JsonResponse
    {
        $booking = OnlineBooking::withoutGlobalScopes()
            ->where(fn ($query) => $query->where('id', $booking)->orWhere('uuid', $booking))
            ->firstOrFail();
        $branch = Branch::findOrFail($booking->branch_id);
        $clinic = $branch->clinic()->where('status', 'active')->firstOrFail();
        $authorized = $request->user()->branches()->whereKey($branch->id)
            ->wherePivot('status', 'active')->exists();
        abort_unless($authorized, 403);
        $branchIds = $request->user()->branches()->where('branches.clinic_id', $clinic->id)
            ->wherePivot('status', 'active')->pluck('branches.id')->map(fn ($id) => (int) $id)->all();
        app(TenantContext::class)->set($request->user(), $clinic, $branch, $branchIds);
        app(\App\Services\ClinicAccessService::class)->assertWritable('appointments');

        if ($booking->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'This booking request has already been handled.'], 422);
        }
        $match = $bookings->matchingPatients($booking)->first();
        [$appointment] = $bookings->confirm($booking, $request->user(), [
            'patient_id' => $match?->id,
            'scheduled_at' => $booking->preferred_date->copy()->setTime($booking->preferred_time === 'afternoon' ? 14 : 9, 0),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Online booking confirmed.',
            'data' => [
                'patient_id' => $appointment->patient_id,
                'pxnumber' => $appointment->patient->pxnumber,
                'appointment_id' => $appointment->id,
            ],
        ]);
    }
}
