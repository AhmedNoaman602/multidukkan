<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\LocalDateRange;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SupplierReturnService
{
    private const MAX_NUMBER_RETRIES = 3;

    public function __construct(
        protected LedgerService $ledger,
        protected InventoryService $inventory,
        protected SupplierPaymentService $supplierPayments,
    ) {}

    /**
     * @param  array{items: list<array{purchase_order_item_id: int, quantity: int, amount?: ?float}>, settlement?: ?string, notes?: ?string}  $data
     */
    public function create(PurchaseOrder $purchaseOrder, array $data, User $user): SupplierReturn
    {
        $lastException = null;

        for ($attempt = 1; $attempt <= self::MAX_NUMBER_RETRIES; $attempt++) {
            try {
                return $this->createAttempt($purchaseOrder->id, $purchaseOrder->supplier_id, $data, $user);
            } catch (QueryException $e) {
                if (! $this->isDuplicateReturnNumber($e)) {
                    throw $e;
                }

                $lastException = $e;
            }
        }

        throw $lastException;
    }

    /** The same checks and money split as create, nothing written and no lock held. */
    public function preview(PurchaseOrder $purchaseOrder, array $data): array
    {
        ['totalValue' => $totalValue, 'lines' => $lines, 'allocation' => $plan] = $this->plan($purchaseOrder, $data, false);

        return [
            'total_value'   => $totalValue,
            'lines'         => $lines->map(fn ($item) => [
                'purchase_order_item_id' => $item['line']->id,
                'warehouse_id'           => $item['warehouse_id'],
                'quantity'               => $item['quantity'],
                'amount'                 => $item['amount'],
            ])->values()->all(),
            'offsets'       => array_map(fn ($allocation) => [
                'purchase_order_id' => $allocation['order']->id,
                'invoice_number'    => $allocation['order']->invoice_number,
                'amount'            => $allocation['amount'],
            ], $plan['allocations']),
            'offset_amount' => round($totalValue - $plan['leftover'], 2),
            'leftover'      => $plan['leftover'],
        ];
    }

    /** What the return dialog needs per line: how much can still go back, and from which locations. */
    public function options(PurchaseOrder $purchaseOrder): array
    {
        $lines      = $purchaseOrder->items()->with('product:id,name,unit', 'warehouse:id,store_id')->orderBy('id')->get();
        $returned   = $this->returnedQuantities($lines->pluck('id'));
        $locations  = Warehouse::whereIn('store_id', $lines->pluck('warehouse.store_id')->filter()->unique())
            ->orderBy('id')->get(['id', 'store_id', 'name', 'type']);
        $stock      = Inventory::whereIn('product_id', $lines->pluck('product_id')->unique())
            ->whereIn('warehouse_id', $locations->pluck('id'))->get()
            ->mapWithKeys(fn ($row) => [$row->product_id.'-'.$row->warehouse_id => (int) $row->quantity]);

        return $lines->map(fn ($line) => [
            'purchase_order_item_id' => $line->id,
            'product_id'             => $line->product_id,
            'product_name'           => $line->product?->name ?? __('messages.deleted_product'),
            'unit_label'             => $line->unit_name,
            'base_unit'              => $line->product?->unit,
            'conversion_factor'      => $line->conversion_factor,
            'unit_price'             => $line->unit_price,
            'bought'                 => $line->quantity,
            'returnable'             => $line->quantity - (int) ($returned[$line->id] ?? 0),
            'default_warehouse_id'   => $line->warehouse_id,
            'locations'              => $locations->where('store_id', $line->warehouse?->store_id)->map(fn ($location) => [
                'warehouse_id'  => $location->id,
                'name'          => $location->name,
                'type'          => $location->type,
                'base_quantity' => $stock[$line->product_id.'-'.$location->id] ?? 0,
            ])->values()->all(),
        ])->values()->all();
    }

    private function createAttempt(int $purchaseOrderId, int $supplierId, array $data, User $user): SupplierReturn
    {
        return DB::transaction(function () use ($purchaseOrderId, $supplierId, $data, $user) {
            Supplier::where('tenant_id', $user->tenant_id)->whereKey($supplierId)->lockForUpdate()->firstOrFail();
            $purchaseOrder = PurchaseOrder::whereKey($purchaseOrderId)->lockForUpdate()->firstOrFail();

            ['totalValue' => $totalValue, 'lines' => $lines, 'allocation' => $plan, 'costs' => $costs]
                = $this->plan($purchaseOrder, $data, true);

            $leftover     = $plan['leftover'];
            $settlement   = $data['settlement'] ?? 'credit';
            $cashAmount   = $leftover > 0 && $settlement === 'cash' ? $leftover : 0;
            $creditAmount = round($leftover - $cashAmount, 2);

            $return = SupplierReturn::create([
                'tenant_id'         => $purchaseOrder->tenant_id,
                'supplier_id'       => $purchaseOrder->supplier_id,
                'purchase_order_id' => $purchaseOrder->id,
                'return_number'     => $this->generateReturnNumber($purchaseOrder->tenant_id),
                'return_date'       => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
                'total_value'       => $totalValue,
                'offset_amount'     => round($totalValue - $leftover, 2),
                'cash_amount'       => $cashAmount,
                'credit_amount'     => $creditAmount,
                'status'            => SupplierReturn::STATUS_POSTED,
                'notes'             => $data['notes'] ?? null,
                'created_by'        => $user->id,
            ]);

            $entry = [
                'tenant_id'          => $purchaseOrder->tenant_id,
                'supplier_id'        => $purchaseOrder->supplier_id,
                'user_id'            => $user->id,
                'return_number'      => $return->return_number,
                'supplier_return_id' => $return->id,
            ];

            foreach ($plan['allocations'] as ['order' => $settled, 'amount' => $amount]) {
                $payment = SupplierPayment::create([
                    'tenant_id'          => $purchaseOrder->tenant_id,
                    'purchase_order_id'  => $settled->id,
                    'supplier_return_id' => $return->id,
                    'supplier_id'        => $purchaseOrder->supplier_id,
                    'amount'             => $amount,
                    'method'             => 'return_offset',
                    'paid_at'            => now(),
                ]);

                $this->ledger->applySupplierReturnOffset($entry + [
                    'amount'         => $amount,
                    'payment_id'     => $payment->id,
                    'invoice_number' => $settled->invoice_number,
                ]);
            }

            if ($leftover > 0) {
                $this->ledger->creditFromSupplierReturn($entry + ['amount' => $leftover]);
            }

            if ($cashAmount > 0) {
                $this->ledger->refundFromSupplierReturn($entry + ['amount' => $cashAmount]);
            }

            $batchId = (string) Str::uuid();

            foreach ($lines as $item) {
                $line = $item['line'];

                SupplierReturnItem::create([
                    'tenant_id'              => $purchaseOrder->tenant_id,
                    'supplier_return_id'     => $return->id,
                    'purchase_order_item_id' => $line->id,
                    'product_id'             => $line->product_id,
                    'warehouse_id'           => $item['warehouse_id'],
                    'quantity'               => $item['quantity'],
                    'conversion_factor'      => $line->conversion_factor,
                    'base_quantity'          => $item['quantity'] * $line->conversion_factor,
                    'line_amount'            => $item['amount'],
                    'unit_cost'              => $costs[$line->product_id],
                ]);

                $this->inventory->deductStock(
                    $line->product_id, $item['warehouse_id'], $item['quantity'] * $line->conversion_factor,
                    $return->id, SupplierReturn::class, $user->id, $batchId, InventoryTransaction::TYPE_PURCHASE_OUT
                );
            }

            return $return->load('items');
        }, attempts: 3);
    }

    /**
     * Every check and the money split, before anything is written. With $lock (inside create's
     * transaction): other purchase orders, stock rows and products are locked in that order.
     */
    private function plan(PurchaseOrder $purchaseOrder, array $data, bool $lock): array
    {
        $poLines = $purchaseOrder->items()->get()->keyBy('id');

        $requested = collect($data['items'])->map(fn ($item) => [
            'line'         => $poLines->get($item['purchase_order_item_id']),
            'quantity'     => (int) $item['quantity'],
            'warehouse_id' => isset($item['warehouse_id']) ? (int) $item['warehouse_id'] : null,
            'requested'    => isset($item['amount']) ? round((float) $item['amount'], 2) : null,
        ]);

        if ($requested->contains(fn ($item) => $item['line'] === null)) {
            throw ValidationException::withMessages(['items' => __('messages.supplier_return_line_not_on_order')]);
        }

        $requested = $this->resolveLocations($requested);

        $returnedBefore = $this->returnedQuantities($poLines->keys());

        $requestedByLine = $requested->groupBy(fn ($item) => $item['line']->id)->map(fn ($items) => $items->sum('quantity'));

        $lines = $requested->map(function ($item) use ($returnedBefore, $requestedByLine) {
            $line      = $item['line'];
            $available = $line->quantity - (int) ($returnedBefore[$line->id] ?? 0);

            if ($requestedByLine[$line->id] > $available) {
                throw ValidationException::withMessages(['items' => __('messages.supplier_return_quantity_exceeds', [
                    'available' => $available,
                    'product'   => $line->product?->name ?? '',
                ])]);
            }

            return $item + ['amount' => $item['requested'] ?? round($item['quantity'] * (float) $line->unit_price, 2)];
        });

        $totalValue = round($lines->sum(fn ($item) => (int) round($item['amount'] * 100)) / 100, 2);
        $allocation = $this->supplierPayments->allocatePurchaseOrderFirst($purchaseOrder, $totalValue, $lock);

        $this->ensureStock($lines, $lock);

        $productIds = $lines->map(fn ($item) => $item['line']->product_id)->unique()->sort()->values()->all();
        $costs      = Product::whereIn('id', $productIds)->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->pluck('cost_price', 'id');

        return ['totalValue' => $totalValue, 'lines' => $lines, 'allocation' => $allocation, 'costs' => $costs];
    }

    /**
     * Each line leaves from the location the owner picked, or the one it was received into.
     * The picked location must belong to the same store as that one.
     */
    private function resolveLocations(Collection $requested): Collection
    {
        $ids = $requested->flatMap(fn ($item) => [$item['warehouse_id'] ?? $item['line']->warehouse_id, $item['line']->warehouse_id])->unique()->values();
        $warehouses = Warehouse::whereIn('id', $ids)->get()->keyBy('id');

        return $requested->map(function ($item) use ($warehouses) {
            $received = $warehouses->get($item['line']->warehouse_id);
            $source   = $warehouses->get($item['warehouse_id'] ?? $item['line']->warehouse_id);

            if ($source === null || $received === null || $source->store_id !== $received->store_id) {
                throw ValidationException::withMessages(['items' => __('messages.supplier_return_location_other_store')]);
            }

            return array_merge($item, ['warehouse_id' => $source->id, 'warehouse' => $source]);
        });
    }

    /**
     * Quantity already given back per purchase order line (posted returns only), keyed by line id.
     *
     * @param  Collection<int, int>  $lineIds
     * @return Collection<int, int>
     */
    private function returnedQuantities(Collection $lineIds): Collection
    {
        return SupplierReturnItem::whereIn('purchase_order_item_id', $lineIds)
            ->whereHas('supplierReturn', fn ($query) => $query->where('status', SupplierReturn::STATUS_POSTED))
            ->groupBy('purchase_order_item_id')
            ->selectRaw('purchase_order_item_id, SUM(quantity) as returned')
            ->pluck('returned', 'purchase_order_item_id');
    }

    private function ensureStock(Collection $lines, bool $lock): void
    {
        $needed = [];
        foreach ($lines as $item) {
            $key           = $item['line']->product_id.'-'.$item['warehouse_id'];
            $needed[$key]  = ($needed[$key] ?? 0) + $item['quantity'] * $item['line']->conversion_factor;
        }

        $productIds   = $lines->map(fn ($item) => $item['line']->product_id)->unique()->values()->all();
        $warehouseIds = $lines->map(fn ($item) => $item['warehouse_id'])->unique()->values()->all();

        $rows = $lock
            ? $this->inventory->lockRows($productIds, $warehouseIds)
            : Inventory::whereIn('product_id', $productIds)->whereIn('warehouse_id', $warehouseIds)->get();

        $onHand = $rows->mapWithKeys(fn ($row) => [$row->product_id.'-'.$row->warehouse_id => (int) $row->quantity]);

        foreach ($lines as $item) {
            $key = $item['line']->product_id.'-'.$item['warehouse_id'];

            if (($onHand[$key] ?? 0) < $needed[$key]) {
                throw ValidationException::withMessages(['items' => __('messages.insufficient_stock', [
                    'product'   => $item['line']->product?->name ?? '',
                    'warehouse' => $item['warehouse']->name,
                    'available' => $onHand[$key] ?? 0,
                ])]);
            }
        }
    }

    private function generateReturnNumber(int $tenantId): string
    {
        $year = now(LocalDateRange::businessTimezone())->year;

        $last = SupplierReturn::where('tenant_id', $tenantId)
            ->where('return_number', 'like', "SR{$year}-%")
            ->orderByDesc('id')
            ->value('return_number');

        $lastNumber = $last ? (int) substr($last, strrpos($last, '-') + 1) : 0;

        return 'SR'.$year.'-'.str_pad((string) ($lastNumber + 1), 3, '0', STR_PAD_LEFT);
    }

    private function isDuplicateReturnNumber(QueryException $e): bool
    {
        return $e->getCode() === '23000'
            && str_contains($e->getMessage(), 'supplier_returns_tenant_id_return_number_unique');
    }
}
