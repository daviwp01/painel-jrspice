<?php

declare(strict_types=1);

namespace Tests\Feature\Apollo;

use App\Exceptions\Apollo\ApolloException;
use App\Jobs\SendLeadToApolloJob;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SendLeadToApolloJobTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://api.apollo.io/api/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('apollo.api_key', 'test-key');
        config()->set('apollo.base_url', self::BASE);
        config()->set('apollo.send_email_from_email_account_id', 'mailbox-123');
    }

    private function makeUser(array $overrides = []): User
    {
        $exporter = Client::firstOrCreate(['name' => 'Apollo Co', 'type' => 'exporter'], ['country' => 'Brazil']);

        return User::factory()->create(array_merge([
            'name' => 'Lead Teste',
            'email' => 'lead@empresa.com.br',
            'phone' => '(11) 98888-7777',
            'phone_country_code' => '+55',
            'company_name' => 'Alimentos Fortes',
            'cargo' => 'Compras',
            'import_experience' => 'Sim, importamos diretamente com o fornecedor',
            'import_volume' => 'Contêiner cheio, com frequência',
            'decision_role' => 'Decido a compra',
            'form_source' => 'system',
            'client_id' => $exporter->id,
        ], $overrides));
    }

    public function test_new_lead_is_created_and_added_to_welcome_and_faixa_a_sequences(): void
    {
        Http::fake([
            self::BASE.'/contacts/search' => Http::response(['contacts' => []]),
            self::BASE.'/contacts' => Http::response(['contact' => ['id' => 'contact-1']]),
            self::BASE.'/emailer_campaigns/*/add_contact_ids*' => Http::response(['contacts' => []]),
        ]);

        (new SendLeadToApolloJob($this->makeUser()->id))->handle(
            app(\App\Services\Apollo\ApolloClient::class),
            app(\App\Services\Apollo\LeadPayloadFactory::class),
        );

        Http::assertSent(function ($request): bool {
            return $request->url() === self::BASE.'/contacts/search'
                && $request->hasHeader('X-Api-Key', 'test-key');
        });

        Http::assertSent(function ($request): bool {
            return $request->method() === 'POST'
                && $request->url() === self::BASE.'/contacts'
                && str_contains($request['email'], 'lead@empresa.com.br');
        });

        // Faixa A → Boas-vindas + Inbound Site | Faixa A
        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/emailer_campaigns/'.config('apollo.sequences.welcome').'/add_contact_ids')
                && str_contains($request->url(), 'send_email_from_email_account_id=mailbox-123')
                && str_contains($request->url(), 'sequence_active_in_other_campaigns=true')
                && str_contains($request->url(), 'contact_ids');
        });
        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/emailer_campaigns/'.config('apollo.sequences.inbound_a').'/add_contact_ids');
        });
        Http::assertSentCount(4); // search + create + 2 sequências
    }

    public function test_existing_contact_is_updated_instead_of_created(): void
    {
        Http::fake([
            self::BASE.'/contacts/search' => Http::response([
                'contacts' => [['id' => 'contact-9', 'email' => 'LEAD@empresa.com.br']],
            ]),
            self::BASE.'/contacts/*' => Http::response(['contact' => ['id' => 'contact-9']]),
            self::BASE.'/emailer_campaigns/*/add_contact_ids*' => Http::response(['contacts' => []]),
        ]);

        (new SendLeadToApolloJob($this->makeUser()->id))->handle(
            app(\App\Services\Apollo\ApolloClient::class),
            app(\App\Services\Apollo\LeadPayloadFactory::class),
        );

        Http::assertSent(function ($request): bool {
            return $request->method() === 'PATCH'
                && str_ends_with($request->url(), '/contacts/contact-9');
        });
        Http::assertSentCount(4); // search + update + 2 sequências
    }

    public function test_events_lead_goes_only_to_the_post_fair_sequence(): void
    {
        Http::fake([
            self::BASE.'/contacts/search' => Http::response(['contacts' => []]),
            self::BASE.'/contacts' => Http::response(['contact' => ['id' => 'contact-2']]),
            self::BASE.'/emailer_campaigns/*/add_contact_ids*' => Http::response(['contacts' => []]),
        ]);

        $user = $this->makeUser([
            'form_source' => 'events',
            'feira' => 'Food Show',
        ]);

        (new SendLeadToApolloJob($user->id))->handle(
            app(\App\Services\Apollo\ApolloClient::class),
            app(\App\Services\Apollo\LeadPayloadFactory::class),
        );

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/emailer_campaigns/'.config('apollo.sequences.post_fair').'/add_contact_ids');
        });
        Http::assertSentCount(3); // search + create + Pós-Feira (nada de Boas-vindas/Inbound)
    }

    public function test_faixa_c_lead_only_receives_the_welcome_sequence(): void
    {
        Http::fake([
            self::BASE.'/contacts/search' => Http::response(['contacts' => []]),
            self::BASE.'/contacts' => Http::response(['contact' => ['id' => 'contact-3']]),
            self::BASE.'/emailer_campaigns/*/add_contact_ids*' => Http::response(['contacts' => []]),
        ]);

        $user = $this->makeUser([
            'import_volume' => 'Menos de um contêiner',
            'decision_role' => 'Outro',
        ]);

        (new SendLeadToApolloJob($user->id))->handle(
            app(\App\Services\Apollo\ApolloClient::class),
            app(\App\Services\Apollo\LeadPayloadFactory::class),
        );

        Http::assertSentCount(3); // search + create + Boas-vindas (nada de Inbound)
        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), config('apollo.sequences.welcome'));
        });
    }

    public function test_sequences_are_skipped_until_the_mailbox_is_configured(): void
    {
        config()->set('apollo.send_email_from_email_account_id', '');

        Http::fake([
            self::BASE.'/contacts/search' => Http::response(['contacts' => []]),
            self::BASE.'/contacts' => Http::response(['contact' => ['id' => 'contact-4']]),
        ]);

        (new SendLeadToApolloJob($this->makeUser()->id))->handle(
            app(\App\Services\Apollo\ApolloClient::class),
            app(\App\Services\Apollo\LeadPayloadFactory::class),
        );

        Http::assertSentCount(2); // search + create, sem sequências
    }

    public function test_apollo_failure_is_raised_so_the_job_retries(): void
    {
        Http::fake([
            self::BASE.'/contacts/search' => Http::response(['contacts' => []]),
            self::BASE.'/contacts' => Http::response(['error' => 'boom'], 500),
        ]);

        $this->expectException(ApolloException::class);

        (new SendLeadToApolloJob($this->makeUser()->id))->handle(
            app(\App\Services\Apollo\ApolloClient::class),
            app(\App\Services\Apollo\LeadPayloadFactory::class),
        );
    }

    public function test_job_skips_cleanly_without_api_key(): void
    {
        config()->set('apollo.api_key', '');

        Http::fake();

        (new SendLeadToApolloJob($this->makeUser()->id))->handle(
            app(\App\Services\Apollo\ApolloClient::class),
            app(\App\Services\Apollo\LeadPayloadFactory::class),
        );

        Http::assertNothingSent();
    }
}
