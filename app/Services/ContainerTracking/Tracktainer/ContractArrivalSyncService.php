<?php

declare(strict_types=1);

namespace App\Services\ContainerTracking\Tracktainer;

use App\Models\Contract;
use Illuminate\Support\Collection;

/**
 * Writes Tracktainer arrival dates onto contracts.
 *
 * A shipment may be tracked by booking / B/L while contracts store the ISO
 * container (and vice versa), and one shipment can carry several containers.
 * Matching therefore uses every reference present on the payload:
 * shipment_number plus each containers[].container_number.
 *
 * eta_date is updated only when the extracted date is present and different —
 * no-op polls write nothing.
 */
final class ContractArrivalSyncService
{
    public function __construct(private readonly ArrivalDateExtractor $extractor) {}

    /**
     * @param  array<string, mixed>  $attributes  data.attributes of an ocean-shipments payload
     * @param  bool  $persist  false = dry-run (same extraction, no writes)
     * @return list<array{contract_id: int, container: string, eta_date: string}>
     *                                                                            Contracts that were updated (or would be, when $persist is false).
     */
    public function syncShipment(array $attributes, bool $persist = true): array
    {
        $references = $this->references($attributes);

        if ($references === []) {
            return [];
        }

        $contracts = $this->contractsFor($references);

        if ($contracts->isEmpty()) {
            return [];
        }

        $updated = [];

        foreach ($contracts as $contract) {
            $arrival = $this->extractor->extract($attributes, $contract->container_number);

            if ($arrival === null) {
                continue;
            }

            $change = $this->applyArrival($contract, $arrival, $persist);

            if ($change !== null) {
                $updated[] = $change;
            }
        }

        $departure = $this->normalizeDate($attributes['etd'] ?? null);

        if ($departure !== null) {
            foreach ($contracts as $contract) {
                $change = $this->applyDeparture($contract, $departure, $persist);

                if ($change !== null) {
                    $updated[] = $change;
                }
            }
        }

        return $updated;
    }

    /**
     * Provider-agnostic write path used by TimeToCargo (webhook + polling).
     *
     * @param  list<string>  $references  booking / B/L / container numbers on the shipment
     * @param  array<string, string>  $arrivals  uppercase container number → Y-m-d
     * @param  bool  $persist  false = dry-run
     * @param  string|null  $departure  carrier POL date (real embarque) → Y-m-d; tracker beats the manual ETD
     * @return list<array{contract_id: int, container: string, eta_date?: string, etd_date?: string}>
     *                                                                            Contracts that were updated (or would be, when $persist is false).
     */
    public function syncFromNormalized(
        array $references,
        array $arrivals,
        bool $persist = true,
        ?string $departure = null,
    ): array {
        $departure = $this->normalizeDate($departure);
        $arrivalsByUpper = [];

        foreach ($arrivals as $container => $date) {
            if (! is_string($container) || ! is_string($date) || $date === '') {
                continue;
            }

            $arrivalsByUpper[strtoupper($container)] = $date;
        }

        $allReferences = array_values(array_unique([
            ...array_map(static fn (string $r): string => trim($r), $references),
            ...array_keys($arrivalsByUpper),
        ]));

        $allReferences = array_values(array_filter($allReferences, static fn (string $r): bool => $r !== ''));

        if ($allReferences === []) {
            return [];
        }

        $contracts = $this->contractsFor($allReferences);

        if ($contracts->isEmpty()) {
            return [];
        }

        $updated = [];

        foreach ($contracts as $contract) {
            $arrival = $this->arrivalForContract($arrivalsByUpper, $allReferences, $contract->container_number);

            if ($arrival === null) {
                continue;
            }

            $change = $this->applyArrival($contract, $arrival, $persist);

            if ($change !== null) {
                $updated[] = $change;
            }
        }

        if ($departure !== null) {
            foreach ($contracts as $contract) {
                $change = $this->applyDeparture($contract, $departure, $persist);

                if ($change !== null) {
                    $updated[] = $change;
                }
            }
        }

        return $updated;
    }

