<?php

namespace App\Http\Middleware;

use App\Support\OpticalAccess;
use Closure;
use Illuminate\Http\Request;

/** Optical screens by role (App\Support\OpticalAccess): staff open only the screens their role covers. */
class EnsureOpticalAccess
{
    public function handle(Request $request, Closure $next): mixed
    {
        $route = $request->route()?->getName();
        if ($route && str_starts_with($route, 'optical.')) {
            // A clinic branch without the optical shop: its glasses go to the lab branch from Spectacle Orders.
            if ($lab = app(\App\Services\Optical\BranchLabService::class)->hereHasNoOptical()) {
                $here = app(\App\Support\Tenancy\TenantContext::class)->branch()?->name;
                $home = app(\App\Support\Tenancy\RoleDashboardResolver::class)->routeName($request->user());
                return redirect()->route(str_starts_with($home, 'optical.') ? 'user.profile' : $home)->with('warning', "{$here} has no optical shop. Its glasses are made at the {$lab->name} lab: send them from Spectacle Orders, or switch to the {$lab->name} branch.");
            }
            abort_unless(OpticalAccess::can($request->user(), $route), 403, 'Your role does not include this optical screen. Ask a manager if you need it.');
        }

        return $next($request);
    }
}
