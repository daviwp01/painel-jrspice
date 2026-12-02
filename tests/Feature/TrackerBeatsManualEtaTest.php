<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractItem;
use App\Models\ContractProduct;
use App\Services\ContainerTracking\Tracktainer\ContractArrivalSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Business rule: the tracker always wins over a manually applied ETA.
 * Manual dates are allowed as a temporary fill, but the next sync/poll/live
 * lookup that reports a different arrival must overwrite contract AND items —
 * the admin list reads COALESCE(items.eta_date, contracts.eta_date), so an
 * item left behind would keep hiding the tracker value.
 */
class TrackerBeatsManualEtaTest extends TestCase
{
    use RefreshDatabase;

    private ContractArrivalSyncService $sync;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sync = app(ContractArrivalSyncService::class);
    }

    private function makeContractWithManualEta(string $manualEta): Contract
    {
        $exporter = Client::firstOrCreate(['name' => 'Golden Spices', 'type' => 'exporter'], ['country' => 'Brazil']);
        $importer = Client::firstOrCreate(['name' => 'Expin', 'type' => 'importer'], ['country' => 'India']);
        $product = ContractProduct::firstOrCreate(
            ['normalized_name' => 'alhogranulado'],
            ['name' => 'Alho Granulado'],
        );

        $contract = Contract::create([
            'date' => '2026-01-10',
            'contract_number' => '4242',
            'exporter_id' => $exporter->id,
            'importer_id' => $importer->id,
            'country' => 'Brazil',
            'status' => 'Transbordo até',
            'container_number' => 'MAEU1234567',
            'eta_date' => $manualEta,
        ]);

        ContractItem::create([
            'contract_id' => $contract->id,
            'position' => 1,
            'product_id' => $product->id,
            'quantity_tons' => 10,
            'sales_usd' => 20000,
            'eta_date' => $manualEta,
        ]);

        return $contract;
    }

    public function test_manual_eta_on_contract_is_overwritten_by_tracker(): void
    {
        $contract = $this->makeContractWithManualEta('2026-12-31');

        $updated = $this->sync->syncShipment([
            'shipment_status' => 'IN_TRANSIT',
            'shipment_number' => 'MAEU1234567',
            'eta' => '2026-11-15',
            'containers' => [],
        ]);

        $this->assertCount(1, $updated);
        $this->assertSame('2026-11-15', $contract->fresh()->eta_date?->toDateString());
        $this->assertSame('2026-11-15', $contract->items()->first()->fresh()->eta_date?->toDateString());
    }

    public function test_manual_item_eta_different_from_contract_is_overwritten_by_tracker(): void
    {
        $contract = $this->makeContractWithManualEta('2026-12-31');
        $contract->items()->first()->forceFill(['eta_date' => '2026-10-01'])->saveQuietly();

        $this->sync->syncShipment([
            'shipment_status' => 'IN_TRANSIT',
            'shipment_number' => 'MAEU1234567',
            'eta' => '2026-11-15',
            'containers' => [],
        ]);

        $this->assertSame('2026-11-15', $contract->fresh()->eta_date?->toDateString());
        $this->assertSame('2026-11-15', $contract->items()->first()->fresh()->eta_date?->toDateString());
    }

    public function test_identical_date_is_a_no_op_even_when_manual(): void
    {
        $contract = $this->makeContractWithManualEta('2026-11-15');

        $updated = $this->sync->syncShipment([
            'shipment_status' => 'IN_TRANSIT',
            'shipment_number' => 'MAEU1234567',
            'eta' => '2026-11-15',
            'containers' => [],
        ]);

        $this->assertSame([], $updated);
        $this->assertSame('2026-11-15', $contract->fresh()->eta_date?->toDateString());
    }
}
