<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnItem;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Support\LocalDateRange;
use App\Support\ReturnValue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerReturnService
{
    private const MAX_NUMBER_RETRIES = 3;

    public function __construct(
        protected LedgerService $ledger,
        protected InventoryService $inventory,
    ) {}

    /**
     * @param  array{items: list<array{order_item_id: int, quantity: int}>, settlement?: ?string, notes?: ?string}  $data
     */
    public function create(Order $order, array $data, User $user): CustomerReturn
    {
        $lastException = null;

        for ($attempt = 1; $attempt <= self::MAX_NUMBER_RETRIES; $attempt++) {
            try {
                return $this->createAttempt($order->id, $order->customer_id, $data, $user);
            } catch (QueryException $e) {
                if (! $this->isDuplicateReturnNumber($e)) {
                    throw $e;
                }

                $lastException = $e;
            }
        }

        throw $lastException;
    }

    private function createAttempt(int $orderId, int $customerId, array $data, User $user): CustomerReturn
    {
        return DB::transaction(function () use ($orderId, $customerId, $data, $user) {
            $customer = Customer::where('tenant_id', $user->tenant_id)->whereKey($customerId)->lockForUpdate()->firstOrFail();
            $order    = Order::withTrashed()->lockForUpdate()->findOrFail($orderId);

            if ($order->trashed()) {
                throw ValidationException::withMessages(['order' => __('messages.return_order_cancelled')]);
            }

            $lines     = $order->items()->get()->keyBy('id');
            $requested = collect($data['items'])->map(fn ($item) => [
                'line'     => $lines->get($item['order_item_id']),
                'quantity' => (int) $item['quantity'],
            ]);

            if ($requested->contains(fn ($item) => $item['line'] === null)) {
                throw ValidationException::withMessages(['items' => __('messages.return_line_not_on_order')]);
            }

            $returnedBefore = CustomerReturnItem::whereIn('order_item_id', $lines->keys())
                ->whereHas('customerReturn', fn ($query) => $query->where('status', CustomerReturn::STATUS_POSTED))
                ->groupBy('order_item_id')
                ->selectRaw('order_item_id, SUM(quantity) as returned')
                ->pluck('returned', 'order_item_id');

            $products = Product::whereIn('id', $lines->pluck('product_id')->unique())->get()->keyBy('id');

            foreach ($requested as $item) {
                $line      = $item['line'];
                $available = $line->quantity - (int) ($returnedBefore[$line->id] ?? 0);

                if ($item['quantity'] > $available) {
                    throw ValidationException::withMessages(['items' => __('messages.return_quantity_exceeds', [
                        'available' => $available,
                        'product'   => $line->product_name,
                    ])]);
                }
            }

            $grossByLine = $lines->map(fn ($line) => round($line->quantity * (float) $line->unit_price, 4))->all();

            if ((float) $order->total > 0 && array_sum($grossByLine) == 0) {
                throw ValidationException::withMessages(['order' => __('messages.return_free_lines_cancel_instead')]);
            }

            $shares = ReturnValue::lineShares((float) $order->total, $grossByLine);

            $values = $requested->map(fn ($item) => ReturnValue::returnValue(
                $shares[$item['line']->id],
                $item['line']->quantity,
                (int) ($returnedBefore[$item['line']->id] ?? 0),
                $item['quantity'],
            ));
            $totalPiasters = $values->sum(fn ($value) => (int) round($value * 100));
            $totalValue    = $totalPiasters / 100;

            $plan = $customer->is_walk_in
                ? $this->ledger->allocateToInvoice($order, $totalValue)
                : $this->ledger->allocateOldestFirst($order->tenant_id, $customer->id, $totalValue);

            $leftover     = $plan['leftover'];
            $offsetAmount = round($totalValue - $leftover, 2);
            $settlement   = $customer->is_walk_in ? 'cash' : ($data['settlement'] ?? null);

            if ($leftover > 0 && $settlement === null) {
                throw ValidationException::withMessages(['settlement' => __('messages.return_settlement_required', [
                    'amount' => number_format($leftover, 2, '.', ''),
                ])]);
            }

            $cashAmount   = $leftover > 0 && $settlement === 'cash' ? $leftover : 0;
            $creditAmount = round($leftover - $cashAmount, 2);

            if ($cashAmount > 0) {
                Gate::forUser($user)->authorize('give-cash-refund');
            }

            $productIds = $requested->map(fn ($item) => $item['line']->product_id)->unique()->sort()->values()->all();
            $this->inventory->lockAllRowsOf($productIds);
            $costs = Product::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->pluck('cost_price', 'id');

            foreach ($productIds as $productId) {
                if ($costs[$productId] === null) {
                    throw ValidationException::withMessages(['items' => __('messages.return_unknown_cost', [
                        'product' => $products[$productId]->name ?? $lines->firstWhere('product_id', $productId)->product_name,
                    ])]);
                }
            }

            $return = CustomerReturn::create([
                'tenant_id'     => $order->tenant_id,
                'store_id'      => $order->store_id,
                'customer_id'   => $customer->id,
                'order_id'      => $order->id,
                'return_number' => $this->generateReturnNumber($order->tenant_id),
                'return_date'   => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
                'total_value'   => $totalValue,
                'offset_amount' => $offsetAmount,
                'cash_amount'   => $cashAmount,
                'credit_amount' => $creditAmount,
                'status'        => CustomerReturn::STATUS_POSTED,
                'notes'         => $data['notes'] ?? null,
                'created_by'    => $user->id,
            ]);

            foreach ($plan['allocations'] as ['order' => $settled, 'amount' => $amount]) {
                $payment = Payment::create([
                    'tenant_id'          => $order->tenant_id,
                    'order_id'           => $settled->id,
                    'customer_id'        => $customer->id,
                    'amount'             => $amount,
                    'method'             => 'return_offset',
                    'counts_as_cash'     => false,
                    'is_auto_reversible' => false,
                    'customer_return_id' => $return->id,
                    'paid_at'            => now(),
                ]);

                $this->ledger->applyReturnOffset([
                    'tenant_id'      => $order->tenant_id,
                    'customer_id'    => $customer->id,
                    'store_id'       => $settled->store_id,
                    'user_id'        => $user->id,
                    'amount'         => $amount,
                    'payment_id'     => $payment->id,
                    'invoice_number' => $settled->invoice_number,
                    'return_number'  => $return->return_number,
                ]);
            }

            $leftoverEntry = [
                'tenant_id'          => $order->tenant_id,
                'customer_id'        => $customer->id,
                'store_id'           => $order->store_id,
                'user_id'            => $user->id,
                'return_number'      => $return->return_number,
                'customer_return_id' => $return->id,
            ];

            if ($leftover > 0) {
                $this->ledger->creditFromReturn($leftoverEntry + ['amount' => $leftover]);
            }

            if ($cashAmount > 0) {
                $this->ledger->payOutReturn($leftoverEntry + ['amount' => $cashAmount]);
            }

            $stockLines = [];
            foreach ($requested->values() as $index => $item) {
                $line = $item['line'];

                CustomerReturnItem::create([
                    'tenant_id'          => $order->tenant_id,
                    'customer_return_id' => $return->id,
                    'order_item_id'      => $line->id,
                    'product_id'         => $line->product_id,
                    'warehouse_id'       => $line->warehouse_id,
                    'quantity'           => $item['quantity'],
                    'conversion_factor'  => $line->conversion_factor,
                    'base_quantity'      => $item['quantity'] * $line->conversion_factor,
                    'line_value'         => $values->values()[$index],
                    'unit_cost'          => $costs[$line->product_id],
                ]);

                $stockLines[] = [
                    'product_id'    => $line->product_id,
                    'warehouse_id'  => $line->warehouse_id,
                    'base_quantity' => $item['quantity'] * $line->conversion_factor,
                    'unit_cost'     => $costs[$line->product_id],
                ];
            }

            $this->inventory->restoreAtCost(
                $stockLines, $return->id, CustomerReturn::class, $user->id,
                (string) Str::uuid(), InventoryTransaction::TYPE_CUSTOMER_RETURN
            );

            return $return->load('items');
        }, attempts: 3);
    }

    private function generateReturnNumber(int $tenantId): string
    {
        $year = now(LocalDateRange::businessTimezone())->year;

        $last = CustomerReturn::where('tenant_id', $tenantId)
            ->where('return_number', 'like', "R{$year}-%")
            ->orderByDesc('id')
            ->value('return_number');

        $lastNumber = $last ? (int) substr($last, strrpos($last, '-') + 1) : 0;

        return 'R'.$year.'-'.str_pad((string) ($lastNumber + 1), 3, '0', STR_PAD_LEFT);
    }

    private function isDuplicateReturnNumber(QueryException $e): bool
    {
        return $e->getCode() === '23000'
            && str_contains($e->getMessage(), 'customer_returns_tenant_id_return_number_unique');
    }
}
