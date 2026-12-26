<?php

namespace App\Services;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierReceipt;
use App\Models\SupplierRefund;
use App\Models\User;
use App\Models\PurchaseOrder;
use App\Support\LocalDateRange;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use App\Services\LedgerService;
use Illuminate\Validation\ValidationException;
class SupplierPaymentService
{
    public function __construct(
        protected LedgerService $ledger,
        protected IdempotencyService $idempotency,
    ) {}

    public function processSupplierPayment(array $data , User $user) : array {
        return DB::transaction(function () use ($data , $user) {
            $idempotency = $this->idempotency->reserve($user, $data['idempotency_key'] ?? null, 'supplier_payment', $this->keyDetails($data));
            if ($idempotency?->payment_ids !== null) {
                return SupplierPayment::withTrashed()->whereKey($idempotency->payment_ids)->orderBy('id')->get()->all();
            }

            $supplier = Supplier::where('tenant_id', $user->tenant_id)->whereKey($data['supplier_id'])->lockForUpdate()->firstOrFail();

            $receipt  = $this->applyPayment($supplier, $data, $user, LocalDateRange::paidAtFor($data['paid_on'] ?? null));
            $payments = $receipt->payments->all();

            $idempotency?->update(['payment_ids' => array_map(fn (SupplierPayment $p) => $p->id, $payments)]);

            return $payments;
        }, attempts: 3);
    }

    /**
     * Same rules as customer payments: the chosen purchase order first, then the oldest unpaid
     * ones, and whatever is left is kept as credit with the supplier (a row with no purchase order).
     * No transaction of its own: the caller holds one and has locked the supplier.
     */
    public function applyPayment(Supplier $supplier, array $data, User $user, CarbonInterface $paidAt): SupplierReceipt
    {
        $chosen = empty($data['purchase_order_id']) ? null : $this->lockChosenPurchase($supplier, (int) $data['purchase_order_id']);
        $amount = round((float) $data['amount'], 2);
        $plan   = $this->split($supplier->tenant_id, $supplier->id, $chosen, $amount, true);

        $receipt = SupplierReceipt::create([
            'tenant_id'   => $supplier->tenant_id,
            'supplier_id' => $supplier->id,
            'user_id'     => $user->id,
            'amount'      => $amount,
            'method'      => $data['method'],
            'paid_at'     => $paidAt,
            'source'      => $chosen === null ? SupplierReceipt::SOURCE_BALANCE : SupplierReceipt::SOURCE_PURCHASE,
        ]);

        $payments = [];

        foreach ($plan['allocations'] as ['order' => $order, 'amount' => $piece]) {
            $payments[] = $this->recordPayment($order, $supplier->id, $piece, $data['method'], $user, $receipt);
        }

        if ($plan['leftover'] > 0) {
            $payments[] = $this->recordPayment(null, $supplier->id, $plan['leftover'], $data['method'], $user, $receipt);
        }

        return $receipt->setRelation('payments', new Collection($payments));
    }

