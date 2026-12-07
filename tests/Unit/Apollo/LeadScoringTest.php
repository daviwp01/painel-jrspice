<?php

declare(strict_types=1);

namespace Tests\Unit\Apollo;

use App\Models\Client;
use App\Models\User;
use App\Services\Apollo\LeadScoring;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadScoringTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $answers): User
    {
        $exporter = Client::firstOrCreate(['name' => 'Scoring Co', 'type' => 'exporter'], ['country' => 'Brazil']);

        return User::factory()->create(array_merge([
            'client_id' => $exporter->id,
        ], $answers));
    }

    public function test_full_container_with_decision_maker_is_faixa_a_50(): void
    {
        $scoring = LeadScoring::for($this->user([
            'import_experience' => 'Sim, importamos diretamente com o fornecedor',
            'import_volume' => 'Contêiner cheio, com frequência',
            'decision_role' => 'Decido a compra',
        ]));

        $this->assertSame(50, $scoring['score']);
        $this->assertSame('A', $scoring['faixa']);
    }

    public function test_sporadic_with_decision_maker_is_faixa_b_31(): void
    {
        $scoring = LeadScoring::for($this->user([
            'import_experience' => 'Sim, através de trading ou broker',
            'import_volume' => 'Contêiner cheio, esporadicamente',
            'decision_role' => 'Participo da decisão',
        ]));

        $this->assertSame(31, $scoring['score']);
        $this->assertSame('B', $scoring['faixa']);
    }

    public function test_less_than_container_with_other_role_is_faixa_c_10(): void
    {
        $scoring = LeadScoring::for($this->user([
            'import_experience' => 'Sim, importamos diretamente com o fornecedor',
            'import_volume' => 'Menos de um contêiner',
            'decision_role' => 'Outro',
        ]));

        $this->assertSame(10, $scoring['score']);
        $this->assertSame('C', $scoring['faixa']);
    }

    public function test_domestic_market_buyer_is_out_of_icp_whatever_the_score(): void
    {
        $scoring = LeadScoring::for($this->user([
            'import_experience' => 'Não, compramos no mercado interno',
            'import_volume' => 'Contêiner cheio, com frequência',
            'decision_role' => 'Decido a compra',
        ]));

        $this->assertSame(50, $scoring['score']);
        $this->assertSame('Fora do ICP', $scoring['faixa']);
    }

    public function test_faixa_boundaries(): void
    {
        // 35 exatos → A
        $this->assertSame('A', LeadScoring::for($this->user([
            'import_experience' => 'Estamos avaliando começar',
            'import_volume' => 'Contêiner cheio, esporadicamente',
            'decision_role' => 'Decido a compra',
        ]))['faixa']);

        // 20 exatos → B
        $this->assertSame('B', LeadScoring::for($this->user([
            'import_experience' => 'Estamos avaliando começar',
            'import_volume' => 'Menos de um contêiner',
            'decision_role' => 'Decido a compra',
        ]))['faixa']);

        // 16 → C
        $this->assertSame('C', LeadScoring::for($this->user([
            'import_experience' => 'Estamos avaliando começar',
            'import_volume' => 'Menos de um contêiner',
            'decision_role' => 'Participo da decisão',
        ]))['faixa']);

        // 0 → C
        $this->assertSame('C', LeadScoring::for($this->user([
            'import_experience' => 'Estamos avaliando começar',
            'import_volume' => 'Ainda não sei',
            'decision_role' => 'Outro',
        ]))['faixa']);
    }
}
