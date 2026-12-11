<?php

namespace App\Services\Contracts;

use App\Models\Contract;
use App\Models\ContractDocument;
use App\Models\User;
use App\Support\ContractStatus;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ClientContractService
{
    /**
     * Column expressions of the flattened listing (one row per contract item).
     * Mirrors ContractQueryService so the portal and the admin can never diverge.
     */
    private const COLUMNS = [
        'it.id AS item_id',
        'c.id AS contract_id',
        'c.date AS date',
        'c.contract_number AS contract_number',
        'it.register_number AS register_number',
        'c.exporter_id AS exporter_id',
        'c.importer_id AS importer_id',
        'c.country AS country',
        'it.product_id AS product_id',
        "COALESCE(cp.name, '') AS product_name",
        'it.quantity_tons AS quantity_tons',
        'it.price_per_ton_usd AS price_per_ton_usd',
        'it.sales_usd AS sales_usd',
        'it.commission_usd AS commission_usd',
        'it.estimated_euro AS estimated_euro',
        'c.status AS status',
        'COALESCE(it.etd_date, c.etd_date) AS etd_date',
        'COALESCE(it.eta_date, c.eta_date) AS eta_date',
        'c.dhl_date AS dhl_date',
        "COALESCE(NULLIF(it.dhl_number, ''), c.dhl_number) AS dhl_number",
        "COALESCE(NULLIF(it.observations, ''), c.observations) AS observations",
        'c.shipping_company AS shipping_company',
        'c.container_number AS container_number',
        'c.incident AS incident',
        'c.video_sent AS video_sent',
        "COALESCE(it.video_date, c.video_date) AS video_date",
    ];

    /**
     * Query-string keys understood by the portal filter bar.
     */
    public const FILTER_KEYS = [
        'search',
        'contract_number',
        'register_number',
        'product_id',
        'country',
        'status',
        'date_from',
        'date_to',
        'active_only',
        'has_incident',
        'operation',
        'company_id',
    ];

    public function paginateForUser(User $user, Request $request, int $perPage = 20): LengthAwarePaginator
    {
        return DB::query()
            ->fromSub($this->baseQuery($user), 'contract_rows')
            ->tap(fn ($query) => $this->applyFilters($query, $request, $user))
            ->tap(fn ($query) => $query
                ->orderByDesc('date')
                ->orderByDesc('contract_id')
                ->orderBy('item_position', 'asc'))
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (object $row) => $this->transformRow($row));
    }

    /**
     * @return array<string, mixed>
     */
    public function activeFilters(Request $request): array
    {
        $active = [];

        foreach (self::FILTER_KEYS as $key) {
            $value = $request->input($key);

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if (is_array($value)) {
                $value = array_values(array_filter($value, static fn ($item) => $item !== '' && $item !== null));
                if ($value === []) {
                    continue;
                }
            }

            $active[$key] = $value;
        }

        return $active;
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    private function applyFilters($query, Request $request, User $user): void
    {
        $query
            ->when(
                $this->statusList($request) !== [],
                fn ($q) => $q->whereIn('status', $this->statusList($request))
            )
            ->when($request->filled('contract_number'), fn ($q) => $q->where('contract_number', 'like', '%'.trim($request->string('contract_number')).'%'))
            ->when($request->filled('register_number'), fn ($q) => $q->where('register_number', 'like', '%'.trim($request->string('register_number')).'%'))
            ->when($request->filled('country'), fn ($q) => $q->where('country', 'like', '%'.trim($request->string('country')).'%'))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->integer('product_id')))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('date', '>=', $request->date('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('date', '<=', $request->date('date_to')))
            ->when($request->filled('company_id'), function ($q) use ($request) {
                $companyId = $request->integer('company_id');
                $q->where(function ($inner) use ($companyId) {
                    $inner->where('exporter_id', $companyId)
                        ->orWhere('importer_id', $companyId);
                });
            })
            ->when($request->filled('operation'), fn ($q) => $this->applyOperationFilter($q, $request->string('operation')->toString(), $user))
            ->when($request->boolean('active_only'), function ($q) {
                $q->where(function ($inner) {
                    $inner->where('status', '!=', ContractStatus::FINISHED)->orWhereNull('status');
                });
            })
            ->when($request->boolean('has_incident'), fn ($q) => $q->where('incident', '!=', ''))
            ->when($request->filled('search'), fn ($q) => $this->applySearch($q, $request->string('search')->toString()));
    }

    /**
     * FILTRO EXP/IMP relativo às empresas vinculadas do usuário — a mesma
     * regra do badge da listagem: IMP quando o importador está vinculado
     * (checado primeiro), EXP quando só o exportador está vinculado.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    private function applyOperationFilter($query, string $operation, User $user): void
    {
        $linkedIds = $user->clientIds();

        if ($linkedIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($operation === 'EXP') {
            $query->whereIn('exporter_id', $linkedIds)
                ->whereNotIn('importer_id', $linkedIds);

            return;
        }

        if ($operation === 'IMP') {
            $query->whereIn('importer_id', $linkedIds);

            return;
        }

        $query->whereRaw('1 = 0');
    }

    /**
     * @return array<int, string>
     */
    private function statusList(Request $request): array
    {
        $status = $request->input('status');

        if (is_string($status)) {
            $status = $status === '' ? [] : [$status];
        }

        if (! is_array($status)) {
            return [];
        }

        return array_values(array_filter($status, static fn ($value) => is_string($value) && $value !== ''));
    }

    /**
     * One aggregate pass instead of three separate queries: the pivot is joined
     * once and the item join feeds both the tonnage and the contract counts.
     *
     * Uses an inner join so the counts match the listing, which is also driven
     * by contract_items — a contract with no items is invisible in both.
     *
     * @return array{total_tons: float, total_contracts: int, active_shipments: int}
     */
    public function summaryForUser(User $user): array
    {
        $row = Contract::query()
            ->visibleTo($user)
            ->join('contract_items', 'contract_items.contract_id', '=', 'contracts.id')
            ->selectRaw('
                COUNT(DISTINCT contracts.id) AS total_contracts,
                COUNT(DISTINCT CASE WHEN contracts.status IS NULL OR contracts.status <> ? THEN contracts.id END) AS active_shipments,
                COALESCE(SUM(contract_items.quantity_tons), 0) AS total_tons
            ', [ContractStatus::FINISHED])
            ->toBase()
            ->first();

        return [
            'total_tons' => (float) ($row->total_tons ?? 0),
            'total_contracts' => (int) ($row->total_contracts ?? 0),
            'active_shipments' => (int) ($row->active_shipments ?? 0),
        ];
    }

    public function present(Contract $contract, bool $withItems = false): array
    {
        $items = $contract->relationLoaded('items') ? $contract->items : collect();
        $firstItem = $items->first();

        return [
            'id' => $contract->id,
            'date' => $contract->date?->toDateString(),
            'contract_number' => $contract->contract_number,
            'register_number' => $firstItem?->register_number,
            'country' => $contract->country,
            'status' => $contract->status,
            'etd_date' => $contract->etd_date?->toDateString(),
            'eta_date' => $contract->eta_date?->toDateString(),
            'dhl_date' => $contract->dhl_date?->toDateString(),
            'dhl_number' => $contract->dhl_number,
            'container_number' => $contract->container_number,
            'shipping_company' => $contract->shipping_company,
            'incident' => $contract->incident,
            'observations' => $contract->observations,
            'video_sent' => $contract->video_sent,
            'video_date' => $contract->video_date?->toDateString(),
            'exporter_id' => $contract->exporter_id,
            'importer_id' => $contract->importer_id,
            'exporter' => $contract->exporter,
            'importer' => $contract->importer,
            'seller' => $contract->seller,
            'items_count' => $contract->items_count ?? $items->count(),
            'quantity_tons' => $contract->total_quantity_tons ?? $items->sum('quantity_tons'),
            'sales_usd' => $contract->total_sales_usd ?? $items->sum('sales_usd'),
            'price_per_ton_usd' => $firstItem?->price_per_ton_usd,
            'commission_usd' => $items->sum('commission_usd'),
            'estimated_euro' => $items->sum('estimated_euro'),
            'product' => $firstItem?->product,
            'documents' => $withItems && $contract->relationLoaded('documents')
                ? $contract->documents->map(fn (ContractDocument $document) => $document->toApiArray())->values()
                : null,
            'items' => $withItems ? $items->values() : null,
        ];
    }

    private function baseQuery(User $user)
    {
        $columns = implode(",\n            ", self::COLUMNS);

        $query = DB::table('contract_items as it')
            ->join('contracts as c', 'c.id', '=', 'it.contract_id')
            ->leftJoin('contract_products as cp', 'cp.id', '=', 'it.product_id')
            ->selectRaw("{$columns},
                it.position AS item_position
            ");

        $this->applyVisibility($query, $user);

        return $query;
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    private function applyVisibility($query, User $user): void
    {
        Contract::applyVisibleTo($query, $user, 'c');
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return \Illuminate\Database\Query\Builder
     */
    private function applySearch($query, string $search)
    {
        $term = trim($search);
        if ($term === '') {
            return $query;
        }

        $like = '%'.$term.'%';

        return $query->where(function ($q) use ($like) {
            $q->where('contract_number', 'like', $like)
                ->orWhere('register_number', 'like', $like)
                ->orWhere('product_name', 'like', $like)
                ->orWhere('country', 'like', $like)
                // Nome das empresas (mesma cobertura da busca do admin e
                // do placeholder "contract, registration, exporter, product...").
                ->orWhereIn('exporter_id', function ($sub) use ($like) {
                    $sub->from('clients')->where('name', 'like', $like)->select('id');
                })
                ->orWhereIn('importer_id', function ($sub) use ($like) {
                    $sub->from('clients')->where('name', 'like', $like)->select('id');
                });
        });
    }

    private function transformRow(object $row): array
    {
        return [
            'id' => (int) $row->item_id,
            'contract_id' => (int) $row->contract_id,
            'item_position' => (int) $row->item_position,
            'date' => $this->asDate($row->date),
            'contract_number' => $row->contract_number,
            'register_number' => $row->register_number,
            'exporter_id' => $row->exporter_id !== null ? (int) $row->exporter_id : null,
            'importer_id' => $row->importer_id !== null ? (int) $row->importer_id : null,
            'country' => $row->country ?: null,
            'product' => $row->product_id ? ['id' => (int) $row->product_id, 'name' => $row->product_name] : null,
            'quantity_tons' => $row->quantity_tons,
            'price_per_ton_usd' => $row->price_per_ton_usd,
            'sales_usd' => $row->sales_usd,
            'commission_usd' => $row->commission_usd,
            'estimated_euro' => $row->estimated_euro,
            'status' => $row->status,
            'etd_date' => $this->asDate($row->etd_date),
            'eta_date' => $this->asDate($row->eta_date),
            'dhl_date' => $this->asDate($row->dhl_date),
            'dhl_number' => $row->dhl_number ?: null,
            'observations' => $row->observations ?: null,
            'shipping_company' => $row->shipping_company,
            'container_number' => $row->container_number,
            'incident' => $row->incident ?: null,
            'video_sent' => (bool) $row->video_sent,
            'video_date' => $this->asDate($row->video_date),
        ];
    }

    /**
     * Keeps the public contract stable across drivers: SQLite may return a
     * full timestamp for a DATE column where MySQL returns `Y-m-d`.
     */
    private function asDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr((string) $value, 0, 10);
    }
}