    private function lockChosenPurchase(Supplier $supplier, int $purchaseOrderId): PurchaseOrder
    {
        $order = PurchaseOrder::lockForUpdate()->findOrFail($purchaseOrderId);

        if ((int) $order->supplier_id !== $supplier->id) {
            throw ValidationException::withMessages([
                'purchase_order_id' => __('messages.purchase_order_supplier_mismatch')
            ]);
        }

        if ($this->owedOn($order) <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('messages.order_already_fully_paid'),
            ]);
        }

        return $order;
    }

    /**
     * The details a retry must repeat. Keep the order: it is part of the hash.
     */
    private function keyDetails(array $data): array
    {
        return [
            'supplier_id'       => (int) $data['supplier_id'],
            'purchase_order_id' => isset($data['purchase_order_id']) ? (int) $data['purchase_order_id'] : null,
            'amount'            => number_format((float) $data['amount'], 2, '.', ''),
            'method'            => $data['method'],
            'paid_on'           => $data['paid_on'] ?? null,
        ];
    }

    /**
     * A new purchase order spends the supplier's credit first, like a new invoice spends a
     * customer's. The caller holds the supplier lock and has already posted the PURCHASE_CHARGE;
     * $creditAvailable is read before that charge.
     */
    public function applyCreditToPurchaseOrder(PurchaseOrder $order, float $creditAvailable, User $user): ?SupplierPayment
    {
        $applyAmount = round(min($creditAvailable, (float) $order->total), 2);

        if ($applyAmount <= 0) {
            return null;
        }

        $payment = $this->recordPayment($order, $order->supplier_id, $applyAmount, 'credit', $user);

        $this->ledger->consumeSupplierCredit([
            'tenant_id'      => $order->tenant_id,
            'supplier_id'    => $order->supplier_id,
            'payment_id'     => $payment->id,
            'amount'         => $applyAmount,
            'invoice_number' => $order->invoice_number,
            'user_id'        => $user->id,
        ]);

        return $payment;
    }

    /**
     * Cancelling a purchase order gives back the credit that paid it. Cash payments still block
     * the cancellation (PurchaseOrderObserver), so only credit rows are undone here.
     */
    public function restoreCreditOf(PurchaseOrder $order, User $user): void
    {
        $creditPayments = SupplierPayment::where('purchase_order_id', $order->id)
            ->where('method', 'credit')
            ->lockForUpdate()
            ->get();

        foreach ($creditPayments as $payment) {
            $entry = [
                'tenant_id'      => $payment->tenant_id,
                'supplier_id'    => $payment->supplier_id,
                'payment_id'     => $payment->id,
                'amount'         => $payment->amount,
                'invoice_number' => $order->invoice_number,
                'user_id'        => $user->id,
            ];

            $this->ledger->reverseSupplierPayment($entry);
            $this->ledger->restoreSupplierCredit($entry);

            $payment->delete();
        }
    }

    /**
     * Reverse (void) a supplier payment entirely — no partial-refund concept exists
     * for supplier payments. Posts a SUPPLIER_PAYMENT_REVERSAL ledger entry for the
     * full amount, then soft-deletes the payment: it no longer counts as paid, but its
     * method and purchase stay on record.
     */
    public function reversePayment(SupplierPayment $payment, User $user): void
    {
        DB::transaction(function () use ($payment, $user) {
            Supplier::where('tenant_id', $payment->tenant_id)->whereKey($payment->supplier_id)->lockForUpdate()->first();

            $locked = SupplierPayment::where('id', $payment->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new \InvalidArgumentException(__('messages.payment_already_reversed'));
            }

            if ($locked->method === 'credit') {
                throw new \InvalidArgumentException(__('messages.supplier_credit_payment_not_reversible'));
            }

            if ($locked->method === 'return_offset') {
                throw new \InvalidArgumentException(__('messages.supplier_return_offset_not_reversible'));
            }

            if ($locked->purchase_order_id === null
                && $this->ledger->supplierAvailableCredit($locked->tenant_id, $locked->supplier_id) < (float) $locked->amount) {
                throw new \InvalidArgumentException(__('messages.supplier_credit_already_used'));
            }

            $this->ledger->reverseSupplierPayment([
                'tenant_id'      => $locked->tenant_id,
                'supplier_id'    => $locked->supplier_id,
                'payment_id'     => $locked->id,
                'amount'         => $locked->amount,
                'invoice_number' => $locked->purchaseOrder?->invoice_number,
                'user_id'        => $user->id,
            ]);

            $locked->delete();
        });
    }

    /**
     * Where an amount settling this purchase order would go, nothing written: the order's own
     * remaining amount first, then the supplier's other unpaid orders oldest first. With $lock
     * the caller is in a transaction holding the supplier and order locks.
     *
     * @return array{allocations: list<array{order: PurchaseOrder, amount: float}>, leftover: float}
     */
    public function allocatePurchaseOrderFirst(PurchaseOrder $order, float $amount, bool $lock): array
    {
        return $this->split($order->tenant_id, $order->supplier_id, $order, $amount, $lock);
    }

    /** The chosen purchase order first, if there is one, then the other unpaid ones oldest first. */
    private function split(int $tenantId, int $supplierId, ?PurchaseOrder $chosen, float $amount, bool $lock): array
    {
        $remaining   = round($amount, 2);
        $allocations = [];

        $others = PurchaseOrder::where('tenant_id', $tenantId)
            ->where('supplier_id', $supplierId)
            ->when($chosen !== null, fn ($query) => $query->whereKeyNot($chosen->id))
            ->whereUnpaid()
            ->orderBy('created_at')
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();

        foreach (array_filter([$chosen, ...$others]) as $candidate) {
            if ($remaining <= 0) break;

            $owed = $this->owedOn($candidate);
            if ($owed <= 0) continue;

            $amountForOrder = min($remaining, $owed);
            $allocations[]  = ['order' => $candidate, 'amount' => $amountForOrder];
            $remaining      = round($remaining - $amountForOrder, 2);
        }

        return ['allocations' => $allocations, 'leftover' => $remaining];
    }

    /**
     * The supplier hands back money we held as credit with him. Capped at that credit, read
     * under the supplier lock so a concurrent purchase, payment or refund can't change it
     * between the check and the write.
     */
    public function receiveRefund(Supplier $supplier, array $data, User $user): SupplierRefund
    {
        return DB::transaction(function () use ($supplier, $data, $user) {
            $supplier  = Supplier::where('tenant_id', $user->tenant_id)->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            $amount    = round((float) $data['amount'], 2);
            $available = $this->ledger->supplierAvailableCredit($supplier->tenant_id, $supplier->id);

            if ($amount <= 0 || $amount > $available) {
                throw ValidationException::withMessages([
                    'amount' => __('messages.supplier_refund_exceeds_credit', [
                        'available' => number_format($available, 2, '.', ''),
                    ]),
                ]);
            }

            $refund = SupplierRefund::create([
                'tenant_id'   => $supplier->tenant_id,
                'supplier_id' => $supplier->id,
                'amount'      => $amount,
                'method'      => $data['method'],
                'notes'       => $data['notes'] ?? null,
                'created_by'  => $user->id,
            ]);

            $this->ledger->supplierCreditRefund([
                'tenant_id'          => $supplier->tenant_id,
                'supplier_id'        => $supplier->id,
                'supplier_refund_id' => $refund->id,
                'amount'             => $amount,
                'user_id'            => $user->id,
            ]);

            return $refund;
        }, attempts: 3);
    }

    /**
     * Undo a refund entered by mistake: the opposite ledger entry, the original kept. It always
     * gives the credit back, even if part of what was left has since paid a purchase order:
     * that purchase stays paid and the balance shows the credit we really still hold.
     */
    public function reverseRefund(SupplierRefund $refund, string $reason, User $user): SupplierRefund
    {
        return DB::transaction(function () use ($refund, $reason, $user) {
            Supplier::where('tenant_id', $refund->tenant_id)->whereKey($refund->supplier_id)->lockForUpdate()->firstOrFail();
            $refund = SupplierRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($refund->isReversed()) {
                throw ValidationException::withMessages([
                    'refund' => __('messages.supplier_refund_already_reversed'),
                ]);
            }

            $refund->update([
                'reversed_at'     => now(),
                'reversed_by'     => $user->id,
                'reversal_reason' => $reason,
            ]);

            $this->ledger->reverseSupplierCreditRefund([
                'tenant_id'          => $refund->tenant_id,
                'supplier_id'        => $refund->supplier_id,
                'supplier_refund_id' => $refund->id,
                'amount'             => $refund->amount,
                'reason'             => $reason,
                'user_id'            => $user->id,
            ]);

            return $refund;
        }, attempts: 3);
    }

    private function owedOn(PurchaseOrder $order): float
    {
        $alreadyPaid = round((float) SupplierPayment::where('purchase_order_id', $order->id)->sum('amount'), 2);

        return round($order->total - $alreadyPaid, 2);
    }

    /** A payment made from our credit has no receipt: no money changed hands. */
    private function recordPayment(?PurchaseOrder $order, int $supplierId, float $amount, string $method, User $user, ?SupplierReceipt $receipt = null): SupplierPayment
    {
        $payment = SupplierPayment::create([
            'tenant_id'           => $user->tenant_id,
            'purchase_order_id'   => $order?->id,
            'supplier_id'         => $supplierId,
            'supplier_receipt_id' => $receipt?->id,
            'amount'              => $amount,
            'method'              => $method,
            'paid_at'             => $receipt?->paid_at ?? now(),
        ]);

        $this->ledger->applySupplierPayment([
            'tenant_id'           => $user->tenant_id,
            'supplier_id'         => $supplierId,
            'payment_id'          => $payment->id,
            'supplier_receipt_id' => $receipt?->id,
            'amount'              => $amount,
            'invoice_number'      => $order?->invoice_number,
            'user_id'             => $user->id,
            'dated_at'            => $receipt?->paid_at,
        ]);

        return $payment;
    }
}
