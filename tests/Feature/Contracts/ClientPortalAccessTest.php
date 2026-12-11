<?php

namespace Tests\Feature\Contracts;

use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractDocument;
use App\Models\ContractItem;
use App\Models\ContractProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClientPortalAccessTest extends TestCase
{
    use RefreshDatabase;

    private Contract $contract;

    private User $linkedClient;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('contracts');

        $exporter = Client::create(['name' => 'Golden Spices', 'type' => 'exporter', 'country' => 'China']);
        $importer = Client::create(['name' => 'Expin', 'type' => 'importer', 'country' => 'India']);
        $product = ContractProduct::create(['name' => 'Cebola Chopped', 'normalized_name' => 'cebolachopped']);

        $this->contract = Contract::create([
            'date' => '2026-01-10',
            'contract_number' => '9999',
            'exporter_id' => $exporter->id,
            'importer_id' => $importer->id,
            'country' => 'China',
            'status' => 'Processo FINALIZADO',
        ]);

        ContractItem::create([
            'contract_id' => $this->contract->id,
            'position' => 1,
            'register_number' => '45885',
            'product_id' => $product->id,
            'quantity_tons' => 10,
            'price_per_ton_usd' => 2000,
            'sales_usd' => 20000,
        ]);

        $this->linkedClient = User::factory()->create(['client_id' => $importer->id]);
        $this->contract->users()->attach($this->linkedClient->id);
    }

    public function test_linked_user_sees_the_contract_in_my_products(): void
    {
        $this->actingAs($this->linkedClient)
            ->get(route('my-products.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MyProducts/Index')
                ->where('exportProcesses.total', 1)
                ->where('exportProcesses.data.0.contract_number', '9999')
            );
    }

    public function test_listing_shows_dhl_number_when_present(): void
    {
        $this->contract->update(['dhl_number' => 'DHL987654321']);

        $this->actingAs($this->linkedClient)
            ->get(route('my-products.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('exportProcesses.data.0.dhl_number', 'DHL987654321')
            );

        $this->contract->update(['dhl_number' => null]);

        $this->actingAs($this->linkedClient)
            ->get(route('my-products.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('exportProcesses.data.0.dhl_number', null)
            );
    }

    public function test_contract_detail_shows_the_same_dhl_as_the_listing(): void
    {
        // DHL gravado NO ITEM (logística específica) com o contrato sem DHL:
        // o detalhe precisa exibir o mesmo número que a listagem mostra.
        $this->contract->items()->update(['dhl_number' => 'DHL555555555']);

        $this->actingAs($this->linkedClient)
            ->get(route('my-products.index'))
            ->assertInertia(fn ($page) => $page
                ->where('exportProcesses.data.0.dhl_number', 'DHL555555555')
            );

        $this->actingAs($this->linkedClient)
            ->get(route('my-products.show', $this->contract))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MyProducts/Show')
                ->where('process.dhl_number', 'DHL555555555')
            );
    }

    public function test_multi_item_contract_lists_one_row_per_item(): void
    {
        $productB = ContractProduct::create(['name' => 'Cebola Minced', 'normalized_name' => 'cebolaminced']);
        $productC = ContractProduct::create(['name' => 'Cebola Flocos', 'normalized_name' => 'cebolaflocos']);

        ContractItem::create([
            'contract_id' => $this->contract->id,
            'position' => 2,
            'product_id' => $productB->id,
            'quantity_tons' => 5,
            'price_per_ton_usd' => 1500,
            'sales_usd' => 7500,
        ]);

        ContractItem::create([
            'contract_id' => $this->contract->id,
            'position' => 3,
            'product_id' => $productC->id,
            'quantity_tons' => 8,
            'price_per_ton_usd' => 1800,
            'sales_usd' => 14400,
        ]);

        $this->actingAs($this->linkedClient)
            ->get(route('my-products.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MyProducts/Index')
                ->where('exportProcesses.total', 3)
                ->where('exportProcesses.data.0.product.name', 'Cebola Chopped')
                ->where('exportProcesses.data.0.quantity_tons', 10)
                ->where('exportProcesses.data.0.contract_id', $this->contract->id)
                ->where('exportProcesses.data.1.product.name', 'Cebola Minced')
                ->where('exportProcesses.data.1.quantity_tons', 5)
                ->where('exportProcesses.data.2.product.name', 'Cebola Flocos')
                ->where('exportProcesses.data.2.quantity_tons', 8)
                ->where('summary.total_contracts', 1)
            );
    }

    public function test_register_number_filter_matches_item_rows(): void
    {
        $this->actingAs($this->linkedClient)
            ->get(route('my-products.index', ['register_number' => '45885']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MyProducts/Index')
                ->where('exportProcesses.total', 1)
                ->where('exportProcesses.data.0.register_number', '45885')
                ->where('activeFilters.register_number', '45885')
            );

        $this->actingAs($this->linkedClient)
            ->get(route('my-products.index', ['register_number' => '00000']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MyProducts/Index')
                ->where('exportProcesses.total', 0)
            );
    }

    public function test_contract_without_items_is_excluded_from_list_and_summary(): void
    {
        $importer = Client::create(['name' => 'Empty Co', 'type' => 'importer', 'country' => 'Spain']);
        $exporter = Client::create(['name' => 'Empty Exp', 'type' => 'exporter', 'country' => 'Spain']);

        Contract::create([
            'date' => '2026-01-11',
            'contract_number' => '10000',
            'exporter_id' => $exporter->id,
            'importer_id' => $importer->id,
            'country' => 'Spain',
            'status' => 'A embarcar dia',
        ]);

        $emptyUser = User::factory()->create(['client_id' => $importer->id]);

        $this->actingAs($emptyUser)
            ->get(route('my-products.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MyProducts/Index')
                ->where('exportProcesses.total', 0)
                ->where('summary.total_contracts', 0)
                ->where('summary.active_shipments', 0)
            );
    }

    public function test_user_without_company_link_cannot_access_portal(): void
    {
        $stranger = User::factory()->create(['client_id' => null]);

        $this->actingAs($stranger)
            ->get(route('my-products.index'))
            ->assertForbidden();
    }

    public function test_linked_user_can_open_the_contract_detail(): void
    {
        $this->actingAs($this->linkedClient)
            ->get(route('my-products.show', $this->contract))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MyProducts/Show')
                ->where('process.contract_number', '9999')
                ->where('process.items.0.register_number', '45885')
            );
    }

    public function test_unlinked_user_cannot_open_the_contract_detail(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->get(route('my-products.show', $this->contract))
            ->assertForbidden();
    }

    public function test_user_linked_to_contract_company_can_download_document(): void
    {
        // Authorization follows users.client_id against exporter/importer.
        $document = ContractDocument::create([
            'contract_id' => $this->contract->id,
            'name' => 'invoice.pdf',
            'file_path' => 'contracts/'.$this->contract->id.'/invoice.pdf',
            'file_type' => 'document',
            'uploaded_by' => $this->linkedClient->id,
        ]);

        Storage::disk('contracts')->put($document->file_path, 'pdf-bytes');

        $this->actingAs($this->linkedClient)
            ->get(route('my-products.download-document', $document))
            ->assertOk();
    }

    public function test_user_without_company_cannot_download_document(): void
    {
        $document = ContractDocument::create([
            'contract_id' => $this->contract->id,
            'name' => 'invoice.pdf',
            'file_path' => 'contracts/'.$this->contract->id.'/invoice.pdf',
            'file_type' => 'document',
            'uploaded_by' => $this->linkedClient->id,
        ]);

        Storage::disk('contracts')->put($document->file_path, 'pdf-bytes');

        $stranger = User::factory()->create(['client_id' => null]);

        $this->actingAs($stranger)
            ->get(route('my-products.download-document', $document))
            ->assertForbidden();
    }

    public function test_unlinked_user_cannot_download_document(): void
    {
        $document = ContractDocument::create([
            'contract_id' => $this->contract->id,
            'name' => 'invoice.pdf',
            'file_path' => 'contracts/'.$this->contract->id.'/invoice.pdf',
            'file_type' => 'document',
            'uploaded_by' => $this->linkedClient->id,
        ]);

        Storage::disk('contracts')->put($document->file_path, 'pdf-bytes');

        $this->actingAs(User::factory()->create())
            ->get(route('my-products.download-document', $document))
            ->assertForbidden();
    }

    public function test_portal_exposes_no_upload_or_delete_route(): void
    {
        $this->assertFalse(Route::has('my-products.upload-document'));
        $this->assertFalse(Route::has('my-products.delete-document'));
    }

    public function test_non_master_cannot_upload_documents(): void
    {
        $this->actingAs(User::factory()->create(['is_master' => false]))
            ->post(route('contracts.documents.store', $this->contract), [
                'file' => UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf'),
            ])
            ->assertForbidden();

        $this->assertSame(0, ContractDocument::count());
    }

    public function test_user_can_review_only_finalized_contracts(): void
    {
        $this->contract->update(['status' => 'A embarcar dia']);

        $this->actingAs($this->linkedClient)
            ->post(route('reviews.store', $this->contract), ['rating' => 5])
            ->assertSessionHas('error');

        $this->contract->update(['status' => 'Processo FINALIZADO']);

        $this->actingAs($this->linkedClient)
            ->post(route('reviews.store', $this->contract), ['rating' => 5, 'comment' => 'Ótimo'])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('contract_reviews', [
            'contract_id' => $this->contract->id,
            'user_id' => $this->linkedClient->id,
            'rating' => 5,
        ]);
    }
}
