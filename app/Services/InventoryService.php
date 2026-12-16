<?php

namespace App\Services;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\Warehouse;
use App\Support\Money;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;


class InventoryService
{
   /**
    * Checks stock first to give a clear 422, instead of the SQL error an unsigned
    * quantity would throw below zero.
    */
   public function deductStock(int $productId, int $warehouseId, int $quantity, ?int $referenceId = null, ?string $referenceType = null, ?int $userId = null, ?string $batchId = null, ?string $type = null): void{
        $inventory = Inventory::where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->firstOrFail();

        if ($inventory->quantity < $quantity) {
            $this->failInsufficientStock($productId, $warehouseId, $inventory->quantity);
        }

        $inventory->decrement('quantity' , $quantity);

        InventoryTransaction::create([
            'tenant_id'      => $inventory->tenant_id,
            'warehouse_id'   => $warehouseId,
            'product_id'     => $productId,
            'type'           => $type ?? InventoryTransaction::TYPE_SALE,
            'quantity'       => $quantity,
            'reference_id'   => $referenceId,
            'reference_type' => $referenceType,
            'user_id'        => $userId,
            'batch_id'       => $batchId,
        ]);
        }

   public function restoreStock(int $productId, int $warehouseId, int $quantity, ?int $referenceId = null, ?string $referenceType = null, ?int $userId = null, ?string $batchId = null, ?string $type = null): void{
    $inventory = Inventory::where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->firstOrFail();

    $inventory->increment('quantity' , $quantity);

    InventoryTransaction::create([
        'tenant_id'      => $inventory->tenant_id,
        'warehouse_id'   => $warehouseId,
        'product_id'     => $productId,
        'type'           => $type ?? InventoryTransaction::TYPE_RETURN,
        'quantity'       => $quantity,
        'reference_id'   => $referenceId,
        'reference_type' => $referenceType,
        'user_id'        => $userId,
        'batch_id'       => $batchId,
    ]);
   }
    /**
     * Ensure a warehouse/product inventory row exists, without moving any stock.
     * Callers that legitimately introduce a new warehouse/product pairing (purchase
     * receiving, the product stocks[] editor) call this first; deductStock and
     * restoreStock stay strict and fail on a missing row.
     */
    public function ensureStockRow(int $productId, int $warehouseId, int $tenantId, ?int $threshold = null): Inventory
    {
        return Inventory::firstOrCreate(
            [
                'warehouse_id' => $warehouseId,
                'product_id'   => $productId,
            ],
            [
                'tenant_id' => $tenantId,
                'quantity'  => 0,
                'threshold' => $threshold ?? 10,
            ]
        );
    }

    private function failInsufficientStock(int $productId, int $warehouseId, int $available): never
    {
        throw new HttpResponseException(
            response()->json(['message' => __('messages.insufficient_stock', [
                'product'   => Product::find($productId)?->name ?? "Product ID {$productId}",
                'warehouse' => Warehouse::find($warehouseId)?->name ?? "Warehouse ID {$warehouseId}",
                'available' => $available,
            ])], 422)
        );
    }

    /**
     * Create missing stock rows (quantity 0) before the caller's transaction starts. Inserting
     * a stock row takes a shared lock on its product (foreign key), so doing it inside a
     * transaction before the stock locks would touch products first (D31/P4). Safe when two
     * requests create the same row at once.
     *
     * @param array<int, int> $productIds
     */
    public function ensureStockRows(array $productIds, int $warehouseId, int $tenantId, ?int $threshold = null): void
    {
        $existing = Inventory::withoutGlobalScopes()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->pluck('product_id')
            ->all();

        foreach (array_diff($productIds, $existing) as $productId) {
            Inventory::withoutGlobalScopes()->createOrFirst(
                ['warehouse_id' => $warehouseId, 'product_id' => $productId],
                ['tenant_id' => $tenantId, 'quantity' => 0, 'threshold' => $threshold ?? 10],
            );
        }
    }

