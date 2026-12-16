<?php

namespace App\Services;

use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\LocalDateRange;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseOrderService
{
    private const MAX_INVOICE_RETRIES = 3;

    /**
     * Create a new class instance.
     */
    public function __construct(
        protected InventoryService $inventory,
        protected LedgerService $ledger,
        protected SupplierPaymentService $supplierPayments,
    ) {}

    private function generateInvoiceNumber(int $tenantId): string
    {
        $timezone = LocalDateRange::businessTimezone();
        $year = now($timezone)->year;
        [$yearStart, $yearEnd] = LocalDateRange::yearRange($year, $timezone);

        $last = PurchaseOrder::withTrashed()
            ->where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$yearStart, $yearEnd])
            ->where('invoice_number', 'like', "{$year}-%")
            ->orderByDesc('id')
            ->value('invoice_number');

        $lastNumber = $last ? (int) substr($last, strrpos($last, '-') + 1) : 0;
        $next = str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);

        return "{$year}-{$next}";
    }

    public function createPurchaseOrder(array $data): PurchaseOrder
    {
        $tenantId = auth()->user()->tenant_id;
        foreach (collect($data['items'])->groupBy('warehouse_id') as $warehouseId => $items) {
            $this->inventory->ensureStockRows($items->pluck('product_id')->unique()->values()->all(), (int) $warehouseId, $tenantId);
        }

        $lastException = null;

        for ($attempt = 1; $attempt <= self::MAX_INVOICE_RETRIES; $attempt++) {
            try {
                return $this->createPurchaseOrderAttempt($data);
            } catch (QueryException $e) {
                if (!$this->isDuplicateInvoiceNumber($e)) {
                    throw $e;
                }

                $lastException = $e;
            }
        }

        throw $lastException;
    }

    private function isDuplicateInvoiceNumber(QueryException $e): bool
    {
        return $e->getCode() === '23000'
            && str_contains($e->getMessage(), 'purchase_orders_tenant_id_invoice_number_unique');
    }

    /**
     * Locks every stock row of these products, then the products, both in id order, before
     * any line is written (D31/P4). Stock and cost are re-read from the locked rows.
     */
    private function createPurchaseOrderAttempt(array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($data) {
            $user = auth()->user();

            $supplier = Supplier::where('id', $data['supplier_id'])->where('tenant_id', $user->tenant_id)->lockForUpdate()->first();
            $productIds = collect($data['items'])->pluck('product_id')->unique();
            $products = Product::whereIn('id', $productIds)->where('tenant_id', $user->tenant_id)->get()->keyBy('id');

            if ($products->count() !== $productIds->count()) {

                throw new \InvalidArgumentException(__('messages.purchase_order_products_tenant_mismatch'));

            }
            if (!$supplier) {

                 throw new \InvalidArgumentException(__('messages.purchase_order_supplier_tenant_mismatch'));

            }

            $validatedItems = [];
            foreach ($data['items'] as $itemData) {
                $product = $products->get($itemData['product_id']);
                $warehouseId = $itemData['warehouse_id'];
                $unitType = $itemData['unit_type'] ?? 'base';

                $conversionFactor = $product->factorFor($unitType);
                $stockQuantity = $itemData['quantity'] * $conversionFactor;

                $unitPrice = $itemData['unit_price'];
                $costPerBaseUnit = round($unitPrice / $conversionFactor, Money::PRICE_SCALE);

                $validatedItems[] = [
                    'product' => $product,
                    'warehouseId' => $warehouseId,
                    'stockQty' => $stockQuantity,
                    'quantity' => $itemData['quantity'],
                    'unitType' => $unitType,
                    'conversionFactor' => $conversionFactor,
                    'unitName' => $product->unitNameFor($unitType),
                    'unitPrice' => $unitPrice,
                    'costPerBaseUnit' => $costPerBaseUnit,
                ];
            }

            $purchaseOrder = PurchaseOrder::create([
                'tenant_id' => $user->tenant_id,
                'supplier_id' => $data['supplier_id'],
                'supplier_name_snapshot' => $supplier?->name,
                'notes' => $data['notes'] ?? null,
                'order_date' => $data['order_date'] ?? LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
                'invoice_number' => $this->generateInvoiceNumber($user->tenant_id),
                'total' => 0,
            ]);

            $productIds = collect($validatedItems)
                ->pluck('product.id')
                ->unique()
                ->values();

            $stockMap = $this->inventory->lockAllRowsOf($productIds->all())
                ->groupBy('product_id')
                ->map(fn ($rows) => $rows->sum('quantity'));

            $lockedProducts = Product::where('tenant_id', $user->tenant_id)
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($validatedItems as $i => $v) {
                $validatedItems[$i]['product'] = $lockedProducts[$v['product']->id];
            }

            $purchasedOn = LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();

            $syncData = [];
            foreach($validatedItems as $v) {
                $syncData[$v['product']->id] = [
                    'last_purchase_price' => $v['costPerBaseUnit'],
                    'last_purchased_at' => $purchasedOn,
                ];
            }

            $runningStock = [];
            $runningCost = [];
            $batchId = (string) Str::uuid();

            $totalAmount = 0;
            foreach ($validatedItems as $v) {
                $purchaseOrderItem = $purchaseOrder->items()->create([
                    'product_id' => $v['product']->id,
                    'quantity' => $v['quantity'],
                    'unit_type' => $v['unitType'],
                    'conversion_factor' => $v['conversionFactor'],
                    'unit_name' => $v['unitName'],
                    'unit_price' => $v['unitPrice'],
                    'warehouse_id' => $v['warehouseId'],
                    'total' => Money::total($v['unitPrice'] * $v['quantity']),
                ]);

              
                $currentStock = $runningStock[$v['product']->id] ?? $stockMap[$v['product']->id] ?? 0;
                $knownCost = $runningCost[$v['product']->id] ?? $v['product']->cost_price;

                if ($knownCost === null && $currentStock > 0) {
                    throw ValidationException::withMessages([
                        'items' => __('messages.purchase_unknown_cost_stock', ['product' => $v['product']->name]),
                    ]);
                }

                $currentCost = $knownCost ?? $v['costPerBaseUnit'];
                $effectiveStock = $currentStock;

                if ($effectiveStock + $v['stockQty'] > 0) {
                    $newAvg = ($effectiveStock * $currentCost + $v['stockQty'] * $v['costPerBaseUnit'])
                              / ($effectiveStock + $v['stockQty']);
                } else {
                    $newAvg = $v['costPerBaseUnit'];
                }
                $v['product']->update(['cost_price' => round($newAvg, Money::PRICE_SCALE)]);
                $runningStock[$v['product']->id] = $effectiveStock + $v['stockQty'];
                $runningCost[$v['product']->id] = round($newAvg, Money::PRICE_SCALE);
                
                $this->inventory->ensureStockRow(
                    $v['product']->id,
                    $v['warehouseId'],
                    $user->tenant_id
                );

                $this->inventory->restoreStock(
                    $v['product']->id,
                    $v['warehouseId'],
                    $v['stockQty'],
                    $purchaseOrder->id,
                    PurchaseOrder::class,
                    $user->id,
                    $batchId,
                    InventoryTransaction::TYPE_PURCHASE_IN
                );
                $totalAmount += ($purchaseOrderItem->unit_price * $purchaseOrderItem->quantity);
            }

            $supplier->syncProducts($syncData);
            $purchaseOrder->update(['total' => Money::total($totalAmount)]);

            $creditAvailable = $this->ledger->supplierAvailableCredit($user->tenant_id, $supplier->id);

            $this->ledger->purchaseCharge([
                'tenant_id' => $purchaseOrder->tenant_id,
                'supplier_id' => $purchaseOrder->supplier_id,
                'purchase_order_id' => $purchaseOrder->id,
                'invoice_number' => $purchaseOrder->invoice_number,
                'total' => $purchaseOrder->total,
                'user_id' => $user->id,
            ]);

            $this->supplierPayments->applyCreditToPurchaseOrder($purchaseOrder, $creditAvailable, $user);

            return $purchaseOrder;
        }, attempts: 3);
    }

    /**
     * Cancelling takes the received stock back out of the location it was received into. If
     * some of it has since moved (a transfer, a sale), refuse before writing anything. Rows are
     * locked first so a sale can't take the stock between this check and the deduction.
     */
    private function ensureReceivedStockIsStillThere(PurchaseOrder $purchaseOrder): void
    {
        $needs = $purchaseOrder->items
            ->groupBy(fn ($item) => $item->warehouse_id.'-'.$item->product_id)
            ->map(fn ($items) => $items->sum(fn ($item) => $item->baseQuantity()));

        $rows = $this->inventory
            ->lockRows($purchaseOrder->items->pluck('product_id')->unique()->all(), $purchaseOrder->items->pluck('warehouse_id')->unique()->all())
            ->keyBy(fn ($row) => $row->warehouse_id.'-'.$row->product_id);

        foreach ($needs as $key => $needed) {
            $available = (int) ($rows->get($key)?->quantity ?? 0);

            if ($available < $needed) {
                [$warehouseId, $productId] = explode('-', $key);

                throw ValidationException::withMessages([
                    'purchase_order' => __('messages.purchase_cancel_stock_moved', [
                        'product'   => Product::find($productId)?->name ?? "Product ID {$productId}",
                        'warehouse' => Warehouse::find($warehouseId)?->name ?? "Warehouse ID {$warehouseId}",
                        'needed'    => $needed,
                        'available' => $available,
                    ]),
                ]);
            }
        }
    }

    public function cancelPurchaseOrder(PurchaseOrder $purchaseOrder, User $user): void
    {
        DB::transaction(function () use ($purchaseOrder, $user) {
            Supplier::whereKey($purchaseOrder->supplier_id)->lockForUpdate()->first();
            $purchaseOrder = PurchaseOrder::withTrashed()->lockForUpdate()->findOrFail($purchaseOrder->id);

            if ($purchaseOrder->trashed()) {
                throw ValidationException::withMessages([
                    'purchase_order' => __('messages.purchase_order_already_cancelled'),
                ]);
            }

            if ($purchaseOrder->supplierReturns()->exists()) {
                throw ValidationException::withMessages([
                    'purchase_order' => __('messages.purchase_order_has_returns'),
                ]);
            }

            $this->ensureReceivedStockIsStillThere($purchaseOrder);

            $chargeAmount = (float) $purchaseOrder->total;
            $batchId = (string) Str::uuid();

            foreach ($purchaseOrder->items as $item) {
                $this->inventory->deductStock($item->product_id, $item->warehouse_id, $item->baseQuantity(), $purchaseOrder->id, PurchaseOrder::class, $user->id, $batchId, InventoryTransaction::TYPE_PURCHASE_OUT);
            }
            $this->ledger->reversePurchaseOrder([
                'tenant_id' => $purchaseOrder->tenant_id,
                'supplier_id' => $purchaseOrder->supplier_id,
                'purchase_order_id' => $purchaseOrder->id,
                'invoice_number' => $purchaseOrder->invoice_number,
                'amount' => $chargeAmount,
                'user_id' => $user->id,
            ]);

            $this->supplierPayments->restoreCreditOf($purchaseOrder, $user);

            $purchaseOrder->delete();
        });
    }
}
