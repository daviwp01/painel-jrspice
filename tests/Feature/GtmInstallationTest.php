<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Critério de aceite da InsideOut: o Preview do GTM conecta em
 * xvision.xpice.pt e na página do formulário de cadastro padrão — ou seja,
 * o contêiner GTM-5BTMPRFS precisa estar em todas as páginas públicas.
 *
 * A tag do GA4/Google Ads e o Pixel da Meta são configurados DENTRO do
 * GTM pela InsideOut; o projeto não injeta gtag.js diretamente.
 */
class GtmInstallationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // O snippet só é emitido em produção — simula o ambiente real.
        $this->app['env'] = 'production';
    }

    public function test_gtm_snippet_is_installed_on_every_public_page(): void
    {
        foreach (['/login', '/register', '/system', '/events', '/privacidade', '/termos'] as $path) {
            $response = $this->get($path);

            $response->assertOk();
            $this->assertGtmInstalled($response, $path);
        }
    }

    public function test_gtm_snippet_is_installed_on_the_404_page(): void
    {
        $response = $this->get('/pagina-que-nao-existe-'.uniqid());

        $response->assertNotFound();
        $this->assertGtmInstalled($response, '404');
    }

    public function test_project_does_not_inject_gtag_directly(): void
    {
        // GA4/Google Ads ficam dentro do GTM (configuração da InsideOut) —
        // um gtag.js direto duplicaria os hits.
        foreach (['/login', '/register', '/system'] as $path) {
            $this->get($path)->assertDontSee('gtag/js?id=', false);
        }
    }

    private function assertGtmInstalled(TestResponse $response, string $path): void
    {
        $response->assertSee('gtm.start', false, "bootstrap do GTM ausente em {$path}");
        $response->assertSee("'GTM-5BTMPRFS'", false, "ID do contêiner ausente em {$path}");
        $response->assertSee('ns.html?id=GTM-5BTMPRFS', false, "noscript do GTM ausente em {$path}");
    }
}
