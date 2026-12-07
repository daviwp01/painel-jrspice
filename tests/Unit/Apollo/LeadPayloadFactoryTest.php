<?php

declare(strict_types=1);

namespace Tests\Unit\Apollo;

use App\Models\Client;
use App\Models\User;
use App\Services\Apollo\LeadPayloadFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadPayloadFactoryTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        $exporter = Client::firstOrCreate(['name' => 'Payload Co', 'type' => 'exporter'], ['country' => 'Brazil']);

        return User::factory()->create(array_merge([
            'name' => 'Maria Teste Silva',
            'email' => 'maria@empresa.com.br',
            'phone' => '(11) 98888-7777',
            'phone_country_code' => '+55',
            'company_name' => 'Alimentos Fortes',
            'cargo' => 'Gerente de Compras',
            'import_experience' => 'Sim, importamos diretamente com o fornecedor',
            'import_volume' => 'Contêiner cheio, com frequência',
            'decision_role' => 'Decido a compra',
            'form_source' => 'system',
            'client_id' => $exporter->id,
        ], $overrides));
    }

    public function test_maps_standard_fields_and_splits_the_name(): void
    {
        $payload = (new LeadPayloadFactory())->make($this->makeUser());

        $this->assertSame('Maria', $payload['first_name']);
        $this->assertSame('Teste Silva', $payload['last_name']);
        $this->assertSame('maria@empresa.com.br', $payload['email']);
        $this->assertSame('+5511988887777', $payload['mobile_phone']);
        $this->assertSame('Alimentos Fortes', $payload['organization_name']);
        $this->assertSame('Gerente de Compras', $payload['title']);
    }

    public function test_single_word_name_leaves_last_name_out(): void
    {
        $payload = (new LeadPayloadFactory())->make($this->makeUser(['name' => 'Madonna']));

        $this->assertSame('Madonna', $payload['first_name']);
        $this->assertArrayNotHasKey('last_name', $payload);
    }

    public function test_sends_only_configured_non_empty_custom_fields(): void
    {
        $user = $this->makeUser([
            'utm_source' => 'teste',
            'utm_campaign' => 'campanha',
            'feira' => null,
        ]);

        $payload = (new LeadPayloadFactory())->make($user);
        $custom = $payload['typed_custom_fields'];

        $this->assertArrayHasKey(config('apollo.custom_fields.form_source'), $custom);
        $this->assertSame('system', $custom[config('apollo.custom_fields.form_source')]);
        $this->assertSame('Sim, importamos diretamente com o fornecedor', $custom[config('apollo.custom_fields.import_experience')]);
        $this->assertSame('50', $custom[config('apollo.custom_fields.score')]);
        $this->assertSame('A', $custom[config('apollo.custom_fields.faixa')]);
        $this->assertSame('teste', $custom[config('apollo.custom_fields.utm_source')]);
        $this->assertSame('campanha', $custom[config('apollo.custom_fields.utm_campaign')]);

        // Campos vazios não são enviados.
        $this->assertArrayNotHasKey(config('apollo.custom_fields.feira'), $custom);
        $this->assertArrayNotHasKey(config('apollo.custom_fields.utm_medium'), $custom);
        $this->assertArrayNotHasKey(config('apollo.custom_fields.gclid'), $custom);
    }

    public function test_never_leaks_secrets_or_recaptcha_into_the_payload(): void
    {
        $payload = (new LeadPayloadFactory())->make($this->makeUser());

        $encoded = json_encode($payload);

        $this->assertStringNotContainsString('password', $encoded);
        $this->assertStringNotContainsString('g_recaptcha', $encoded);
        $this->assertStringNotContainsString('form_token', $encoded);
        $this->assertStringNotContainsString('honeypot', $encoded);
        $this->assertArrayNotHasKey('password', $payload);
        $this->assertArrayNotHasKey('g_recaptcha', $payload);
    }

    public function test_terms_acceptance_date_and_feira_reach_the_custom_fields(): void
    {
        $user = $this->makeUser([
            'terms_accepted_at' => now()->setTime(14, 30),
            'form_source' => 'events',
            'feira' => 'Food Show São Paulo',
        ]);

        $custom = (new LeadPayloadFactory())->make($user)['typed_custom_fields'];

        $this->assertSame(
            now()->setTime(14, 30)->format('Y-m-d H:i:s'),
            $custom[config('apollo.custom_fields.terms_accepted_at')],
        );
        $this->assertSame('events', $custom[config('apollo.custom_fields.form_source')]);
        $this->assertSame('Food Show São Paulo', $custom[config('apollo.custom_fields.feira')]);
    }
}