    /**
     * @param  array<string, string>  $arrivalsByUpper  uppercase physical container → Y-m-d
     * @param  list<string>  $references  booking / B/L / container numbers on the shipment
     */
    private function arrivalForContract(array $arrivalsByUpper, array $references, ?string $containerNumber): ?string
    {
        if ($containerNumber === null || trim($containerNumber) === '') {
            return null;
        }

        $upper = strtoupper(trim($containerNumber));

        if (isset($arrivalsByUpper[$upper])) {
            return $arrivalsByUpper[$upper];
        }

        // The contract stores a shipment-level reference (booking / B/L) rather
        // than the physical container: the arrival belongs to the whole
        // shipment, so the latest container arrival applies.
        foreach ($references as $reference) {
            if (strtoupper($reference) === $upper) {
                return $arrivalsByUpper === [] ? null : max($arrivalsByUpper);
            }
        }

        return null;
    }

    /**
     * @return array{contract_id: int, container: string, eta_date: string}|null
     */
    private function applyArrival(Contract $contract, string $arrival, bool $persist): ?array
    {
        $current = $contract->eta_date?->toDateString();

        if ($current === $arrival) {
            return null;
        }

        if ($persist) {
            $contract->forceFill(['eta_date' => $arrival])->saveQuietly();
            $this->propagateToItems($contract, 'eta_date', $arrival);
        }

        return [
            'contract_id' => $contract->id,
            'container' => $contract->container_number,
            'eta_date' => $arrival,
        ];
    }

    /**
     * @return array{contract_id: int, container: string, etd_date: string}|null
     */
    private function applyDeparture(Contract $contract, string $departure, bool $persist): ?array
    {
        $current = $contract->etd_date?->toDateString();

        if ($current === $departure) {
            return null;
        }

        if ($persist) {
            $contract->forceFill(['etd_date' => $departure])->saveQuietly();
            $this->propagateToItems($contract, 'etd_date', $departure);
        }

        return [
            'contract_id' => $contract->id,
            'container' => $contract->container_number,
            'etd_date' => $departure,
        ];
    }

    /**
     * The tracker always wins over a manually applied date — on the contract and
     * on every item. The admin list reads COALESCE(items.eta_date,
     * contracts.eta_date), so leaving an item behind would keep hiding the
     * tracker value on screen.
     */
    private function propagateToItems(Contract $contract, string $column, string $date): void
    {
        $contract->items()->update([$column => $date]);
    }

    private function normalizeDate(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * shipment_number (container, booking or B/L) + every container on the
     * shipment, so a booking-tracked payload still matches container contracts.
     *
     * @return list<string>
     */
    private function references(array $attributes): array
    {
        $refs = [];

        $primary = trim((string) ($attributes['shipment_number'] ?? ''));

        if ($primary !== '') {
            $refs[] = $primary;
        }

        foreach ((array) ($attributes['containers'] ?? []) as $container) {
            if (! is_array($container)) {
                continue;
            }

            $number = trim((string) ($container['container_number'] ?? ''));

            if ($number !== '') {
                $refs[] = $number;
            }
        }

        return array_values(array_unique($refs));
    }

    /**
     * Containers are stored with mixed casing in historical imports; match
     * exact, upper and lower forms of every reference.
     *
     * @param  list<string>  $references
     * @return Collection<int, Contract>
     */
    private function contractsFor(array $references): Collection
    {
        $variants = [];

        foreach ($references as $reference) {
            $variants[] = $reference;
            $variants[] = strtoupper($reference);
            $variants[] = strtolower($reference);
        }

        return Contract::query()
            ->whereIn('container_number', array_values(array_unique($variants)))
            ->get(['id', 'container_number', 'eta_date']);
    }
}
