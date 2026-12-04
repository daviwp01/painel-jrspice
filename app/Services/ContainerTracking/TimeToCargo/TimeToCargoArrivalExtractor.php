<?php

declare(strict_types=1);

namespace App\Services\ContainerTracking\TimeToCargo;

/**
 * Extracts arrival dates and references from a TimeToCargo `data` payload
 * (`GET /v2/tracking` body.data, or nested under shipments list
 * `tracked_item.data.data`).
 *
 * Arrival priority per container:
 *   1. Event with status_code VAD or CDD and actual=true — real arrival/discharge.
 *   2. summary.pod.date when shipment_status is DELIVERED, ARRIVED or COMPLETED —
 *      carrier-confirmed destination date when event detail is missing.
 *   3. Estimated forecast — VAD/CDD event with actual=false, else summary.pod.date —
 *      so carrier ETA revisions (tracking.eta_update) reach contracts.eta_date
 *      while the vessel is still in transit.
 *
 * Pure function of the payload: no HTTP, no persistence.
 */
final class TimeToCargoArrivalExtractor
{
    private const ARRIVAL_CODES = ['VAD', 'CDD'];

    private const ARRIVED_STATUSES = ['DELIVERED', 'ARRIVED', 'COMPLETED'];

    /**
     * @param  array<string, mixed>  $data  TimeToCargo tracking `data` object
     * @return array{references: list<string>, arrivals: array<string, string>, departure: string|null}
     *                                                                   arrivals keyed by uppercase container number → Y-m-d;
     *                                                                   departure is the carrier POL date (real embarque) → Y-m-d.
     */
    public function extract(array $data): array
    {
        $references = $this->references($data);
        $arrivals = [];

        $status = strtoupper(trim((string) ($data['shipment_status'] ?? '')));

        foreach ((array) ($data['containers'] ?? []) as $container) {
            if (! is_array($container)) {
                continue;
            }

            $number = strtoupper(trim((string) ($container['number'] ?? '')));

            if ($number === '') {
                continue;
            }

            $references[] = $number;

            $arrival = $this->actualArrivalFromEvents($container)
                ?? $this->podWhenArrived($data, $status)
                ?? $this->estimatedArrival($container, $data);

            if ($arrival !== null) {
                $arrivals[$number] = $arrival;
            }
        }

        // Shipment-level fallback when no containers array but status confirms arrival.
        if ($arrivals === [] && $status !== '') {
            $arrival = $this->podWhenArrived($data, $status)
                ?? $this->dateOnly(data_get($data, 'summary.pod.date'));

            if ($arrival !== null) {
                foreach ($references as $reference) {
                    $key = strtoupper($reference);

                    if (preg_match('/^[A-Z]{4}[0-9]{7}$/', $key) === 1) {
                        $arrivals[$key] = $arrival;
                    }
                }
            }
        }

        return [
            'references' => array_values(array_unique($references)),
            'arrivals' => $arrivals,
            'departure' => $this->dateOnly(data_get($data, 'summary.pol.date'))
                ?? $this->dateOnly(data_get($data, 'summary.origin.date')),
        ];
    }

    /**
     * @param  array<string, mixed>  $container
     */
    private function actualArrivalFromEvents(array $container): ?string
    {
        return $this->arrivalEventDate($container, actual: true);
    }

    /**
     * Forecast for a vessel still in transit: carrier-declared VAD/CDD estimate,
     * else the shipment-level POD date (the same value the live DTO exposes as
     * destination.eta).
     *
     * @param  array<string, mixed>  $container
     * @param  array<string, mixed>  $data
     */
    private function estimatedArrival(array $container, array $data): ?string
    {
        return $this->arrivalEventDate($container, actual: false)
            ?? $this->dateOnly(data_get($data, 'summary.pod.date'));
    }

    /**
     * @param  array<string, mixed>  $container
     */
    private function arrivalEventDate(array $container, bool $actual): ?string
    {
        $events = array_values((array) ($container['events'] ?? []));

        foreach ($events as $event) {
            if (! is_array($event)) {
                continue;
            }

            $code = strtoupper((string) ($event['status_code'] ?? ''));

            if (! in_array($code, self::ARRIVAL_CODES, true)) {
                continue;
            }

            if ((($event['actual'] ?? false) === true) !== $actual) {
                continue;
            }

            $date = $this->dateOnly($event['date'] ?? null);

            if ($date !== null) {
                return $date;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function podWhenArrived(array $data, string $status): ?string
    {
        if (! in_array($status, self::ARRIVED_STATUSES, true)) {
            return null;
        }

        return $this->dateOnly(data_get($data, 'summary.pod.date'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function references(array $data): array
    {
        $refs = [];

        foreach ((array) data_get($data, 'references.booking_numbers', []) as $booking) {
            if (is_string($booking) && trim($booking) !== '') {
                $refs[] = trim($booking);
            }
        }

        foreach ((array) data_get($data, 'references.bill_of_lading_numbers', []) as $bl) {
            if (is_string($bl) && trim($bl) !== '') {
                $refs[] = trim($bl);
            }
        }

        return $refs;
    }

    private function dateOnly(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }
}
