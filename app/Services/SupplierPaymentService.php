<?php

namespace App\Services;
use App\Models\AuditLog;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierReceipt;
use App\Models\SupplierRefund;
use App\Models\SupplierSheet;
use App\Models\SupplierSheetLine;
use App\Models\User;
use App\Models\PurchaseOrder;
use App\Support\LocalDateRange;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use App\Services\LedgerService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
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
    public function applyPayment(Supplier $supplier, array $data, User $user, CarbonInterface $paidAt, ?string $source = null): SupplierReceipt
    {
        $chosen = empty($data['purchase_order_id']) ? null : $this->lockChosenPurchase($supplier, (int) $data['purchase_order_id']);
        $amount = round((float) $data['amount'], 2);
        $plan   = $this->ledger->allocateOldestPurchasesFirst($supplier->tenant_id, $supplier->id, $amount, true, $chosen);

        $receipt = SupplierReceipt::create([
            'tenant_id'   => $supplier->tenant_id,
            'supplier_id' => $supplier->id,
            'user_id'     => $user->id,
            'amount'      => $amount,
            'method'      => $data['method'],
            'paid_at'     => $paidAt,
            'source'      => $source ?? ($chosen === null ? SupplierReceipt::SOURCE_BALANCE : SupplierReceipt::SOURCE_PURCHASE),
        ]);

        return $this->recordPieces($receipt, $plan['allocations'], $plan['leftover'], $user, $paidAt);
    }

    /** Replaces a receipt with a corrected one: undo first, so the purchases owe again, then split. */
    public function editReceipt(SupplierReceipt $receipt, array $data, User $user): SupplierReceipt
    {
        return DB::transaction(function () use ($receipt, $data, $user) {
            $supplier = Supplier::where('tenant_id', $receipt->tenant_id)->whereKey($receipt->supplier_id)->lockForUpdate()->firstOrFail();
            $old      = SupplierReceipt::withTrashed()->lockForUpdate()->findOrFail($receipt->id);

            $amount  = round((float) $data['amount'], 2);
            $wanted  = ['amount' => number_format($amount, 2, '.', ''), 'method' => $data['method']];
            $current = $old->only(array_keys($wanted));

            if ($old->trashed()) {
                $replacement = SupplierReceipt::where('replaces_receipt_id', $old->id)->first();
                if ($replacement?->only(array_keys($wanted)) !== $wanted) {
                    throw new ConflictHttpException(__('messages.receipt_changed'));
                }

                return $replacement;
            }

            $pieces = $old->payments()->lockForUpdate()->get();
            if ($old->setRelation('payments', $pieces)->editBlocked() !== null) {
                throw ValidationException::withMessages(['payment' => __('messages.supplier_receipt_reversed')]);
            }

            if ($current === $wanted) {
                return $old;
            }

            $chosenId  = $this->chosenPurchaseId($old);
            $orderIds  = $pieces->pluck('purchase_order_id')->push($chosenId)->filter();
            $purchases = PurchaseOrder::whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $oldCredit  = $this->creditIn($pieces);
            $usedCredit = $this->usedCredit($old, $pieces);
            if ($amount < $usedCredit) {
                throw ValidationException::withMessages([
                    'amount' => __('messages.receipt_credit_used', ['used' => number_format($usedCredit, 2, '.', '')]),
                ]);
            }

            $paidAt = $old->ledgerEntries()->firstOrFail()->created_at;
            $this->ledger->reverseSupplierReceipt($old, $user, $paidAt);
            $old->payments()->delete();
            $old->delete();

            if ($current['amount'] === $wanted['amount']) {
                $allocations = $pieces->whereNotNull('purchase_order_id')
                    ->map(fn (SupplierPayment $piece) => ['order' => $purchases[$piece->purchase_order_id], 'amount' => (float) $piece->amount])
                    ->all();
                $credit = $oldCredit;
            } else {
                $plan = $this->ledger->allocateOldestPurchasesFirst(
                    $old->tenant_id, $supplier->id, round($amount - $usedCredit, 2), true, $purchases->get($chosenId)
                );
                $allocations = $plan['allocations'];
                $credit      = round($usedCredit + $plan['leftover'], 2);
            }

            $new = SupplierReceipt::create($wanted + [
                'tenant_id'           => $old->tenant_id,
                'supplier_id'         => $old->supplier_id,
                'user_id'             => $user->id,
                'paid_at'             => $old->paid_at,
                'source'              => $old->source,
                'replaces_receipt_id' => $old->id,
            ]);
            $this->recordPieces($new, $allocations, $credit, $user, $paidAt);

            $line = $old->sheetLine;
            if ($line !== null) {
                $line->update(['supplier_receipt_id' => $new->id]);
                SupplierSheet::whereKey($line->supplier_sheet_id)->increment('total', round($amount - (float) $old->amount, 2));
            }

            AuditLog::create([
                'tenant_id'      => $new->tenant_id,
                'user_id'        => $user->id,
                'auditable_type' => SupplierReceipt::class,
                'auditable_id'   => $new->id,
                'action'         => 'updated',
                'changes'        => collect($wanted)
                    ->reject(fn ($value, string $field) => $value === $current[$field])
                    ->map(fn ($value, string $field) => [$current[$field], $value])
                    ->all(),
            ]);

            return $new;
        }, attempts: 3);
    }

    /** Undoes a payment that never happened: all of it at once, and only while none of its credit was used. */
    public function cancelReceipt(SupplierReceipt $receipt, User $user): SupplierReceipt
    {
        return DB::transaction(function () use ($receipt, $user) {
            Supplier::where('tenant_id', $receipt->tenant_id)->whereKey($receipt->supplier_id)->lockForUpdate()->firstOrFail();
            $locked = SupplierReceipt::withTrashed()->lockForUpdate()->findOrFail($receipt->id);

            if ($locked->trashed()) {
                throw new ConflictHttpException(__('messages.receipt_changed'));
            }

            $pieces     = $locked->payments()->with('purchaseOrder')->lockForUpdate()->get();
            $usedCredit = $this->usedCredit($locked, $pieces);
            if ($usedCredit > 0) {
                throw ValidationException::withMessages([
                    'payment' => __('messages.supplier_receipt_credit_used', ['used' => number_format($usedCredit, 2, '.', '')]),
                ]);
            }

            foreach ($pieces as $piece) {
                $this->undoPayment($piece, $user);
            }

            return $locked;
        }, attempts: 3);
    }

    /** The part of a receipt that was kept as credit. */
    private function creditIn(Collection $pieces): float
    {
        return round((float) $pieces->whereNull('purchase_order_id')->sum('amount'), 2);
    }

    /** How much of a receipt's credit is already gone, so it can't be taken back. */
    private function usedCredit(SupplierReceipt $receipt, Collection $pieces): float
    {
        $unspent = $this->ledger->unspentSupplierCredit($receipt->tenant_id, $receipt->supplier_id);

        return max(0, round($this->creditIn($pieces) - $unspent, 2));
    }

    /** One payment per purchase, and one with no purchase for the credit. */
    private function recordPieces(SupplierReceipt $receipt, array $allocations, float $credit, User $user, CarbonInterface $paidAt): SupplierReceipt
    {
        $payments = [];

        foreach ($allocations as ['order' => $order, 'amount' => $piece]) {
            $payments[] = $this->recordPayment($order, $receipt->supplier_id, $piece, $receipt->method, $user, $receipt, $paidAt);
        }

        if ($credit > 0) {
            $payments[] = $this->recordPayment(null, $receipt->supplier_id, $credit, $receipt->method, $user, $receipt, $paidAt);
        }

        return $receipt->setRelation('payments', new Collection($payments));
    }

    /** Read from the original receipt: a corrected one may hold only credit, with no purchase to read it from. */
    private function chosenPurchaseId(SupplierReceipt $receipt): ?int
    {
        if ($receipt->source !== SupplierReceipt::SOURCE_PURCHASE) {
            return null;
        }

        while ($receipt->replaces_receipt_id !== null) {
            $receipt = SupplierReceipt::withTrashed()->findOrFail($receipt->replaces_receipt_id);
        }

        return $receipt->payments()->withTrashed()->value('purchase_order_id');
    }

    private function lockChosenPurchase(Supplier $supplier, int $purchaseOrderId): PurchaseOrder
    {
        $order = PurchaseOrder::lockForUpdate()->findOrFail($purchaseOrderId);

        if ((int) $order->supplier_id !== $supplier->id) {
            throw ValidationException::withMessages([
                'purchase_order_id' => __('messages.purchase_order_supplier_mismatch')
            ]);
        }

        if ($this->ledger->owedOnPurchase($order) <= 0) {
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
                && $this->ledger->unspentSupplierCredit($locked->tenant_id, $locked->supplier_id) < (float) $locked->amount) {
                throw new \InvalidArgumentException(__('messages.supplier_credit_already_used'));
            }

            $this->undoPayment($locked, $user);
        });
    }

    /** Its line stays on the supplier sheet, but the sheet's total no longer counts it. */
    private function undoPayment(SupplierPayment $payment, User $user): void
    {
        $this->ledger->reverseSupplierPayment([
            'tenant_id'      => $payment->tenant_id,
            'supplier_id'    => $payment->supplier_id,
            'payment_id'     => $payment->id,
            'amount'         => $payment->amount,
            'invoice_number' => $payment->purchaseOrder?->invoice_number,
            'user_id'        => $user->id,
        ]);

        $sheetId = SupplierSheetLine::where('supplier_receipt_id', $payment->supplier_receipt_id)->value('supplier_sheet_id');
        if ($sheetId !== null) {
            SupplierSheet::whereKey($sheetId)->decrement('total', $payment->amount);
        }

        $payment->delete();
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

    /**
     * A payment made from our credit has no receipt: no money changed hands. $paidAt is passed
     * on its own because the receipt keeps whole seconds and the ledger sorts by the fraction.
     */
    private function recordPayment(?PurchaseOrder $order, int $supplierId, float $amount, string $method, User $user, ?SupplierReceipt $receipt = null, ?CarbonInterface $paidAt = null): SupplierPayment
    {
        $payment = SupplierPayment::create([
            'tenant_id'           => $user->tenant_id,
            'purchase_order_id'   => $order?->id,
            'supplier_id'         => $supplierId,
            'supplier_receipt_id' => $receipt?->id,
            'amount'              => $amount,
            'method'              => $method,
            'paid_at'             => $paidAt ?? now(),
        ]);

        $this->ledger->applySupplierPayment([
            'tenant_id'           => $user->tenant_id,
            'supplier_id'         => $supplierId,
            'payment_id'          => $payment->id,
            'supplier_receipt_id' => $receipt?->id,
            'amount'              => $amount,
            'invoice_number'      => $order?->invoice_number,
            'user_id'             => $user->id,
            'dated_at'            => $paidAt,
        ]);

        return $payment;
    }
}
