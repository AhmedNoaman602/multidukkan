<?php

namespace App\Services;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\CustomerReturn;
use App\Models\LedgerEntry;
use App\Models\PurchaseOrder;
use App\Models\Payment;
use App\Models\Order;
use App\Models\SupplierPayment;
use App\Models\SupplierReceipt;
use App\Models\User;
use App\Support\LocalDateRange;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
/**
 * Service for managing the financial ledger of customers and tenants.
 * 
 * This service handles all debit and credit operations, including order charges,
 * payments, reversals, and manual credits. It is responsible for calculating
 * customer balances and providing transaction history.
 * 
 * Connections:
 * - Called by {@see \App\Services\OrderService} to charge orders.
 * - Called by {@see \App\Services\PaymentService} to apply payments and overpayments.
 * - Used by {@see \App\Http\Resources\OrderResource} to resolve payment status.
 */

class LedgerService
{
    public const CUSTOMER_DEBIT_TYPES  = ['ORDER_CHARGE', 'CREDIT_CONSUMED', 'REFUND', 'CREDIT_PAYOUT', 'RECEIPT_REVERSAL'];
    public const CUSTOMER_CREDIT_TYPES = ['PAYMENT', 'CREDIT_APPLY', 'REVERSAL'];

    /**
     * Create a ledger entry representing a charge for a created customer order.
     */
    public function chargeOrder(array $data) : LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id' => $data['tenant_id'],
            'customer_id' => $data['customer_id'],
            'store_id' => $data['store_id'],
            'user_id' => $data['user_id'] ?? null,
            'type' => 'ORDER_CHARGE',
            'amount' => $data['amount'],
            'description' => 'Order charge ' . $data['invoice_number'],
            'reference_type' => 'order',
            'reference_id' => $data['order_id'],
        ]);
    }

    /**
     * Create a ledger entry representing a supplier charge for a purchase order.
     */
    public function purchaseCharge(array $data): LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'supplier_id'    => $data['supplier_id'],
            'entity_type'    => 'supplier',
            'entity_id'      => $data['supplier_id'],
            'direction'      => 'debit',
            'type'           => 'PURCHASE_CHARGE',
            'amount'         => $data['total'],
            'user_id'        => $data['user_id'] ?? null,
            'reference_type' => PurchaseOrder::class,
            'reference_id'   => $data['purchase_order_id'],
            'description' => 'Purchase order ' . $data['invoice_number'],
        ]);
    }

    /**
     * Create a ledger entry representing a customer payment applied to an order.
     */
    public function applyAmount(array $data) : LedgerEntry
    {
        return $this->createDated([
            'tenant_id' => $data['tenant_id'],
            'customer_id' => $data['customer_id'],
            'store_id' => $data['store_id'],
            'user_id' => $data['user_id'] ?? null,
            'type' => 'PAYMENT',
            'amount' => $data['amount'],
            'description' => 'Payment for order ' . $data['invoice_number'],
            'reference_type' => 'payment',
            'reference_id' => $data['payment_id'],
            'receipt_id' => $data['receipt_id'] ?? null,
        ], $data['dated_at'] ?? null);
    }

    /**
     * created_at is not fillable, so a dated row sets it before the first save.
     */
    private function createDated(array $attributes, ?\DateTimeInterface $datedAt): LedgerEntry
    {
        $entry = new LedgerEntry($attributes);
        if ($datedAt !== null) {
            $entry->created_at = $datedAt;
        }
        $entry->save();

        return $entry;
    }
   
    /**
     * Create a ledger entry representing a payment made to a supplier for a purchase order.
     */
    public function applySupplierPayment(array $data): LedgerEntry
    {
        return $this->createDated([
            'tenant_id'      => $data['tenant_id'],
            'supplier_id'    => $data['supplier_id'],
            'entity_type'    => 'supplier',
            'entity_id'      => $data['supplier_id'],
            'direction'      => 'credit',
            'type'           => 'SUPPLIER_PAYMENT',
            'amount'         => $data['amount'],
            'user_id'        => $data['user_id'] ?? null,
            'reference_type' => 'supplier_payment',
            'reference_id'   => $data['payment_id'],
            'description' => isset($data['invoice_number'])
                ? 'Payment for purchase order ' . $data['invoice_number']
                : 'Payment kept as credit',
            'supplier_receipt_id' => $data['supplier_receipt_id'] ?? null,
        ], $data['dated_at'] ?? null);
    }

    /** Supplier credit used to pay a purchase order; pairs with that payment's SUPPLIER_PAYMENT. */
    public function consumeSupplierCredit(array $data): LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'supplier_id'    => $data['supplier_id'],
            'entity_type'    => 'supplier',
            'entity_id'      => $data['supplier_id'],
            'direction'      => 'debit',
            'type'           => 'SUPPLIER_CREDIT_CONSUMED',
            'amount'         => $data['amount'],
            'user_id'        => $data['user_id'] ?? null,
            'reference_type' => 'supplier_payment',
            'reference_id'   => $data['payment_id'],
            'description'    => 'Credit applied to purchase order ' . $data['invoice_number'],
        ]);
    }

    /** Supplier credit given back when the purchase order it paid is cancelled. */
    public function restoreSupplierCredit(array $data): LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'supplier_id'    => $data['supplier_id'],
            'entity_type'    => 'supplier',
            'entity_id'      => $data['supplier_id'],
            'direction'      => 'credit',
            'type'           => 'SUPPLIER_CREDIT_RESTORED',
            'amount'         => $data['amount'],
            'user_id'        => $data['user_id'] ?? null,
            'reference_type' => 'supplier_payment',
            'reference_id'   => $data['payment_id'],
            'description'    => 'Credit restored from cancelled purchase order ' . $data['invoice_number'],
        ]);
    }

    /** A supplier return settling what we owe on a purchase order: ref its return_offset payment. */
    public function applySupplierReturnOffset(array $data): LedgerEntry
    {
        return $this->supplierReturnEntry($data, 'credit', 'SUPPLIER_RETURN', 'supplier_payment', $data['payment_id'],
            'Return '.$data['return_number'].' applied to purchase order '.$data['invoice_number']);
    }

    /** What a supplier return leaves after our debts: credit with the supplier. */
    public function creditFromSupplierReturn(array $data): LedgerEntry
    {
        return $this->supplierReturnEntry($data, 'credit', 'SUPPLIER_RETURN', 'supplier_return', $data['supplier_return_id'],
            'Return '.$data['return_number'].' kept as credit');
    }

    /** Cash the supplier hands back for a return's leftover. */
    public function refundFromSupplierReturn(array $data): LedgerEntry
    {
        return $this->supplierReturnEntry($data, 'debit', 'SUPPLIER_REFUND', 'supplier_return', $data['supplier_return_id'],
            'Cash back for return '.$data['return_number']);
    }

    /** The supplier paying back credit we held with him: a supplier debit, ref the refund row. */
    public function supplierCreditRefund(array $data): LedgerEntry
    {
        return $this->supplierReturnEntry($data, 'debit', 'SUPPLIER_REFUND', 'supplier_refund', $data['supplier_refund_id'],
            'Supplier paid back credit');
    }

    /** Undoes a supplier credit refund with the opposite entry; the original stays. */
    public function reverseSupplierCreditRefund(array $data): LedgerEntry
    {
        return $this->supplierReturnEntry($data, 'credit', 'SUPPLIER_REFUND_REVERSAL', 'supplier_refund', $data['supplier_refund_id'],
            mb_substr('Refund reversed: '.$data['reason'], 0, 255));
    }

    private function supplierReturnEntry(array $data, string $direction, string $type, string $referenceType, int $referenceId, string $description): LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'supplier_id'    => $data['supplier_id'],
            'entity_type'    => 'supplier',
            'entity_id'      => $data['supplier_id'],
            'direction'      => $direction,
            'type'           => $type,
            'amount'         => $data['amount'],
            'user_id'        => $data['user_id'] ?? null,
            'reference_type' => $referenceType,
            'reference_id'   => $referenceId,
            'description'    => $description,
        ]);
    }

    /** Credit we hold with the supplier: a negative balance, never below zero. */
    public function supplierAvailableCredit(int $tenantId, int $supplierId): float
    {
        return max(0, round(-$this->getSupplierBalance($tenantId, $supplierId), 2));
    }

    /** Credit not spent yet, even when an unpaid purchase hides it in the balance. */
    public function unspentSupplierCredit(int $tenantId, int $supplierId): float
    {
        $settled = SupplierPayment::query()
            ->selectRaw('purchase_order_id, SUM(amount) as settled')
            ->where('supplier_id', $supplierId)
            ->groupBy('purchase_order_id');

        $unpaid = PurchaseOrder::where('purchase_orders.tenant_id', $tenantId)
            ->where('purchase_orders.supplier_id', $supplierId)
            ->leftJoinSub($settled, 's', 's.purchase_order_id', '=', 'purchase_orders.id')
            ->selectRaw('COALESCE(SUM(GREATEST(purchase_orders.total - COALESCE(s.settled, 0), 0)), 0) as unpaid')
            ->value('unpaid');

        return max(0, round((float) $unpaid - $this->getSupplierBalance($tenantId, $supplierId), 2));
    }

    /**
     * Reverse a supplier payment — full void only (no partial-refund concept for
     * supplier payments). Increases what's owed back to the supplier by the payment's
     * full amount, undoing what applySupplierPayment recorded.
     */
    public function reverseSupplierPayment(array $data): LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'supplier_id'    => $data['supplier_id'],
            'entity_type'    => 'supplier',
            'entity_id'      => $data['supplier_id'],
            'direction'      => 'debit',
            'type'           => 'SUPPLIER_PAYMENT_REVERSAL',
            'amount'         => $data['amount'],
            'user_id'        => $data['user_id'] ?? null,
            'reference_type' => 'supplier_payment',
            'reference_id'   => $data['payment_id'],
            'description' => 'Payment reversed' . (isset($data['invoice_number']) ? ' for purchase order ' . $data['invoice_number'] : ''),
        ]);
    }

    /** Undoes a whole supplier receipt with one opposite entry, at the moment its own entries have. */
    public function reverseSupplierReceipt(SupplierReceipt $receipt, User $user, \DateTimeInterface $datedAt): LedgerEntry
    {
        return $this->createDated([
            'tenant_id'           => $receipt->tenant_id,
            'supplier_id'         => $receipt->supplier_id,
            'entity_type'         => 'supplier',
            'entity_id'           => $receipt->supplier_id,
            'direction'           => 'debit',
            'user_id'             => $user->id,
            'type'                => 'SUPPLIER_RECEIPT_REVERSAL',
            'amount'              => $receipt->amount,
            'description'         => 'Payment corrected',
            'reference_type'      => 'supplier_receipt',
            'reference_id'        => $receipt->id,
            'supplier_receipt_id' => $receipt->id,
        ], $datedAt);
    }

    /**
     * Create a ledger entry representing credit generated from an overpayment on an order.
     */
    public function applyCreditOverPayment(array $data) : LedgerEntry
    {
        return $this->createDated([
            'tenant_id' => $data['tenant_id'],
            'customer_id' => $data['customer_id'],
            'store_id' => $data['store_id'],
            'user_id' => $data['user_id'] ?? null,
            'type' => 'CREDIT_APPLY',
            'amount' => $data['amount'],
            'description' => 'Overpayment credit for order ' . $data['invoice_number'],
            'reference_type' => 'payment',
            'reference_id' => $data['payment_id'],
            'receipt_id' => $data['receipt_id'] ?? null,
        ], $data['dated_at'] ?? null);
    }

    /** Undoes a whole receipt with one opposite entry, at the moment its own entries have. */
    public function reverseReceipt(CustomerReceipt $receipt, User $user, \DateTimeInterface $datedAt): LedgerEntry
    {
        return $this->createDated([
            'tenant_id'      => $receipt->tenant_id,
            'customer_id'    => $receipt->customer_id,
            'store_id'       => $receipt->store_id,
            'user_id'        => $user->id,
            'type'           => 'RECEIPT_REVERSAL',
            'amount'         => $receipt->amount,
            'description'    => 'Payment corrected',
            'reference_type' => 'customer_receipt',
            'reference_id'   => $receipt->id,
            'receipt_id'     => $receipt->id,
        ], $datedAt);
    }

    /**
     * Create a ledger entry representing a reversal of a customer order charge when the order is cancelled.
     */
    public function reverseOrder(array $data) : LedgerEntry 
    {
        return LedgerEntry::create([
            'tenant_id' => $data['tenant_id'],
            'customer_id' => $data['customer_id'],
            'store_id' => $data['store_id'],
            'user_id' => $data['user_id'] ?? null,
            'type' => 'REVERSAL',
            'amount' => $data['amount'],
            'description' => 'Reversal for cancelled order ' . $data['invoice_number'],
            'reference_type' => 'order',
            'reference_id' => $data['order_id'],
        ]);
    }

    /**
     * Create a ledger entry representing a reversal of a supplier purchase order when cancelled.
     */
    public function reversePurchaseOrder(array $data) : LedgerEntry 
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'supplier_id'    => $data['supplier_id'],
            'entity_type'    => 'supplier',
            'entity_id'      => $data['supplier_id'],
            'direction'      => 'credit',
            'type'           => 'PURCHASE_REVERSAL',
            'amount'         => $data['amount'],
            'user_id'        => $data['user_id'] ?? null,
            'reference_type' => PurchaseOrder::class,
            'reference_id'   => $data['purchase_order_id'],
            'description' => 'Purchase order ' . $data['invoice_number'],
        ]);
    }

    /**
     * Calculate a customer's total outstanding balance.
     * Outstanding Balance = Total Debits (charges/refunds/credits consumed) - Total Credits (payments/reversals/credit applications).
     */
    public function getBalance(int $tenantId, int $customerId) : float
    {
        $debits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('type', self::CUSTOMER_DEBIT_TYPES)
            ->sum('amount');

        $credits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('type', self::CUSTOMER_CREDIT_TYPES)
            ->sum('amount');

        return round($debits - $credits, 2);
    }

    /**
 * Calculate outstanding balances for multiple customers in a single batched query.
 * Returns an associative array: [customer_id => balance].
 */
