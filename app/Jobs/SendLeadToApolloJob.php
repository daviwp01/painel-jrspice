<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Services\Apollo\ApolloClient;
use App\Services\Apollo\LeadPayloadFactory;
use App\Services\Apollo\LeadScoring;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Envia o lead recém-cadastrado para o Apollo, sem nunca bloquear o cadastro:
 * roda na fila (database) com retentativas e, se esgotar, vai para
 * failed_jobs com o motivo em log.
 *
 * Fluxo por lead: busca por e-mail → update se existir, create se não →
 * inclui nas sequências conforme form_source/faixa.
 */
final class SendLeadToApolloJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> segundos entre retentativas */
    public array $backoff = [60, 300];

    public int $timeout = 90;

    public function __construct(public int $userId) {}

    public function handle(ApolloClient $client, LeadPayloadFactory $factory): void
    {
        if (! filled(config('apollo.api_key'))) {
            Log::warning('apollo.lead.skipped', [
                'user_id' => $this->userId,
                'reason' => 'APOLLO_API_KEY não configurado',
            ]);

            return;
        }

        $user = User::find($this->userId);

        if ($user === null) {
            return;
        }

        $payload = $factory->make($user);

        $contactId = $client->searchIdByEmail($user->email);

        if ($contactId !== null) {
            $client->updateContact($contactId, $payload);
        } else {
            $contactId = $client->createContact($payload);
        }

        foreach ($this->sequenceIds($user) as $sequenceId) {
            $client->addToSequence($contactId, $sequenceId);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('apollo.lead.failed', [
            'user_id' => $this->userId,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * events → só Pós-Feira. system → Boas-vindas + Inbound da faixa
     * (A/B); faixa C e Fora do ICP ficam só na Boas-vindas.
     *
     * @return list<string>
     */
    private function sequenceIds(User $user): array
    {
        if ($user->form_source === 'events') {
            return [(string) config('apollo.sequences.post_fair')];
        }

        $welcome = (string) config('apollo.sequences.welcome');

        $faixa = LeadScoring::for($user)['faixa'];

        return match ($faixa) {
            'A' => [$welcome, (string) config('apollo.sequences.inbound_a')],
            'B' => [$welcome, (string) config('apollo.sequences.inbound_b')],
            default => [$welcome],
        };
    }
}
