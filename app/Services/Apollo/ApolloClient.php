<?php

declare(strict_types=1);

namespace App\Services\Apollo;

use App\Exceptions\Apollo\ApolloException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente REST do Apollo (api.apollo.io/api/v1) autenticado por X-Api-Key.
 *
 * Caminhos confirmados contra a OpenAPI oficial e a própria API:
 *   POST   /contacts/search                       (q_keywords + match exato)
 *   POST   /contacts                              (create)
 *   PATCH  /contacts/{id}                         (update)
 *   POST   /emailer_campaigns/{id}/add_contact_ids (query string)
 *
 * Toda resposta vira log (código + id do contato, conforme combinado com o
 * time de vendas); qualquer não-2xx lança ApolloException para o job retentar.
 */
final class ApolloClient
{
    /**
     * @return string|null  id do contato existente com este e-mail
     */
    public function searchIdByEmail(string $email): ?string
    {
        $response = $this->request()->post($this->url('/contacts/search'), [
            'q_keywords' => $email,
            'per_page' => 25,
        ]);

        $this->guard('contacts.search', $response);

        foreach ((array) $response->json('contacts', []) as $contact) {
            $found = (string) ($contact['email'] ?? '');

            if ($found !== '' && strcasecmp($found, $email) === 0) {
                return (string) $contact['id'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createContact(array $payload): string
    {
        $response = $this->request()->post($this->url('/contacts'), $payload);

        $this->guard('contacts.create', $response);

        $contactId = (string) $response->json('contact.id', '');

        Log::info('apollo.contact.created', [
            'contact_id' => $contactId,
            'email' => (string) ($payload['email'] ?? ''),
            'http_status' => $response->status(),
            'custom_field_errors' => $response->json('contact.custom_field_errors') ?? $response->json('custom_field_errors'),
        ]);

        if ($contactId === '') {
            throw new ApolloException('contacts.create sem id no corpo', $response->status(), $response->body());
        }

        return $contactId;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function updateContact(string $contactId, array $payload): void
    {
        $response = $this->request()->patch($this->url('/contacts/'.$contactId), $payload);

        $this->guard('contacts.update', $response);

        Log::info('apollo.contact.updated', [
            'contact_id' => $contactId,
            'email' => (string) ($payload['email'] ?? ''),
            'http_status' => $response->status(),
            'custom_field_errors' => $response->json('contact.custom_field_errors') ?? $response->json('custom_field_errors'),
        ]);
    }

    public function addToSequence(string $contactId, string $sequenceId): void
    {
        $accountId = (string) config('apollo.send_email_from_email_account_id', '');

        if ($accountId === '') {
            Log::warning('apollo.sequence.skipped', [
                'contact_id' => $contactId,
                'sequence_id' => $sequenceId,
                'reason' => 'send_email_from_email_account_id não configurado',
            ]);

            return;
        }

        $query = http_build_query([
            'emailer_campaign_id' => $sequenceId,
            'contact_ids[]' => $contactId,
            'send_email_from_email_account_id' => $accountId,
            'sequence_active_in_other_campaigns' => 'true',
        ]);

        $response = $this->request()->post(
            $this->url("/emailer_campaigns/{$sequenceId}/add_contact_ids?{$query}")
        );

        $this->guard('emailer_campaigns.add_contact_ids', $response, [
            'contact_id' => $contactId,
            'sequence_id' => $sequenceId,
        ]);

        Log::info('apollo.sequence.added', [
            'contact_id' => $contactId,
            'sequence_id' => $sequenceId,
            'http_status' => $response->status(),
        ]);
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout(15)
            ->withHeaders(['X-Api-Key' => (string) config('apollo.api_key')]);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('apollo.base_url'), '/').'/'.ltrim($path, '/');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function guard(string $step, Response $response, array $context = []): void
    {
        if ($response->successful()) {
            return;
        }

        Log::error('apollo.request.failed', $context + [
            'step' => $step,
            'http_status' => $response->status(),
            'body' => mb_substr($response->body(), 0, 1000),
        ]);

        throw new ApolloException(
            "Apollo {$step} falhou com HTTP {$response->status()}",
            $response->status(),
            $response->body(),
        );
    }
}
