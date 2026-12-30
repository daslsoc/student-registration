<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * OPS-17: Content-Security-Policy, report-only by default.
 */
class CspHeaderTest extends TestCase
{
    private function nonceFrom(string $policy): string
    {
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9]+)'/", $policy);
        preg_match("/'nonce-([A-Za-z0-9]+)'/", $policy, $m);

        return $m[1];
    }

    public function test_report_only_header_is_sent_by_default_and_nothing_enforces(): void
    {
        $response = $this->get('/registration');

        $response->assertHeader('Content-Security-Policy-Report-Only');
        $response->assertHeaderMissing('Content-Security-Policy');
        $response->assertHeader('Reporting-Endpoints', 'csp="http://localhost/csp-report"');

        $policy = $response->headers->get('Content-Security-Policy-Report-Only');
        foreach (["default-src 'self'", "style-src 'self' 'unsafe-inline'", "frame-ancestors 'none'", "base-uri 'self'", "object-src 'none'", 'report-uri /csp-report', 'report-to csp'] as $part) {
            $this->assertStringContainsString($part, $policy);
        }
    }

    public function test_enforce_mode_sends_only_the_enforcing_header(): void
    {
        config(['csp.mode' => 'enforce']);

        $response = $this->get('/registration');

        $response->assertHeader('Content-Security-Policy');
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_disabled_sends_no_policy(): void
    {
        config(['csp.enabled' => false]);

        $response = $this->get('/registration');

        $response->assertHeaderMissing('Content-Security-Policy');
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
        $response->assertHeaderMissing('Reporting-Endpoints');
    }

    public function test_existing_security_headers_are_kept(): void
    {
        $this->get('/registration')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_header_nonce_matches_inline_script_and_vite_tag(): void
    {
        config(['custom.tracking.google_analytics_id' => 'G-TESTID123']);

        $response = $this->get('/guidelines');
        $nonce = $this->nonceFrom($response->headers->get('Content-Security-Policy-Report-Only'));

        $html = $response->getContent();
        $this->assertStringContainsString('<script nonce="'.$nonce.'">', $html);
        $this->assertMatchesRegularExpression('#<script[^>]*type="module"[^>]*nonce="'.$nonce.'"|<script[^>]*nonce="'.$nonce.'"[^>]*type="module"#', $html);
    }

    public function test_every_inline_script_in_the_views_carries_a_nonce(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all('/<script(?![^>]*\bsrc=)[^>]*>/i', file_get_contents($file->getPathname()), $m);
            foreach ($m[0] as $tag) {
                $this->assertStringContainsString('nonce="{{ Vite::cspNonce() }}"', $tag, $file->getPathname().' has an inline <script> without a nonce');
            }
        }
    }

    public function test_nonce_differs_per_request(): void
    {
        $a = $this->nonceFrom($this->get('/registration')->headers->get('Content-Security-Policy-Report-Only'));
        $b = $this->nonceFrom($this->get('/registration')->headers->get('Content-Security-Policy-Report-Only'));

        $this->assertNotSame($a, $b);
    }

    public function test_app_extras_google_analytics_and_stripe_checkout(): void
    {
        $policy = $this->get('/registration')->headers->get('Content-Security-Policy-Report-Only');

        $this->assertMatchesRegularExpression('/script-src [^;]*https:\/\/www\.googletagmanager\.com/', $policy);
        $this->assertMatchesRegularExpression('/connect-src [^;]*https:\/\/\*\.google-analytics\.com [^;]*https:\/\/\*\.analytics\.google\.com [^;]*https:\/\/www\.googletagmanager\.com/', $policy);
        $this->assertMatchesRegularExpression('/img-src [^;]*https:\/\/\*\.google-analytics\.com/', $policy);
        $this->assertMatchesRegularExpression("/form-action 'self' https:\/\/checkout\.stripe\.com/", $policy);
    }

    public function test_extra_sources_come_from_config(): void
    {
        config(['csp.extra.font-src' => ['https://fonts.example.test']]);

        $policy = $this->get('/registration')->headers->get('Content-Security-Policy-Report-Only');

        $this->assertStringContainsString("font-src 'self' data: https://fonts.example.test", $policy);
    }
}