public function getBalancesForCustomers(int $tenantId, array $customerIds): array
{
    $debits = LedgerEntry::where('tenant_id', $tenantId)
        ->whereIn('customer_id', $customerIds)
        ->whereIn('type', self::CUSTOMER_DEBIT_TYPES)
        ->groupBy('customer_id')
        ->selectRaw('customer_id, SUM(amount) as total')
        ->pluck('total', 'customer_id');

    $credits = LedgerEntry::where('tenant_id', $tenantId)
        ->whereIn('customer_id', $customerIds)
        ->whereIn('type', self::CUSTOMER_CREDIT_TYPES)
        ->groupBy('customer_id')
        ->selectRaw('customer_id, SUM(amount) as total')
        ->pluck('total', 'customer_id');

    $balances = [];
    foreach ($customerIds as $id) {
        $debit = $debits[$id] ?? 0;
        $credit = $credits[$id] ?? 0;
        $balances[$id] = round($debit - $credit, 2);
    }

    return $balances;
}

    /**
     * A customer's balance at the start of a day in the shop's calendar: the statement's opening balance.
     */
    public function balanceBefore(int $tenantId, int $customerId, string $date): float
    {
        $debits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('type', self::CUSTOMER_DEBIT_TYPES)
            ->where($this->datedBefore($date))
            ->sum('amount');

        $credits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('type', self::CUSTOMER_CREDIT_TYPES)
            ->where($this->datedBefore($date))
            ->sum('amount');

        return round($debits - $credits, 2);
    }

    /**
     * A supplier's balance at the start of a day in the shop's calendar (positive = we owe the supplier).
     */
    public function supplierBalanceBefore(int $tenantId, int $supplierId, string $date): float
    {
        $debits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('entity_type', 'supplier')
            ->where('entity_id', $supplierId)
            ->where('direction', 'debit')
            ->where($this->datedBefore($date))
            ->sum('amount');

        $credits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('entity_type', 'supplier')
            ->where('entity_id', $supplierId)
            ->where('direction', 'credit')
            ->where($this->datedBefore($date))
            ->sum('amount');

        return round($debits - $credits, 2);
    }

    /**
     * Entries dated from $from to $to inclusive, by the same rule as balanceBefore().
     */
    public function datedBetween(string $from, string $to): \Closure
    {
        $before = $this->datedBefore(Carbon::parse($to)->addDay()->toDateString());
        $earlier = $this->datedBefore($from);

        return fn (Builder $query) => $query->where($before)->whereNot($earlier);
    }

    /**
     * The statement day of one entry: a sale's or purchase's invoice date, otherwise the shop day it was entered on.
     */
    public function entryDay(string $type, ?string $orderDate, \DateTimeInterface $createdAt): string
    {
        return in_array($type, ['ORDER_CHARGE', 'PURCHASE_CHARGE'], true) && $orderDate !== null
            ? Carbon::parse($orderDate)->toDateString()
            : Carbon::instance($createdAt)->setTimezone(LocalDateRange::businessTimezone())->toDateString();
    }

    /**
     * A sale or purchase is dated by its invoice date; every other entry by the shop day it was entered on.
     */
    private function datedBefore(string $date): \Closure
    {
        $day      = Carbon::parse($date)->toDateString();
        $dayStart = LocalDateRange::startOfDay($day, LocalDateRange::businessTimezone());

        return fn (Builder $query) => $query
            ->where(fn (Builder $sale) => $sale
                ->where('ledger_entries.type', 'ORDER_CHARGE')
                ->whereExists(fn ($order) => $order
                    ->from('orders')
                    ->whereColumn('orders.id', 'ledger_entries.reference_id')
                    ->where('orders.order_date', '<', $day)))
            ->orWhere(fn (Builder $purchase) => $purchase
                ->where('ledger_entries.type', 'PURCHASE_CHARGE')
                ->whereExists(fn ($order) => $order
                    ->from('purchase_orders')
                    ->whereColumn('purchase_orders.id', 'ledger_entries.reference_id')
                    ->where('purchase_orders.order_date', '<', $day)))
            ->orWhere(fn (Builder $other) => $other
                ->whereNotIn('ledger_entries.type', ['ORDER_CHARGE', 'PURCHASE_CHARGE'])
                ->where('ledger_entries.created_at', '<', $dayStart));
    }

    /**
     * Calculate a supplier's total outstanding balance by summing debits and subtracting credits in their direction.
     */
    public function getSupplierBalance(int $tenantId, int $supplierId): float
    {
        $debits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('entity_type', 'supplier')
            ->where('entity_id', $supplierId)
            ->where('direction', 'debit')
            ->sum('amount');

        $credits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('entity_type', 'supplier')
            ->where('entity_id', $supplierId)
            ->where('direction', 'credit')
            ->sum('amount');

        return round($debits - $credits, 2);
    }

    public function getBalancesForSuppliers(int $tenantId, array $supplierIds): array{
        $debits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('entity_type', 'supplier')
            ->whereIn('entity_id', $supplierIds)
            ->where('direction', 'debit')
            ->groupBy('entity_id')
            ->selectRaw('entity_id, SUM(amount) as total')
            ->pluck('total', 'entity_id');

        $credits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('entity_type', 'supplier')
            ->whereIn('entity_id', $supplierIds)
            ->where('direction', 'credit')
            ->groupBy('entity_id')
            ->selectRaw('entity_id, SUM(amount) as total')
            ->pluck('total', 'entity_id');

        $balances = [];
        foreach ($supplierIds as $id) {
            $debit = $debits[$id] ?? 0;
            $credit = $credits[$id] ?? 0;
            $balances[$id] = round($debit - $credit, 2);
        }

        return $balances;
    }

    /**
     * One page of ledger entries, newest first, for a customer or a supplier under the specified tenant.
     */
    public function getHistory(int $tenantId, ?int $customerId = null, ?int $supplierId = null): LengthAwarePaginator
    {
        $query = LedgerEntry::where('tenant_id', $tenantId);

        if ($supplierId) {
            $query->where('entity_type', 'supplier')
                  ->where('entity_id', $supplierId)
                  ->whereNotExists(LedgerEntry::supplierReceiptReplaced());
        } else {
            $query->where('customer_id', $customerId)
                  ->whereNotExists(LedgerEntry::receiptReplaced());
        }

        return $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10, ['id', 'type', 'amount', 'description', 'reference_type', 'reference_id', 'created_at']);
    }

    /**
     * Create a ledger entry representing manually applied credit for a customer.
     */
    public function addCredit(array $data) : LedgerEntry 
    {
        return $this->createDated([
            'tenant_id' => $data['tenant_id'],
            'customer_id' => $data['customer_id'],
            'store_id' => $data['store_id'],
            'user_id' => $data['user_id'] ?? null,
            'type' => 'CREDIT_APPLY',
            'amount' => $data['amount'],
            'description' => $data['description'] ?? 'Manual credit',
            'reference_type' => 'manual',
            'reference_id' => $data['customer_id'],
            'receipt_id' => $data['receipt_id'] ?? null,
        ], $data['dated_at'] ?? null);
    }

    /**
     * Credit a customer had in the previous program, dated the eve of go-live (the moment given).
     */
    public function openingCredit(array $data): LedgerEntry
    {
        $entry = new LedgerEntry([
            'tenant_id'      => $data['tenant_id'],
            'customer_id'    => $data['customer_id'],
            'store_id'       => $data['store_id'],
            'user_id'        => $data['user_id'] ?? null,
            'type'           => 'CREDIT_APPLY',
            'amount'         => $data['amount'],
            'description'    => 'Opening credit',
            'reference_type' => 'opening',
            'reference_id'   => $data['customer_id'],
        ]);
        $entry->created_at = $data['dated_at'];
        $entry->save();

        return $entry;
    }

    /**
     * Credit the shop had with a supplier in the previous program, dated the eve of go-live (the moment given).
     */
    public function supplierOpeningCredit(array $data): LedgerEntry
    {
        $entry = new LedgerEntry([
            'tenant_id'      => $data['tenant_id'],
            'supplier_id'    => $data['supplier_id'],
            'entity_type'    => 'supplier',
            'entity_id'      => $data['supplier_id'],
            'direction'      => 'credit',
            'user_id'        => $data['user_id'] ?? null,
            'type'           => 'SUPPLIER_OPENING_CREDIT',
            'amount'         => $data['amount'],
            'description'    => 'Opening credit',
            'reference_type' => 'opening',
            'reference_id'   => $data['supplier_id'],
        ]);
        $entry->created_at = $data['dated_at'];
        $entry->save();

        return $entry;
    }

    /**
     * Create a ledger entry representing credit consumed when credit is used to pay for an order.
     */
    public function consumeCredit(array $data): LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'customer_id'    => $data['customer_id'],
            'store_id'       => $data['store_id'],
            'user_id'        => $data['user_id'] ?? null,
            'type'           => 'CREDIT_CONSUMED',
            'amount'         => $data['amount'],
            'description'    => 'Credit applied to order ' . $data['invoice_number'],
            'reference_type' => 'payment',
            'reference_id'   => $data['payment_id'],
        ]);
    }

    /**
 * Restore credit to customer when an order paid via credit is cancelled.
 * Reverses the CREDIT_CONSUMED entry by creating a new CREDIT_APPLY entry.
 */