    /**
     * Put stock back at a given cost per base unit and recalculate each product's average once
     * (D31/P2–P3). Locks every stock row of the products, then the products, both in id order
     * (D31/P4). One movement per line. A line with an unknown cost goes back at today's average
     * (D27): it adds quantity, not value. Lines are summed per product before dividing.
     *
     * @param array<int, array{product_id: int, warehouse_id: int, base_quantity: int, unit_cost: string|float|null}> $lines
     */
    public function restoreAtCost(array $lines, int $referenceId, string $referenceType, ?int $userId, ?string $batchId = null, ?string $type = null): void
    {
        DB::transaction(function () use ($lines, $referenceId, $referenceType, $userId, $batchId, $type) {
            $productIds = collect($lines)->pluck('product_id')->unique()->sort()->values()->all();

            $stockBefore = $this->lockAllRowsOf($productIds)
                ->groupBy('product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'));

            $products = Product::whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($productIds as $productId) {
                $product = $products[$productId];

                $product->update([
                    'cost_price' => $this->averageAfterRestore(
                        $product->cost_price,
                        $stockBefore[$productId] ?? 0,
                        collect($lines)->where('product_id', $productId)
                    ),
                ]);
            }

            foreach ($lines as $line) {
                $this->restoreStock(
                    $line['product_id'], $line['warehouse_id'], $line['base_quantity'],
                    $referenceId, $referenceType, $userId, $batchId, $type
                );
            }
        });
    }

    /**
     * With no current average (legacy unknown cost), only an empty product takes the known cost.
     *
     * @param Collection<int, array{base_quantity: int, unit_cost: string|float|null}> $lines
     */
    private function averageAfterRestore(?string $currentCost, int $stock, Collection $lines): ?string
    {
        $known        = $lines->filter(fn ($l) => $l['unit_cost'] !== null);
        $knownQty     = $known->sum(fn ($l) => $l['base_quantity']);
        $knownValue   = $known->sum(fn ($l) => $l['base_quantity'] * $l['unit_cost']);
        $unknownQty   = $lines->sum(fn ($l) => $l['base_quantity']) - $knownQty;

        if ($currentCost === null) {
            return $stock === 0 && $knownQty > 0
                ? number_format($knownValue / $knownQty, Money::PRICE_SCALE, '.', '')
                : null;
        }

        $value = $stock * $currentCost + $knownValue + $unknownQty * $currentCost;

        return number_format($value / ($stock + $knownQty + $unknownQty), Money::PRICE_SCALE, '.', '');
    }

    /**
     * Lock every stock row of these products, at every location, in id order. Used by flows
     * that recalculate the average and so need the true total stock (D31/P4).
     *
     * @param array<int, int> $productIds
     * @return Collection<int, Inventory>
     */
    public function lockAllRowsOf(array $productIds): Collection
    {
        $ids = Inventory::whereIn('product_id', $productIds)->pluck('id');

        return Inventory::whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Lock every inventory row for these products at these locations, in id order, so
     * every sale and transfer touching overlapping rows queues the same way.
     *
     * @return Collection<int, Inventory>
     */
    public function lockRows(array $productIds, array $warehouseIds): Collection
    {
        $ids = Inventory::whereIn('product_id', $productIds)
            ->whereIn('warehouse_id', $warehouseIds)
            ->pluck('id');

        return Inventory::whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }
    /**
     * Shelf and storage stock per product for one store, in one grouped query. Products with
     * no stock rows come back as zeros. Display only — sales re-check under lock.
     */
    public function storeAvailability(int $storeId, array $productIds): array
    {
        $rows = DB::table('inventory')
            ->join('warehouses', 'warehouses.id', '=', 'inventory.warehouse_id')
            ->where('warehouses.store_id', $storeId)
            ->whereIn('inventory.product_id', $productIds)
            ->groupBy('inventory.product_id')
            ->selectRaw("inventory.product_id,
                SUM(CASE WHEN warehouses.type = 'shelf' THEN inventory.quantity ELSE 0 END) as shelf_quantity,
                SUM(CASE WHEN warehouses.type = 'storage' THEN inventory.quantity ELSE 0 END) as storage_quantity")
            ->get()
            ->keyBy('product_id');

        return collect($productIds)->map(function ($productId) use ($rows) {
            $shelf = (int) ($rows[$productId]->shelf_quantity ?? 0);
            $storage = (int) ($rows[$productId]->storage_quantity ?? 0);

            return [
                'product_id'       => (int) $productId,
                'shelf_quantity'   => $shelf,
                'storage_quantity' => $storage,
                'total_quantity'   => $shelf + $storage,
            ];
        })->values()->all();
    }

    /**
     * Move base-unit stock between two locations: one TRANSFER_OUT and one TRANSFER_IN row,
     * both referencing the transfer and sharing its batch_id. Both inventory rows are locked
     * in id order, so concurrent transfers over the same pair queue instead of deadlocking.
     */
    public function transferStock(int $productId, int $fromWarehouseId, int $toWarehouseId, int $baseQuantity, StockTransfer $transfer, ?int $userId = null): void
    {
        DB::transaction(function () use ($productId, $fromWarehouseId, $toWarehouseId, $baseQuantity, $transfer, $userId) {
            $this->ensureStockRow($productId, $toWarehouseId, $transfer->tenant_id, 0);

            $ids = Inventory::where('product_id', $productId)
                ->whereIn('warehouse_id', [$fromWarehouseId, $toWarehouseId])
                ->pluck('id');

            $rows = Inventory::whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('warehouse_id');

            $source = $rows->get($fromWarehouseId);
            $destination = $rows->get($toWarehouseId);

            if (!$source || $source->quantity < $baseQuantity) {
                $this->failInsufficientStock($productId, $fromWarehouseId, $source?->quantity ?? 0);
            }

            $source->decrement('quantity', $baseQuantity);
            $destination->increment('quantity', $baseQuantity);

            foreach ([
                [$fromWarehouseId, InventoryTransaction::TYPE_TRANSFER_OUT],
                [$toWarehouseId, InventoryTransaction::TYPE_TRANSFER_IN],
            ] as [$warehouseId, $type]) {
                InventoryTransaction::create([
                    'tenant_id'      => $transfer->tenant_id,
                    'warehouse_id'   => $warehouseId,
                    'product_id'     => $productId,
                    'type'           => $type,
                    'quantity'       => $baseQuantity,
                    'reference_id'   => $transfer->id,
                    'reference_type' => StockTransfer::class,
                    'user_id'        => $userId,
                    'batch_id'       => $transfer->batch_id,
                ]);
            }
        });
    }

    /**
     * Remove the zero-quantity stock rows left behind when a product or warehouse is deleted.
     * Replaces the old Product::booted() deleting hook, which ran unconditionally and would
     * have silently satisfied a RESTRICT on inventory.product_id by emptying the table first.
     * Callers must have already established that no stock history exists; the guard below is
     * a second line of defence, not the primary one.
     */
    public function purgeEmptyStockRows(string $column, int $id): int
    {
        if (!in_array($column, ['product_id', 'warehouse_id'], true)) {
            throw new \InvalidArgumentException("Unsupported inventory column [{$column}].");
        }

        $rows = Inventory::where($column, $id)->get();

        foreach ($rows as $row) {
            if ($row->quantity != 0) {
                throw new \RuntimeException(
                    "Refusing to purge inventory row {$row->id}: quantity is {$row->quantity}, not zero."
                );
            }
        }

        $hasHistory = InventoryTransaction::where($column, $id)->exists();

        if ($hasHistory) {
            throw new \RuntimeException(
                "Refusing to purge inventory rows for {$column}={$id}: stock history exists."
            );
        }

        return Inventory::where($column, $id)->delete();
    }

    /**
     * Applies a relative stock change (increase or decrease).
     * Records the stock adjustment in the inventory history.
     *
     * Used when stock needs to change by a specific amount,
     * rather than be set directly to a target quantity.
     */
   public function adjustStock(int $productId, int $warehouseId, int $quantity, string $direction , string $unitType = 'base', ?int $userId = null, ?string $notes = null, ?string $batchId = null): void{
   DB::transaction(function() use ($productId, $warehouseId, $quantity, $direction, $unitType, $userId, $notes, $batchId){


   $inventory = Inventory::where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->firstOrFail();

        if ($unitType === 'secondary') {
            $quantity = $quantity * (Product::find($productId)?->factorFor($unitType) ?? 1);
        }

    if ($direction === 'out') {
        if ($inventory->quantity < $quantity) {
            throw new HttpResponseException(
                response()->json(['message' => __('messages.insufficient_removal_quantity', [
                    'quantity'  => $quantity,
                    'available' => $inventory->quantity,
                ])], 422)
            );
        }
        $inventory->decrement('quantity', $quantity);
        $type = InventoryTransaction::TYPE_ADJUSTMENT_OUT;
    } else {
        $inventory->increment('quantity', $quantity);
        $type = InventoryTransaction::TYPE_ADJUSTMENT_IN;
    }
             InventoryTransaction::create([
            'tenant_id'      => $inventory->tenant_id,
            'warehouse_id'   => $warehouseId,
            'product_id'     => $productId,
            'type'           => $type,
            'quantity'       => $quantity,
            'user_id'        => $userId,
            'notes'          => $notes,
            'batch_id'       => $batchId,
        ]);
   }
   );
   }

    /**
     * Sets a product's stock at one location to a desired final quantity.
     * Compares the target quantity with the current stock
     * to determine how much stock needs to change.
     *
     * Delegates the actual stock adjustment to adjustStock().
     */
    public function setStock(int $productId, int $warehouseId, int $tenantId, ?int $quantity, ?int $threshold = null, ?int $userId = null, ?string $notes = null, ?string $batchId = null): Inventory
    {
        return DB::transaction(function () use ($productId, $warehouseId, $tenantId, $quantity, $threshold, $userId, $notes, $batchId) {
            $inventory = $this->ensureStockRow($productId, $warehouseId, $tenantId, $threshold);

            if (!$inventory->wasRecentlyCreated && $threshold !== null) {
                $inventory->update(['threshold' => $threshold]);
            }

            if ($quantity !== null) {
                $delta = $quantity - $inventory->quantity;

                if ($delta > 0) {
                    $this->adjustStock($productId, $warehouseId, $delta, 'in', 'base', $userId, $notes, $batchId);
                } elseif ($delta < 0) {
                    $this->adjustStock($productId, $warehouseId, abs($delta), 'out', 'base', $userId, $notes, $batchId);
                }
            }

            return $inventory->fresh();
        });
    }
}
