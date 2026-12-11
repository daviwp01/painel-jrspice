<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractItem;
use App\Models\ContractProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Um usuário pode estar vinculado a várias empresas (pivot client_user) e
 * enxerga no Meus Produtos os contratos de todas elas. users.client_id
 * continua como empresa primária e garante compatibilidade com vínculos
 * antigos ainda sem linha no pivot.
 */
class LinkedCompaniesTest extends TestCase
{
    use RefreshDatabase;

    private Client $companyA;

    private Client $companyB;

    private Client $companyC;

    private User $master;

    protected function setUp(): void
    {
        parent::setUp();

        $this->master = User::factory()->master()->create();
        $this->companyA = Client::create(['name' => 'Alpha Export', 'type' => 'exporter', 'country' => 'Brazil']);
        $this->companyB = Client::create(['name' => 'Beta Export', 'type' => 'exporter', 'country' => 'India']);
        $this->companyC = Client::create(['name' => 'Gamma Export', 'type' => 'exporter', 'country' => 'China']);
    }

    private function makeContract(Client $exporter, string $number, string $date = '2026-01-10', ?Client $importer = null): Contract
    {
        $importer ??= Client::firstOrCreate(
            ['name' => 'Importer '.$number, 'type' => 'importer'],
            ['country' => 'India'],
        );
        $product = ContractProduct::firstOrCreate(
            ['normalized_name' => 'cebolachopped'],
            ['name' => 'Cebola Chopped'],
        );

        $contract = Contract::create([
            'date' => $date,
            'contract_number' => $number,
            'exporter_id' => $exporter->id,
            'importer_id' => $importer->id,
            'country' => $exporter->country,
            'status' => 'Transbordo até',
        ]);

        ContractItem::create([
            'contract_id' => $contract->id,
            'position' => 1,
            'product_id' => $product->id,
            'quantity_tons' => 10,
            'price_per_ton_usd' => 2000,
            'sales_usd' => 20000,
        ]);

        return $contract;
    }

    private function userLinkedTo(array $clientIds): User
    {
        $user = User::factory()->create(['client_id' => $clientIds[0] ?? null]);
        $user->clients()->sync($clientIds);

        return $user;
    }

    public function test_portal_lists_contracts_of_every_linked_company(): void
    {
        // Datas distintas: a listagem ordena por date DESC.
        $this->makeContract($this->companyA, '7001', '2026-01-12');
        $this->makeContract($this->companyB, '7002', '2026-01-10');
        $this->makeContract($this->companyC, '7003'); // não vinculada

        $user = $this->userLinkedTo([$this->companyA->id, $this->companyB->id]);

        $this->actingAs($user)
            ->get(route('my-products.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MyProducts/Index')
                ->where('exportProcesses.total', 2)
                ->where('exportProcesses.data.0.contract_number', '7001')
                ->where('exportProcesses.data.1.contract_number', '7002')
                ->where('summary.total_contracts', 2)
            );
    }

