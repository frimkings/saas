<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Browser security headers on every response (security review 2026-12-06). */
class SecurityHeadersTest extends TestCase
{
    private string $public;

    /** A public folder of its own, so a running `npm run dev` (public/hot) does not change the results. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->public = sys_get_temp_dir().'/csp-public-'.uniqid();
        mkdir($this->public);
        $this->app->usePublicPath($this->public);
    }

    protected function tearDown(): void
    {
        @unlink($this->public.'/hot');
        @rmdir($this->public);
        parent::tearDown();
    }

    public function test_the_vite_dev_server_is_allowed_on_ipv4_and_the_policy_is_left_off_on_ipv6(): void
    {
        file_put_contents($this->public.'/hot', 'http://127.0.0.1:5173');
        $csp = $this->get('/login')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('http://127.0.0.1:5173', $csp);
        $this->assertStringContainsString('ws://127.0.0.1:5173', $csp);

        // Browsers drop an IPv6 address from the policy and then block every Vite asset.
        file_put_contents($this->public.'/hot', 'http://[::1]:5173');
        $this->get('/login')->assertHeaderMissing('Content-Security-Policy')->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $this->app['env'] = 'production';
        $this->get('/login')->assertHeader('Content-Security-Policy');
    }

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
