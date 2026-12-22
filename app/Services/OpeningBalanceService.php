<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\LocalDateRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OpeningBalanceService
{
    private const MAX_NUMBER_RETRIES = 3;
    private const CUSTOMER_PREFIX = 'OB-';
    private const SUPPLIER_PREFIX = 'POB-';

    public function __construct(private LedgerService $ledger)
    {
    }

    /**
     * The first day the shop's records may be dated: its earliest opening balance,
     * or the day the shop was created if it has none.
     */
    public function startDate(int $tenantId): string
    {
        $timezone = LocalDateRange::businessTimezone();

        $openingCredit = LedgerEntry::where('tenant_id', $tenantId)->where('reference_type', 'opening')->min('created_at');

        $dates = array_filter([
            Order::where('tenant_id', $tenantId)->opening()->min('order_date'),
            PurchaseOrder::where('tenant_id', $tenantId)->opening()->min('order_date'),
            $openingCredit ? Carbon::parse($openingCredit, 'UTC')->setTimezone($timezone)->toDateString() : null,
        ]);

        if ($dates !== []) {
            return Carbon::parse(min($dates))->toDateString();
        }

        $createdAt = DB::table('tenants')->where('id', $tenantId)->value('created_at');

        return Carbon::parse($createdAt, 'UTC')->setTimezone($timezone)->toDateString();
    }

    /**
     * Brings an old debt from the previous program in as one item-less opening invoice.
     */
    public function openCustomer(Customer $customer, int $storeId, float $amount, string $date, User $user): Order
    {
        $this->assertValidInput($customer, $storeId, $amount);

        for ($attempt = 1; $attempt <= self::MAX_NUMBER_RETRIES; $attempt++) {
            try {
                return $this->openCustomerAttempt($customer, $storeId, $amount, $date, $user);
            } catch (QueryException $e) {
                if (! $this->isDuplicateInvoiceNumber($e) || $attempt === self::MAX_NUMBER_RETRIES) {
                    throw $e;
                }
            }
        }
    }

    private function openCustomerAttempt(Customer $customer, int $storeId, float $amount, string $date, User $user): Order
    {
        return DB::transaction(function () use ($customer, $storeId, $amount, $date, $user) {
            $customer = Customer::withoutGlobalScopes()->whereKey($customer->id)->lockForUpdate()->firstOrFail();

            $this->assertCustomerCanOpen($customer);

            $order = Order::create([
                'tenant_id'              => $customer->tenant_id,
                'store_id'               => $storeId,
                'customer_id'            => $customer->id,
                'kind'                   => Order::KIND_OPENING,
                'customer_name_snapshot' => $customer->name,
                'created_by'             => $user->id,
                'notes'                  => 'Opening balance',
                'discount'               => 0,
                'total'                  => round($amount, 2),
                'invoice_number'         => $this->nextNumber($customer->tenant_id),
                'order_date'             => $date,
            ]);

            $this->ledger->chargeOrder([
                'tenant_id'      => $customer->tenant_id,
                'customer_id'    => $customer->id,
                'store_id'       => $storeId,
                'order_id'       => $order->id,
                'amount'         => $order->total,
                'invoice_number' => $order->invoice_number,
                'user_id'        => $user->id,
            ]);

            return $order;
        });
    }

    /**
     * Credit a customer had in the previous program (paid in advance): one CREDIT_APPLY, no document.
     */
    public function openCustomerCredit(Customer $customer, int $storeId, float $amount, string $date, User $user): LedgerEntry
    {
        $this->assertValidInput($customer, $storeId, $amount);

        return DB::transaction(function () use ($customer, $storeId, $amount, $date, $user) {
            $customer = Customer::withoutGlobalScopes()->whereKey($customer->id)->lockForUpdate()->firstOrFail();

            $this->assertCustomerCanOpen($customer);

            return $this->ledger->openingCredit([
                'tenant_id'   => $customer->tenant_id,
                'customer_id' => $customer->id,
                'store_id'    => $storeId,
                'user_id'     => $user->id,
                'amount'      => round($amount, 2),
                'dated_at'    => LocalDateRange::startOfDay($date, LocalDateRange::businessTimezone()),
            ]);
        });
    }

    /**
     * Brings what the shop owed a supplier in the previous program in as one item-less opening purchase.
     */
    public function openSupplier(Supplier $supplier, float $amount, string $date, User $user): PurchaseOrder
    {
        $this->assertPositive($amount);

        for ($attempt = 1; $attempt <= self::MAX_NUMBER_RETRIES; $attempt++) {
            try {
                return $this->openSupplierAttempt($supplier, $amount, $date, $user);
            } catch (QueryException $e) {
                if (! $this->isDuplicatePurchaseNumber($e) || $attempt === self::MAX_NUMBER_RETRIES) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Credit the shop had with a supplier in the previous program: one credit entry, no document.
     * Same checks as the opening debt; the next purchase spends it like any other credit.
     */
    public function openSupplierCredit(Supplier $supplier, float $amount, string $date, User $user): LedgerEntry
    {
        $this->assertPositive($amount);

        return DB::transaction(function () use ($supplier, $amount, $date, $user) {
            $supplier = Supplier::withoutGlobalScopes()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();

            $this->assertSupplierCanOpen($supplier);

            return $this->ledger->supplierOpeningCredit([
                'tenant_id'   => $supplier->tenant_id,
                'supplier_id' => $supplier->id,
                'user_id'     => $user->id,
                'amount'      => round($amount, 2),
                'dated_at'    => LocalDateRange::startOfDay($date, LocalDateRange::businessTimezone()),
            ]);
        });
    }

    private function openSupplierAttempt(Supplier $supplier, float $amount, string $date, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($supplier, $amount, $date, $user) {
            $supplier = Supplier::withoutGlobalScopes()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();

            $this->assertSupplierCanOpen($supplier);

            $purchaseOrder = PurchaseOrder::create([
                'tenant_id'              => $supplier->tenant_id,
                'supplier_id'            => $supplier->id,
                'kind'                   => PurchaseOrder::KIND_OPENING,
                'supplier_name_snapshot' => $supplier->name,
                'notes'                  => 'Opening balance',
                'total'                  => round($amount, 2),
                'invoice_number'         => $this->nextSupplierNumber($supplier->tenant_id),
                'order_date'             => $date,
            ]);

            $this->ledger->purchaseCharge([
                'tenant_id'         => $supplier->tenant_id,
                'supplier_id'       => $supplier->id,
                'purchase_order_id' => $purchaseOrder->id,
                'invoice_number'    => $purchaseOrder->invoice_number,
                'total'             => $purchaseOrder->total,
                'user_id'           => $user->id,
            ]);

            return $purchaseOrder;
        });
    }

    private function assertPositive(float $amount): void
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => __('messages.opening_amount_positive')]);
        }
    }

    private function assertValidInput(Customer $customer, int $storeId, float $amount): void
    {
        $this->assertPositive($amount);

        if (! Store::where('tenant_id', $customer->tenant_id)->whereKey($storeId)->exists()) {
            throw ValidationException::withMessages(['store_id' => __('messages.opening_invalid_store')]);
        }
    }

    /**
     * A customer gets one opening — a debt or a credit — and only before any real activity.
     */
    private function assertCustomerCanOpen(Customer $customer): void
    {
        if ($customer->is_walk_in) {
            throw ValidationException::withMessages(['customer' => __('messages.opening_walk_in')]);
        }

        $orders  = Order::withoutGlobalScopes()->where('customer_id', $customer->id);
        $entries = LedgerEntry::withoutGlobalScopes()->where('customer_id', $customer->id);

        $hasOpening = (clone $orders)->opening()->whereNull('deleted_at')->exists()
            || (clone $entries)->where('reference_type', 'opening')->exists();

        if ($hasOpening) {
            throw ValidationException::withMessages(['customer' => __('messages.opening_already_exists')]);
        }

        $hasActivity = (clone $orders)->sales()->exists()
            || (clone $entries)
                ->whereNot(fn ($q) => $q->where('reference_type', 'order')->whereIn('reference_id', (clone $orders)->opening()->select('id')))
                ->exists();

        if ($hasActivity) {
            throw ValidationException::withMessages(['customer' => __('messages.opening_after_activity')]);
        }
    }

    /**
     * Same rule as customers: one opening per supplier, and only before any purchase or payment.
     */
    private function assertSupplierCanOpen(Supplier $supplier): void
    {
        $purchases = PurchaseOrder::withoutGlobalScopes()->where('supplier_id', $supplier->id);
        $entries   = LedgerEntry::withoutGlobalScopes()->where('supplier_id', $supplier->id);

        $hasOpening = (clone $purchases)->opening()->whereNull('deleted_at')->exists()
            || (clone $entries)->where('reference_type', 'opening')->exists();

        if ($hasOpening) {
            throw ValidationException::withMessages(['supplier' => __('messages.opening_supplier_already_exists')]);
        }

        $hasActivity = (clone $purchases)->purchases()->exists()
            || (clone $entries)
                ->whereNot(fn ($q) => $q->where('reference_type', PurchaseOrder::class)->whereIn('reference_id', (clone $purchases)->opening()->select('id')))
                ->exists();

        if ($hasActivity) {
            throw ValidationException::withMessages(['supplier' => __('messages.opening_supplier_after_activity')]);
        }
    }

    private function nextNumber(int $tenantId): string
    {
        return $this->nextOpeningNumber(Order::withoutGlobalScopes(), $tenantId, self::CUSTOMER_PREFIX);
    }

    private function nextSupplierNumber(int $tenantId): string
    {
        return $this->nextOpeningNumber(PurchaseOrder::withoutGlobalScopes(), $tenantId, self::SUPPLIER_PREFIX);
    }

    private function nextOpeningNumber(Builder $query, int $tenantId, string $prefix): string
    {
        $last = $query
            ->where('tenant_id', $tenantId)
            ->where('invoice_number', 'like', $prefix.'%')
            ->pluck('invoice_number')
            ->map(fn (string $number) => (int) substr($number, strlen($prefix)))
            ->max() ?? 0;

        return $prefix.str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
    }

    private function isDuplicateInvoiceNumber(QueryException $e): bool
    {
        return $e->getCode() === '23000'
            && str_contains($e->getMessage(), 'orders_tenant_id_invoice_number_unique');
    }

    private function isDuplicatePurchaseNumber(QueryException $e): bool
    {
        return $e->getCode() === '23000'
            && str_contains($e->getMessage(), 'purchase_orders_tenant_id_invoice_number_unique');
    }
}