    public function test_user_sees_only_the_company_they_are_linked_to(): void
    {
        $this->makeContract($this->companyA, '7001');
        $this->makeContract($this->companyC, '7003');

        $user = $this->userLinkedTo([$this->companyA->id]);

        $this->actingAs($user)
            ->get(route('my-products.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('exportProcesses.total', 1)
                ->where('exportProcesses.data.0.contract_number', '7001')
            );
    }

    public function test_legacy_client_id_without_pivot_still_grants_access(): void
    {
        $this->makeContract($this->companyA, '7001');
        $this->makeContract($this->companyB, '7002');

        // Vínculo antigo: só users.client_id, sem linha no pivot.
        $user = User::factory()->create(['client_id' => $this->companyA->id]);

        $this->assertSame([$this->companyA->id], $user->clientIds());

        $this->actingAs($user)
            ->get(route('my-products.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('exportProcesses.total', 1)
                ->where('exportProcesses.data.0.contract_number', '7001')
            );
    }

    public function test_can_access_contract_for_any_linked_company(): void
    {
        $contractA = $this->makeContract($this->companyA, '7001');
        $contractB = $this->makeContract($this->companyB, '7002');
        $contractC = $this->makeContract($this->companyC, '7003');

        $user = $this->userLinkedTo([$this->companyA->id, $this->companyB->id]);

        $this->assertTrue($user->canAccessContract($contractA));
        $this->assertTrue($user->canAccessContract($contractB));
        $this->assertFalse($user->canAccessContract($contractC));
    }

    public function test_can_see_my_products_requires_a_linked_company_with_contracts(): void
    {
        $this->makeContract($this->companyA, '7001');

        $withContract = $this->userLinkedTo([$this->companyA->id]);
        $this->assertTrue($withContract->canSeeMyProducts());

        $emptyCompany = Client::create(['name' => 'Delta Export', 'type' => 'exporter', 'country' => 'Peru']);
        $withoutContract = $this->userLinkedTo([$emptyCompany->id]);
        $this->assertFalse($withoutContract->canSeeMyProducts());

        $noLink = User::factory()->create(['client_id' => null]);
        $this->assertFalse($noLink->canSeeMyProducts());
    }

    public function test_admin_update_user_syncs_multiple_companies(): void
    {
        $user = $this->userLinkedTo([$this->companyA->id]);

        $this->actingAs($this->master)
            ->put(route('admin.users.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'is_master' => false,
                'is_active' => true,
                'client_ids' => [$this->companyB->id, $this->companyC->id],
            ])
            ->assertRedirect(route('admin.users.index'));

        $user->refresh();
        $this->assertSame([$this->companyB->id, $this->companyC->id], $user->clientIds());
        // Primeira seleção vira a empresa primária (client_id legado).
        $this->assertSame($this->companyB->id, $user->client_id);
        $this->assertDatabaseHas('client_user', ['user_id' => $user->id, 'client_id' => $this->companyB->id]);
        $this->assertDatabaseHas('client_user', ['user_id' => $user->id, 'client_id' => $this->companyC->id]);
        $this->assertDatabaseMissing('client_user', ['user_id' => $user->id, 'client_id' => $this->companyA->id]);
    }

    public function test_admin_update_accepts_legacy_single_client_id(): void
    {
        $user = $this->userLinkedTo([$this->companyA->id, $this->companyB->id]);

        $this->actingAs($this->master)
            ->put(route('admin.users.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'is_master' => false,
                'is_active' => true,
                'client_id' => $this->companyC->id,
            ])
            ->assertRedirect(route('admin.users.index'));

        $user->refresh();
        $this->assertSame([$this->companyC->id], $user->clientIds());
        $this->assertSame($this->companyC->id, $user->client_id);
    }

    public function test_admin_create_user_with_multiple_companies(): void
    {
        $this->actingAs($this->master)
            ->post(route('admin.users.store'), [
                'name' => 'Novo Vinculado',
                'email' => 'novo.vinculado@example.com',
                'password' => 'SenhaForte123',
                'password_confirmation' => 'SenhaForte123',
                'is_master' => false,
                'is_active' => true,
                'client_ids' => [$this->companyA->id, $this->companyC->id],
            ])
            ->assertRedirect(route('admin.users.index'));

        $user = User::where('email', 'novo.vinculado@example.com')->sole();
        $this->assertSame([$this->companyA->id, $this->companyC->id], $user->clientIds());
        $this->assertSame($this->companyA->id, $user->client_id);
    }

    public function test_admin_update_rejects_unknown_company(): void
    {
        $user = $this->userLinkedTo([$this->companyA->id]);

        $this->actingAs($this->master)
            ->put(route('admin.users.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'is_master' => false,
                'is_active' => true,
                'client_ids' => [999999],
            ])
            ->assertSessionHasErrors('client_ids.0');

        $this->assertSame([$this->companyA->id], $user->refresh()->clientIds());
    }

    public function test_operation_filter_exp_and_imp_follow_the_badge_rule(): void
    {
        $zetaImporter = Client::create(['name' => 'Zeta Foods', 'type' => 'importer', 'country' => 'India']);
        $omegaExporter = Client::create(['name' => 'Omega Spices', 'type' => 'exporter', 'country' => 'China']);

        // Alpha exporta p/ não vinculado → EXP
        $this->makeContract($this->companyA, '8001', '2026-02-01', $zetaImporter);
        // Não vinculado exporta p/ Brasbol (vinculada) → IMP
        $this->makeContract($omegaExporter, '8002', '2026-02-02', $this->companyB);
        // Ambas as pontas vinculadas → badge IMP (regra do importador vem primeiro)
        $this->makeContract($this->companyA, '8003', '2026-02-03', $this->companyB);

        $user = $this->userLinkedTo([$this->companyA->id, $this->companyB->id]);

        $this->actingAs($user)
            ->get(route('my-products.index', ['operation' => 'EXP']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('exportProcesses.total', 1)
                ->where('exportProcesses.data.0.contract_number', '8001')
                ->where('activeFilters.operation', 'EXP')
            );

        // date DESC:8003 (03/02) antes de8002 (02/02)
        $this->actingAs($user)
            ->get(route('my-products.index', ['operation' => 'IMP']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('exportProcesses.total', 2)
                ->where('exportProcesses.data.0.contract_number', '8003')
                ->where('exportProcesses.data.1.contract_number', '8002')
            );
    }

    public function test_company_filter_matches_both_roles(): void
    {
        $zetaImporter = Client::create(['name' => 'Zeta Foods', 'type' => 'importer', 'country' => 'India']);
        $omegaExporter = Client::create(['name' => 'Omega Spices', 'type' => 'exporter', 'country' => 'China']);

        $this->makeContract($this->companyA, '8001', '2026-02-01', $zetaImporter); // Alpha exporta
        $this->makeContract($omegaExporter, '8002', '2026-02-02', $this->companyA); // Alpha importa

        $user = $this->userLinkedTo([$this->companyA->id]);

        $this->actingAs($user)
            ->get(route('my-products.index', ['company_id' => $this->companyA->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('exportProcesses.total', 2)
                ->where('activeFilters.company_id', (string) $this->companyA->id)
            );
    }

    public function test_quick_search_matches_company_name(): void
    {
        $zetaImporter = Client::create(['name' => 'Zeta Foods', 'type' => 'importer', 'country' => 'India']);
        $omegaExporter = Client::create(['name' => 'Omega Spices', 'type' => 'exporter', 'country' => 'China']);

        $this->makeContract($this->companyA, '8001', '2026-02-01', $zetaImporter); // exportadora Alpha Export
        $this->makeContract($omegaExporter, '8002', '2026-02-02', $this->companyB);

        $user = $this->userLinkedTo([$this->companyA->id, $this->companyB->id]);

        $this->actingAs($user)
            ->get(route('my-products.index', ['search' => 'Alpha']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('exportProcesses.total', 1)
                ->where('exportProcesses.data.0.contract_number', '8001')
            );
    }
}
