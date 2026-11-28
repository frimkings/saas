<?php

namespace App\Http\Middleware;

use App\Http\Controllers\BookingPageController;
use App\Models\Clinic;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A clinic's own domain (Clinic::domain, e.g. book.theirclinic.com) shows only its booking page.
 * Runs before routing and sessions: on such a domain "/" is the booking page, and every other
 * address goes back to it, so staff screens never open on a clinic's domain. Requests to our own
 * address pass straight through.
 */
class ServeClinicBookingDomain
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('tenancy.enabled')) {
            return $next($request);
        }
        $host = strtolower($request->getHost());
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($host === '' || $host === $appHost || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return $next($request);
        }

        $clinic = Clinic::where('domain', $host)->where('status', 'active')->first();
        if (! $clinic) {
            return $next($request);
        }

        $pages = app(BookingPageController::class);
        if ($request->path() !== '/') {
            return redirect('/');
        }

        return $request->isMethod('post') ? $pages->submit($request, $clinic) : $pages->page($request, $clinic);
    }
}
