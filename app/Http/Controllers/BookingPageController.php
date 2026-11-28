<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\OnlineBooking;
use App\Models\Setting;
use App\Services\OnlineBookingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rule;

/**
 * A clinic's public booking page: at /book/{clinic} on our address, or at the root of the clinic's
 * own domain (ServeClinicBookingDomain). It needs no session, so it works on any domain: errors
 * are shown on the same response, and bots are kept out by a hidden field, a minimum fill time
 * and a limit per visitor.
 */
class BookingPageController extends Controller
{
    /** Requests one visitor may send per hour. */
    public const PER_HOUR = 5;

    /** People take longer than this to fill the form; scripts don't. */
    private const MIN_SECONDS = 3;

    public function __construct(private OnlineBookingService $bookings) {}

    public function show(Request $request, string $clinic)
    {
        return $this->page($request, $this->clinic($clinic));
    }

    public function store(Request $request, string $clinic)
    {
        return $this->submit($request, $this->clinic($clinic));
    }

    /** The page for a clinic already found (by slug, or by its own domain). */
    public function page(Request $request, Clinic $clinic, ?MessageBag $errors = null, int $status = 200)
    {
        // After sending, the browser comes back here with ?sent=<request uuid> (so a refresh
        // doesn't send again). Only a recent request of this clinic is shown.
        $sent = $request->isMethod('get') && is_string($request->query('sent'))
            ? OnlineBooking::withoutGlobalScopes()->with('branch')->where('clinic_id', $clinic->id)
                ->where('uuid', $request->query('sent'))->where('updated_at', '>=', now()->subHour())->first()
            : null;
        $branches = $this->bookings->bookableBranches($clinic);
        $branchId = (int) $request->input('branch', $request->query('branch', 0));
        $branch = $branches->firstWhere('id', $branchId) ?? ($branches->count() === 1 ? $branches->first() : null);
        $look = $this->look($branch ?? $branches->first());
        app(TenantContext::class)->clear();

        return response()->view('booking.show', [
            'clinic' => $clinic,
            'clinicName' => $look['name'] ?: $clinic->name,
            'logo' => $look['logo'],
            'branches' => $branches,
            'branch' => $branch,
            'sent' => $sent,
            'errors' => (new ViewErrorBag)->put('default', $errors ?? new MessageBag),
            'old' => $errors ? $request->except(['started', 'website']) : [],
            'started' => Crypt::encryptString((string) now()->timestamp),
            'action' => $request->url(),
            'services' => OnlineBooking::SERVICES,
            'times' => OnlineBooking::TIMES,
        ], $status)->header('X-Robots-Tag', 'noindex');
    }

    public function submit(Request $request, Clinic $clinic)
    {
        $branches = $this->bookings->bookableBranches($clinic);
        app(TenantContext::class)->clear();
        if ($branches->isEmpty()) {
            return $this->page($request, $clinic);
        }

        $limiter = 'booking:'.$clinic->id.':'.$request->ip();
        if (RateLimiter::tooManyAttempts($limiter, self::PER_HOUR)) {
            return $this->page($request, $clinic, new MessageBag(['form' => 'Too many requests from this device. Please call the clinic instead.']), status: 429);
        }

        $validator = Validator::make($request->all(), [
            'branch' => ['required', Rule::in($branches->pluck('id')->all())],
            'name' => 'required|string|min:3|max:120',
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+()\s-]{9,}$/'],
            'email' => 'nullable|email|max:150',
            'gender' => ['required', Rule::in(['Male', 'Female'])],
            'dob' => 'nullable|date|before:today|after:1900-01-01',
            'service' => ['required', Rule::in(OnlineBooking::SERVICES)],
            'preferred_date' => 'required|date|after_or_equal:today|before_or_equal:'.today()->addDays(90)->toDateString(),
            'preferred_time' => ['required', Rule::in(array_keys(OnlineBooking::TIMES))],
            'notes' => 'nullable|string|max:500',
        ], [
            'branch.required' => 'Choose the branch you want to visit.',
            'phone.regex' => 'Enter a phone number the clinic can call.',
            'preferred_date.after_or_equal' => 'Choose today or a later day.',
            'preferred_date.before_or_equal' => 'Choose a day within the next three months.',
        ], ['dob' => 'date of birth', 'preferred_date' => 'day', 'preferred_time' => 'time of day']);

        if ($validator->fails()) {
            return $this->page($request, $clinic, $validator->errors(), status: 422);
        }
        if ($this->looksAutomated($request)) {
            RateLimiter::hit($limiter, 3600);

            return $this->page($request, $clinic, new MessageBag(['form' => 'Something went wrong. Please try again.']), status: 422);
        }

        RateLimiter::hit($limiter, 3600);
        $branch = $branches->firstWhere('id', (int) $request->input('branch'));
        if (! $this->bookings->enter($branch)) {
            app(TenantContext::class)->clear();

            return $this->page($request, $clinic);
        }
        $booking = $this->bookings->receive($branch, $validator->validated(), 'page');
        app(TenantContext::class)->clear();

        // Post/Redirect/Get: a refresh of the thank-you page must not send the request again.
        return redirect()->to($request->url().'?sent='.$booking->uuid, 303);
    }

    private function clinic(string $slug): Clinic
    {
        abort_unless(config('tenancy.enabled'), 404);

        return Clinic::where('slug', $slug)->where('status', 'active')->firstOrFail();
    }

    /** Hidden "website" field filled in, or the form sent back faster than a person could fill it. */
    private function looksAutomated(Request $request): bool
    {
        if (filled($request->input('website'))) {
            return true;
        }
        try {
            $started = (int) Crypt::decryptString((string) $request->input('started'));
        } catch (\Throwable) {
            return true;
        }

        return now()->timestamp - $started < self::MIN_SECONDS;
    }

    /** The clinic's name and logo from its settings (read inside the branch context). */
    private function look($branch): array
    {
        if (! $branch || ! $this->bookings->enter($branch)) {
            return ['name' => null, 'logo' => null];
        }
        $settings = Setting::getSettings();
        $path = $settings->logoPath();
        $logo = null;
        if ($path) {
            try {
                $logo = Storage::disk('public')->url($path);
            } catch (\Throwable) {
                $logo = null;
            }
        }

        return ['name' => $settings->clinic_name, 'logo' => $logo];
    }
}
