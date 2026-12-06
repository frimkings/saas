<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Browser security headers on every response (security review 2026-12-06). */
class SecurityHeadersTest extends TestCase
{
    public function test_pages_send_the_security_headers_and_a_content_security_policy(): void
    {
        $response = $this->get('/login');

        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-XSS-Protection', '0')
            ->assertHeaderMissing('X-Powered-By');
        $csp = $response->headers->get('Content-Security-Policy');
        foreach (["object-src 'none'", "base-uri 'self'", "form-action 'self'", "frame-ancestors 'self'", "connect-src 'self'"] as $rule) {
            $this->assertStringContainsString($rule, $csp);
        }
    }

    public function test_redirects_and_missing_pages_carry_the_headers_too(): void
    {
        $this->get('/')->assertRedirect()->assertHeader('Content-Security-Policy');
        $this->get('/no-such-page-'.uniqid())->assertNotFound()->assertHeader('Content-Security-Policy');
    }

    public function test_hsts_only_on_https_in_production(): void
    {
        $this->get('/login')->assertHeaderMissing('Strict-Transport-Security');

        $this->app['env'] = 'production';
        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}
