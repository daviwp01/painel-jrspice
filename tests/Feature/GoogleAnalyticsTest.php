<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoogleAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_page_renders_the_ga4_snippet_when_configured(): void
    {
        config()->set('app.ga4_measurement_id', 'G-TEST12345');

        $response = $this->get('/system');

        $response->assertOk();
        $response->assertSee('googletagmanager.com/gtag/js?id=G-TEST12345', false);
        $response->assertSee("gtag('config', 'G-TEST12345')", false);
    }

    public function test_system_page_has_no_ga4_snippet_by_default(): void
    {
        config()->set('app.ga4_measurement_id', '');

        $response = $this->get('/system');

        $response->assertOk();
        $response->assertDontSee('gtag/js?id=', false);
        $response->assertDontSee("gtag('config'", false);
    }

    public function test_register_page_renders_the_ga4_snippet_when_configured(): void
    {
        config()->set('app.ga4_measurement_id', 'G-TEST12345');

        $response = $this->get('/register');

        $response->assertOk();
        $response->assertSee('googletagmanager.com/gtag/js?id=G-TEST12345', false);
    }

    public function test_embed_csp_allows_ga4_hosts_only_when_configured(): void
    {
        config()->set('app.ga4_measurement_id', 'G-TEST12345');

        $withGa = $this->get('/system');
        $withGa->assertOk();
        $csp = $withGa->headers->get('Content-Security-Policy') ?? '';
        $this->assertStringContainsString('https://www.google-analytics.com', $csp);
        $this->assertStringContainsString('https://*.google-analytics.com', $csp);

        config()->set('app.ga4_measurement_id', '');

        $withoutGa = $this->get('/system');
        $withoutGa->assertOk();
        $cspWithout = $withoutGa->headers->get('Content-Security-Policy') ?? '';
        $this->assertStringNotContainsString('google-analytics.com', $cspWithout);
        $this->assertStringContainsString('googletagmanager.com', $cspWithout);
    }
}