public function restoreCredit(array $data): LedgerEntry
{
    return LedgerEntry::create([
        'tenant_id'      => $data['tenant_id'],
        'customer_id'    => $data['customer_id'],
        'store_id'       => $data['store_id'],
        'user_id'        => $data['user_id'] ?? null,
        'type'           => 'CREDIT_APPLY',
        'amount'         => $data['amount'],
        'description'    => 'Credit restored — cancelled order ' . $data['invoice_number'],
        'reference_type' => 'order',
        'reference_id'   => $data['order_id'],
    ]);
}

    /** A customer return settling an unpaid invoice: the PAYMENT entry of its return_offset payment. */
    public function applyReturnOffset(array $data): LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'customer_id'    => $data['customer_id'],
            'store_id'       => $data['store_id'],
            'user_id'        => $data['user_id'] ?? null,
            'type'           => 'PAYMENT',
            'amount'         => $data['amount'],
            'description'    => 'Return ' . $data['return_number'] . ' applied to order ' . $data['invoice_number'],
            'reference_type' => 'payment',
            'reference_id'   => $data['payment_id'],
        ]);
    }

    /** What a customer return leaves after its offsets: credit on the customer's account. */
    public function creditFromReturn(array $data): LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'customer_id'    => $data['customer_id'],
            'store_id'       => $data['store_id'],
            'user_id'        => $data['user_id'] ?? null,
            'type'           => 'CREDIT_APPLY',
            'amount'         => $data['amount'],
            'description'    => 'Credit from return ' . $data['return_number'],
            'reference_type' => 'customer_return',
            'reference_id'   => $data['customer_return_id'],
        ]);
    }

    /**
     * What cancelling this invoice gives back. Expects the order's payments loaded — under
     * lock when cancelling, so the amounts are the ones that get written.
     *
     * Every cancel restores store credit and reverses the rest of the charge, so the balance
     * drops by the total. A cash settlement then refunds the cash paid (a debit again), and
     * the restored store credit is paid out only if that much credit is available by then.
     */
    public function cancellationSummary(Order $order): array
    {
        $net      = fn ($p) => (float) $p->amount - (float) ($p->refunded_amount ?? 0);
        $payments = $order->payments;

        $total      = round((float) $order->total, 2);
        $cashPaid   = round($payments->where('counts_as_cash', true)->sum($net), 2);
        $creditPaid = round($payments->where('is_auto_reversible', true)->sum($net), 2);
        $offsets    = round($payments->where('method', 'return_offset')->sum($net), 2);
        $refundable = round($cashPaid + $creditPaid, 2);

        $activeReturnIds = CustomerReturn::whereIn('id', $payments->pluck('customer_return_id')->filter()->unique())
            ->where('status', CustomerReturn::STATUS_POSTED)
            ->pluck('id');
        $activeOffsets = round($payments->whereIn('customer_return_id', $activeReturnIds)->sum($net), 2);
        $hasActiveReturn = CustomerReturn::where('order_id', $order->id)
            ->where('status', CustomerReturn::STATUS_POSTED)
            ->exists();

        $balanceBeforePayout = round($this->getBalance($order->tenant_id, $order->customer_id) - $total + $cashPaid, 2);
        $availableForPayout  = max(0, -$balanceBeforePayout);

        $otherUnpaid = $refundable > 0
            && ! $order->customer->is_walk_in
            && Order::where('tenant_id', $order->tenant_id)
                ->where('customer_id', $order->customer_id)
                ->whereKeyNot($order->id)
                ->whereUnpaid()
                ->exists();

        return [
            'total'                 => $total,
            'cash_paid'             => $cashPaid,
            'credit_paid'           => $creditPaid,
            'refundable'            => $refundable,
            'unpaid_reversed'       => max(0, round($total - $cashPaid - $creditPaid - $offsets, 2)),
            'settlement_required'   => $refundable > 0,
            'settlements'           => $order->customer->is_walk_in ? ['cash'] : ['cash', 'credit'],
            'cash_payout_available' => $creditPaid <= $availableForPayout,
            'available_for_payout'  => $availableForPayout,
            'credit_blocked_reason' => $otherUnpaid ? 'other_unpaid_invoices' : null,
            'blocked_reason'        => match (true) {
                $hasActiveReturn   => 'has_returns',
                $activeOffsets > 0 => 'return_offset',
                default            => null,
            },
        ];
    }

    /** Credit the customer can use or be paid out: a negative balance, never below zero. */
    public function availableCredit(int $tenantId, int $customerId): float
    {
        return max(0, round(-$this->getBalance($tenantId, $customerId), 2));
    }

    /**
     * Credit the customer still holds, also while other invoices are unpaid: what those invoices
     * owe minus the balance. availableCredit() is 0 as soon as the customer owes more than that.
     */
    public function unspentCredit(int $tenantId, int $customerId): float
    {
        $unpaid = $this->orderPaymentTotals(
            Order::where('orders.tenant_id', $tenantId)->where('orders.customer_id', $customerId)
        )['unpaid'];

        return max(0, round($unpaid - $this->getBalance($tenantId, $customerId), 2));
    }

    /**
     * What each invoice lost when payments were corrected: the original pieces minus the ones there now.
     *
     * @return array<int, float> order id => amount
     */
    public function lostToCorrections(int $tenantId, int $customerId): array
    {
        return Payment::withTrashed()
            ->join('customer_receipts', 'customer_receipts.id', '=', 'payments.receipt_id')
            ->where('payments.tenant_id', $tenantId)
            ->where('payments.customer_id', $customerId)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $original) => $original
                    ->whereNotNull('payments.deleted_at')
                    ->whereNull('customer_receipts.replaces_receipt_id'))
                ->orWhere(fn (Builder $current) => $current
                    ->whereNull('payments.deleted_at')
                    ->whereNotNull('customer_receipts.replaces_receipt_id')))
            ->groupBy('payments.order_id')
            ->selectRaw('payments.order_id, SUM(CASE WHEN payments.deleted_at IS NULL THEN -payments.amount ELSE payments.amount END) as lost')
            ->pluck('lost', 'order_id')
            ->map(fn ($lost) => round((float) $lost, 2))
            ->all();
    }

    /**
     * What each purchase lost when payments were corrected: the original pieces minus the ones that
     * replaced them. A cancelled piece is soft-deleted too, so only the receipt tells the two apart.
     *
     * @return array<int, float> purchase order id => amount
     */
    public function purchasesLostToCorrections(int $tenantId, int $supplierId): array
    {
        return SupplierPayment::withTrashed()
            ->join('supplier_receipts', 'supplier_receipts.id', '=', 'supplier_payments.supplier_receipt_id')
            ->where('supplier_payments.tenant_id', $tenantId)
            ->where('supplier_payments.supplier_id', $supplierId)
            ->whereNotNull('supplier_payments.purchase_order_id')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $original) => $original
                    ->whereNotNull('supplier_receipts.deleted_at')
                    ->whereNull('supplier_receipts.replaces_receipt_id'))
                ->orWhere(fn (Builder $current) => $current
                    ->whereNull('supplier_receipts.deleted_at')
                    ->whereNotNull('supplier_receipts.replaces_receipt_id')))
            ->groupBy('supplier_payments.purchase_order_id')
            ->selectRaw('supplier_payments.purchase_order_id, SUM(CASE WHEN supplier_receipts.deleted_at IS NULL THEN -supplier_payments.amount ELSE supplier_payments.amount END) as lost')
            ->pluck('lost', 'purchase_order_id')
            ->map(fn ($lost) => round((float) $lost, 2))
            ->all();
    }

    public function allocateOldestFirst(int $tenantId, int $customerId, float $amount, ?int $excludeOrderId = null): array
    {
        $remaining   = round($amount, 2);
        $allocations = [];

        $orders = Order::where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->when($excludeOrderId !== null, fn ($query) => $query->whereKeyNot($excludeOrderId))
            ->whereUnpaid()
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($orders as $order) {
            if ($remaining <= 0) {
                break;
            }

            $owed = $this->owedOn($order);

            if ($owed <= 0) {
                continue;
            }

            $amountForOrder = min($remaining, $owed);
            $allocations[]  = ['order' => $order, 'amount' => $amountForOrder];
            $remaining      = round($remaining - $amountForOrder, 2);
        }

        return ['allocations' => $allocations, 'leftover' => $remaining];
    }

    /**
     * Same plan as allocateOldestFirst, but for one invoice only. The walk-in account is shared
     * by strangers, so a walk-in return may settle only its own invoice. The caller holds the
     * customer and invoice locks.
     */
    public function allocateToInvoice(Order $order, float $amount): array
    {
        $remaining = round($amount, 2);
        $owed      = $this->owedOn($order);

        if ($remaining <= 0 || $owed <= 0) {
            return ['allocations' => [], 'leftover' => $remaining];
        }

        $amountForOrder = min($remaining, $owed);

        return [
            'allocations' => [['order' => $order, 'amount' => $amountForOrder]],
            'leftover'    => round($remaining - $amountForOrder, 2),
        ];
    }

    /**
     * The invoice first, then the customer's other unpaid invoices oldest first: the same order as
     * a payment made against a chosen invoice. The caller holds the customer and invoice locks.
     */
    public function allocateInvoiceFirst(Order $order, float $amount): array
    {
        $own = $this->allocateToInvoice($order, $amount);

        if ($own['leftover'] <= 0) {
            return $own;
        }

        $rest = $this->allocateOldestFirst($order->tenant_id, $order->customer_id, $own['leftover'], $order->id);

        return [
            'allocations' => array_merge($own['allocations'], $rest['allocations']),
            'leftover'    => $rest['leftover'],
        ];
    }

    private function owedOn(Order $order): float
    {
        $alreadyPaid = round(
            Payment::where('order_id', $order->id)->lockForUpdate()->sum(DB::raw('amount - COALESCE(refunded_amount, 0)')),
            2
        );

        return round($order->total - $alreadyPaid, 2);
    }

    /**
     * Where an amount paid to a supplier would go, nothing written: $first if given, then his
     * other unpaid purchase orders oldest first. With $lock the caller is in a transaction
     * holding the supplier lock, and the lock of $first.
     *
     * @return array{allocations: list<array{order: PurchaseOrder, amount: float}>, leftover: float}
     */
    public function allocateOldestPurchasesFirst(int $tenantId, int $supplierId, float $amount, bool $lock, ?PurchaseOrder $first = null): array
    {
        $remaining   = round($amount, 2);
        $allocations = [];

        $others = PurchaseOrder::where('tenant_id', $tenantId)
            ->where('supplier_id', $supplierId)
            ->when($first !== null, fn ($query) => $query->whereKeyNot($first->id))
            ->whereUnpaid()
            ->orderBy('created_at')
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();

        foreach (array_filter([$first, ...$others]) as $candidate) {
            if ($remaining <= 0) break;

            $owed = $this->owedOnPurchase($candidate);
            if ($owed <= 0) continue;

            $amountForOrder = min($remaining, $owed);
            $allocations[]  = ['order' => $candidate, 'amount' => $amountForOrder];
            $remaining      = round($remaining - $amountForOrder, 2);
        }

        return ['allocations' => $allocations, 'leftover' => $remaining];
    }

    public function allocatePurchaseOrderFirst(PurchaseOrder $order, float $amount, bool $lock): array
    {
        return $this->allocateOldestPurchasesFirst($order->tenant_id, $order->supplier_id, $amount, $lock, $order);
    }

    public function owedOnPurchase(PurchaseOrder $order): float
    {
        $alreadyPaid = round((float) SupplierPayment::where('purchase_order_id', $order->id)->sum('amount'), 2);

        return round($order->total - $alreadyPaid, 2);
    }

    /**
     * Pay a return's leftover out in cash: one CREDIT_PAYOUT referencing the return, written in
     * the return's transaction right after its CREDIT_APPLY of at least this amount. It pays out
     * only what that return just credited, so it needs no balance cap and works for walk-ins.
     */
    public function payOutReturn(array $data): LedgerEntry
    {
        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'customer_id'    => $data['customer_id'],
            'store_id'       => $data['store_id'],
            'user_id'        => $data['user_id'] ?? null,
            'type'           => 'CREDIT_PAYOUT',
            'amount'         => $data['amount'],
            'description'    => 'Return '.$data['return_number'].' paid out in cash',
            'reference_type' => 'customer_return',
            'reference_id'   => $data['customer_return_id'],
        ]);
    }

    /**
     * Pay customer credit out in cash: one CREDIT_PAYOUT (customer debit), no payment row.
     * The customer lock comes first, before any plain read, so the available credit is
     * read after every transaction that held the customer has committed.
     */
    public function payOutCredit(array $data): LedgerEntry
    {
        return DB::transaction(function () use ($data) {
            $customer = Customer::where('tenant_id', $data['tenant_id'])
                ->whereKey($data['customer_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($customer->is_walk_in) {
                throw ValidationException::withMessages([
                    'customer_id' => __('messages.credit_payout_walk_in'),
                ]);
            }

            $amount    = round((float) $data['amount'], 2);
            $available = $this->availableCredit($customer->tenant_id, $customer->id);

            if ($amount <= 0 || $amount > $available) {
                throw ValidationException::withMessages([
                    'amount' => __('messages.credit_payout_exceeds_available', [
                        'available' => number_format($available, 2, '.', ''),
                    ]),
                ]);
            }

            return LedgerEntry::create([
                'tenant_id'      => $customer->tenant_id,
                'customer_id'    => $customer->id,
                'store_id'       => $data['store_id'] ?? null,
                'user_id'        => $data['user_id'] ?? null,
                'type'           => 'CREDIT_PAYOUT',
                'amount'         => $amount,
                'description'    => $data['description'] ?? 'Customer credit paid out in cash',
                'reference_type' => $data['reference_type'],
                'reference_id'   => $data['reference_id'],
            ]);
        }, attempts: 3);
    }

    /**
     * Cash refundable balance for a whole order — net cash (non-credit) payments minus what's already refunded.
     */
    public function refundableForOrder(int $orderId): float
    {
        return round(
            Payment::where('order_id', $orderId)
                ->cashOnly()
                ->sum(DB::raw('amount - COALESCE(refunded_amount, 0)')),
            2
        );
    }

    /**
     * Cash refundable balance for a single payment. Non-cash payments (store credit,
     * return offsets) are never cash-refundable — callers must check counts_as_cash separately.
     */
    public function refundableForPayment(Payment $payment): float
    {
        return round($payment->amount - ($payment->refunded_amount ?? 0), 2);
    }

    /**
     * Process a cash refund for a customer.
     * Eagerly validates that the refund amount does not exceed the total paid amount (either for a specific payment or across the whole order),
     * updates the payment records with the refunded amount, and creates a ledger refund entry.
     *
     * Locks: customer (L0) → order → payments, the same order as cancel and payments.
     * A cancelled invoice is refused on the locked order row, so a refund that passed
     * validation while a cancel was running fails once the cancel commits. Payments are
     * locked before refunded_amount is read, so two refunds can't both use a stale value.
     */
    public function issueRefund(array $data): LedgerEntry
    {
        return DB::transaction(function() use ($data){

        Customer::where('tenant_id', $data['tenant_id'])->whereKey($data['customer_id'])->lockForUpdate()->firstOrFail();

        $byPayment = !empty($data['payment_id_target']);
        $orderId   = $byPayment
            ? Payment::whereKey($data['payment_id_target'])->value('order_id')
            : ($data['order_id'] ?? null);

        if ($orderId !== null && Order::withTrashed()->lockForUpdate()->find($orderId)?->trashed()) {
            throw ValidationException::withMessages([
                ($byPayment ? 'payment_id_target' : 'order_id') => __('messages.refund_order_cancelled'),
            ]);
        }

        if (!empty($data['payment_id_target'])) {
            $payment = Payment::withTrashed()->lockForUpdate()->findOrFail($data['payment_id_target']);
            if ($payment->trashed()) {
                throw ValidationException::withMessages([
                    'payment_id_target' => __('messages.receipt_changed'),
                ]);
            }
            if (! $payment->counts_as_cash) {
                throw ValidationException::withMessages([
                    'payment' => __('messages.credit_payment_no_cash_refund')
                ]);
            }
            $available = $this->refundableForPayment($payment);

            if ($data['amount'] > $available) {
                throw ValidationException::withMessages([
                    'amount' => __('messages.refund_exceeds_payment', ['available' => $available])
                ]);
            }
            $payment->increment('refunded_amount', $data['amount']);

            $refType = 'payment';
            $refId   = $payment->id;

        } elseif(!empty($data['order_id']))  {
            $payments = Payment::where('order_id', $data['order_id'])
                ->cashOnly()
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            $totalPaid = round($payments->sum(fn ($p) => $this->refundableForPayment($p)), 2);

            if ($data['amount'] > $totalPaid) {
                throw ValidationException::withMessages([
                    'amount' => __('messages.refund_exceeds_total_paid', ['total' => $totalPaid]),
                ]);
            }

            $remaining = $data['amount'];

            foreach ($payments as $payment) {
                if ($remaining <= 0) break;
                $available = $this->refundableForPayment($payment);
                if ($available <= 0) continue;
                
                $toRefund = min($available, $remaining);
                $payment->increment('refunded_amount', $toRefund);
                $remaining -= $toRefund;
            }

            $refType = 'order';
            $refId   = $data['order_id'];
        } else {
            throw ValidationException::withMessages([
                'order_id' => __('messages.refund_select_order_or_payment'),
            ]);
        }

        return LedgerEntry::create([
            'tenant_id'      => $data['tenant_id'],
            'customer_id'    => $data['customer_id'],
            'store_id'       => $data['store_id'],
            'user_id'        => $data['user_id'] ?? null,
            'type'           => 'REFUND',
            'amount'         => $data['amount'],
            'description'    => 'Cash refund — ' . ($data['notes'] ?? $data['method']),
            'reference_type' => $refType,
            'reference_id'   => $refId,
        ]);
        }, attempts: 3);
    }

    /**
     * Calculate the net remaining credit balance for a customer (Total Credits Applied - Total Credits Consumed).
     */
    public function getCreditBalance(int $tenantId, int $customerId): float
    {
        $credits = LedgerEntry::where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('type', ['CREDIT_APPLY'])
            ->whereNotExists(LedgerEntry::receiptReplaced())
            ->sum('amount');

        $consumed = LedgerEntry::where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('type', ['CREDIT_CONSUMED', 'CREDIT_PAYOUT'])
            ->sum('amount');

        return max(0, round($credits - $consumed, 2));
    }

    public function orderPaymentTotals(Builder $orders): array
    {
        $settled = Payment::query()
            ->selectRaw('order_id, SUM(amount - COALESCE(refunded_amount, 0)) as settled')
            ->groupBy('order_id');

        $row = $orders
            ->leftJoinSub($settled, 's', 's.order_id', '=', 'orders.id')
            ->selectRaw('COALESCE(SUM(orders.total), 0) as total,
                COALESCE(SUM(LEAST(orders.total, COALESCE(s.settled, 0))), 0) as paid,
                COALESCE(SUM(GREATEST(orders.total - COALESCE(s.settled, 0), 0)), 0) as unpaid')
            ->first();

        return [
            'total'  => round((float) $row->total, 2),
            'paid'   => round((float) $row->paid, 2),
            'unpaid' => round((float) $row->unpaid, 2),
        ];
    }

    // Gross, on the payment's own date: a later refund is a cash outflow on its own date
    // (cashOutflows), never a reduction of the day the money came in.
    public function settlementBreakdown(Collection $payments): array
    {
        $amount = fn ($p) => (float) $p->amount;

        $cash          = round($payments->where('counts_as_cash', true)->sum($amount), 2);
        $credit        = round($payments->where('is_auto_reversible', true)->sum($amount), 2);
        $returnOffsets = round($payments->where('method', 'return_offset')->sum($amount), 2);

        return [
            'cash'           => $cash,
            'credit'         => $credit,
            'return_offsets' => $returnOffsets,
            'total'          => round($cash + $credit + $returnOffsets, 2),
        ];
    }

    /** Customer cash paid out between two instants, by the date it was paid out. */
    public function cashOutflows(int $tenantId, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $sums = LedgerEntry::where('tenant_id', $tenantId)
            ->whereIn('type', ['REFUND', 'CREDIT_PAYOUT'])
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('type')
            ->selectRaw('type, SUM(amount) as total')
            ->pluck('total', 'type');

        return [
            'refunded'        => round((float) ($sums['REFUND'] ?? 0), 2),
            'credit_paid_out' => round((float) ($sums['CREDIT_PAYOUT'] ?? 0), 2),
        ];
    }
}
