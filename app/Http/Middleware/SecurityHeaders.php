<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Browser security headers on every response (security review 2026-12-06).
 *
 * The Content-Security-Policy still allows inline and eval'd script, because the pages, Livewire and Alpine
 * rely on them. What it does stop: scripts, styles and fonts from any site not listed below (so injected
 * markup cannot pull in an attacker's script), sending data anywhere but this app (connect-src, form-action),
 * plugins, <base> hijacking and framing by other sites. Add a host here before a page loads anything new
 * from it (tests/Feature/SecurityHeadersTest.php).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        // The old XSS auditor is gone from browsers and could be abused; 0 is the current advice.
        $response->headers->set('X-XSS-Protection', '0');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        // A policy cannot name an IPv6 address (browsers drop it), so with Vite on [::1] it would block every
        // script and style. Local development only: leave the policy off rather than break the pages.
        if (! str_contains((string) $this->viteDevServer(), '[')) {
            $response->headers->set('Content-Security-Policy', $this->policy());
        }
        $response->headers->remove('X-Powered-By');
        header_remove('X-Powered-By');

        // HTTPS only, and only where it is the real site: browsers then refuse plain HTTP for a year.
        // No includeSubDomains: clinics' own booking domains may have other subdomains we do not run.
        if ($request->isSecure() && app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }

    private function policy(): string
    {
        $dev = $this->viteDevServer();
        $devWs = $dev ? preg_replace('#^http#', 'ws', $dev) : null;

        $sources = [
            'default-src' => ["'self'"],
            'script-src' => ["'self'", "'unsafe-inline'", "'unsafe-eval'", $dev],
            'style-src' => ["'self'", "'unsafe-inline'", 'https://fonts.googleapis.com', $dev],
            'font-src' => ["'self'", 'data:', 'https://fonts.gstatic.com', $dev],
            'img-src' => ["'self'", 'data:', 'blob:', 'https:'],
            'media-src' => ["'self'", 'https://assets.mixkit.co'],
            'connect-src' => ["'self'", $dev, $devWs],
            'frame-src' => ["'self'", 'blob:'],
            'worker-src' => ["'self'", 'blob:'],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'self'"],
        ];

        return collect($sources)
            ->map(fn (array $values, string $directive) => $directive.' '.implode(' ', array_filter($values)))
            ->implode('; ');
    }

    /** Local development with `npm run dev`: Vite serves scripts from its own port. */
    private function viteDevServer(): ?string
    {
        if (app()->environment('production')) {
            return null;
        }
        $hot = public_path('hot');
        $url = is_file($hot) ? trim((string) file_get_contents($hot)) : '';

        return preg_match('#^https?://[^/\s]+#', $url, $m) ? $m[0] : null;
    }
}
