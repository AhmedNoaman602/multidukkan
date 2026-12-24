<?php

namespace App\Services;
use App\Models\AuditLog;
use App\Models\CashSheet;
use App\Models\Payment;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\Order;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Support\LocalDateRange;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
/**
 * Service for processing payments and managing their impact on the ledger.
 * 
 * This service handles the recording of payments, calculates how much of a payment
 * is applied to a specific order, and manages any excess as a credit in the ledger.
 * 
 * Connections:
 * - Depends on {@see \App\Services\LedgerService} to apply payments and credits.
 */
class PaymentService
{
    /**
     * Create a new class instance.
     */
    public function __construct(
        protected LedgerService $ledger,
        protected IdempotencyService $idempotency,
    ) {}

    /**
     * What is left to collect is orders.total (ADR-004) minus payments net of refunds,
     * read after the order lock so it includes a payment that just committed.
     * The walk-in account never holds credit, so it can't pay more than is owed.
     */
    public function processDirectPayment(array $data , User $user) : Payment
    {
        return DB::transaction(function () use ($data , $user) {
            $idempotency = $this->idempotency->reserve($user, $data['idempotency_key'] ?? null, 'payment.direct', $this->keyDetails($data));
            if ($idempotency?->payment_ids !== null) {
                return Payment::withTrashed()->findOrFail($idempotency->payment_ids[0]);
            }

            $customer = Customer::where('tenant_id' , $user->tenant_id)->whereKey($data['customer_id'])->lockForUpdate()->firstOrFail();

            $order = Order::lockForUpdate()->findOrFail($data['order_id']);

            $orderTotal = $order->total;
            $totalAlreadyPaid = round(
                Payment::where('order_id', $order->id)->sum(DB::raw('amount - COALESCE(refunded_amount, 0)')),
                2
            );

            if($totalAlreadyPaid >= $orderTotal){
                throw ValidationException::withMessages([
                    'amount' => __('messages.order_already_fully_paid'),
                ]);
            }

            $remaining     = max(0, $orderTotal - $totalAlreadyPaid);

            if ($customer->is_walk_in && round((float) $data['amount'], 2) > round($remaining, 2)) {
                throw ValidationException::withMessages([
                    'amount' => __('messages.walk_in_overpayment', ['remaining' => number_format($remaining, 2, '.', '')]),
                ]);
            }

            $appliedAmount = min($data['amount'], $remaining);
            $excess        = max(0, round($data['amount'] - $remaining, 2));
            $paidAt        = $this->paidAtFor($data['paid_on'] ?? null);

            $receipt = CustomerReceipt::create([
                'tenant_id'         => $user->tenant_id,
                'store_id'          => $user->store_id ?? $order->store_id,
                'customer_id'       => $customer->id,
                'user_id'           => $user->id,
                'amount'            => $data['amount'],
                'credit_amount'     => 0,
                'method'            => $data['method'],
                'payment_reference' => $data['payment_reference'] ?? null,
                'paid_at'           => $paidAt,
                'source'            => CustomerReceipt::SOURCE_INVOICE,
            ]);

            $payment = Payment::create([
                'tenant_id'   => $user->tenant_id,
                'order_id'    => $data['order_id'],
                'customer_id' => $data['customer_id'],
                'amount'      => $appliedAmount,
                'method'      => $data['method'],
                'counts_as_cash'     => true,
                'is_auto_reversible' => false,
                'payment_reference'  => $data['payment_reference'] ?? null,
                'paid_at'     => $paidAt,
                'receipt_id'  => $receipt->id,
            ]);

            $this->ledger->applyAmount([
                'tenant_id'   => $user->tenant_id,
                'order_id' =>    $payment->order_id,
                'customer_id' => $payment->customer_id,
                'store_id'    => $user->store_id ?? $payment->order->store_id,
                'payment_id'  => $payment->id,
                'receipt_id'  => $receipt->id,
                'amount'      => $appliedAmount,
                'invoice_number' => $order->invoice_number,
                'user_id'     => $user->id,
                'dated_at'    => $paidAt,
            ]);

            if ($excess > 0) {
                $plan     = $this->ledger->allocateOldestFirst($user->tenant_id, $customer->id, $excess, $order->id);
                $leftover = $plan['leftover'];
                $this->payInvoices($receipt, $plan['allocations'], $user, $paidAt);

                if ($leftover > 0) {
                    $receipt->update(['credit_amount' => $leftover]);

                    $this->ledger->applyCreditOverPayment([
                        'tenant_id'      => $user->tenant_id,
                        'customer_id'    => $payment->customer_id,
                        'store_id'       => $user->store_id ?? $payment->order->store_id,
                        'order_id'       => $payment->order_id,
                        'payment_id'     => $payment->id,
                        'receipt_id'     => $receipt->id,
                        'amount'         => $leftover,
                        'invoice_number' => $order->invoice_number,
                        'user_id'        => $user->id,
                        'dated_at'       => $paidAt,
                    ]);
                }
            }

            $idempotency?->update(['payment_ids' => [$payment->id]]);

            return $payment;
        }, attempts: 3);
    }

    public function processAutoPayment(array $data, User $user): array
    {
        return DB::transaction(function () use ($data, $user) {
            $idempotency = $this->idempotency->reserve($user, $data['idempotency_key'] ?? null, 'payment.auto', $this->keyDetails($data));
            if ($idempotency?->payment_ids !== null) {
                return Payment::withTrashed()->whereKey($idempotency->payment_ids)->orderBy('id')->get()->all();
            }

            $customer = Customer::where('tenant_id' , $user->tenant_id)->whereKey($data['customer_id'])->lockForUpdate()->firstOrFail();

            $receipt  = $this->applyAuto($customer, $data, $user, $this->paidAtFor($data['paid_on'] ?? null), CustomerReceipt::SOURCE_BALANCE);
            $payments = $receipt->payments->all();

            $idempotency?->update(['payment_ids' => array_map(fn (Payment $p) => $p->id, $payments)]);

            return $payments;
        }, attempts: 3);
    }

    /**
     * Pays the customer's unpaid invoices oldest first; what is left becomes credit.
     * No transaction of its own: the caller holds one and has locked the customer.
     */
    public function applyAuto(Customer $customer, array $data, User $user, CarbonInterface $paidAt, string $source): CustomerReceipt
    {
        $customerId = $customer->id;
        $method     = $data['method'];

        $plan      = $this->ledger->allocateOldestFirst($user->tenant_id, $customerId, (float) $data['amount']);
        $remaining = $plan['leftover'];
        $storeId   = $user->store_id ?? ($plan['allocations'][0]['order']->store_id ?? null);

        $receipt = CustomerReceipt::create([
            'tenant_id'         => $user->tenant_id,
            'store_id'          => $storeId,
            'customer_id'       => $customerId,
            'user_id'           => $user->id,
            'amount'            => $data['amount'],
            'credit_amount'     => $remaining,
            'method'            => $method,
            'payment_reference' => $data['payment_reference'] ?? null,
            'paid_at'           => $paidAt,
            'source'            => $source,
        ]);

        $payments = $this->payInvoices($receipt, $plan['allocations'], $user, $paidAt, $data['cash_sheet_line_id'] ?? null);

        if ($remaining > 0 && $customer->is_walk_in) {
            throw ValidationException::withMessages([
                'amount' => __('messages.walk_in_overpayment', [
                    'remaining' => number_format(round((float) $data['amount'] - $remaining, 2), 2, '.', ''),
                ]),
            ]);
        }

        if ($remaining > 0) {
            $this->ledger->addCredit([
                'tenant_id'   => $user->tenant_id,
                'customer_id' => $customerId,
                'store_id'    => $storeId,
                'amount'      => $remaining,
                'description' => 'Auto-payment excess credit',
                'receipt_id'  => $receipt->id,
                'user_id'     => $user->id,
                'dated_at'    => $paidAt,
            ]);
        }

        return $receipt->setRelation('payments', new Collection($payments));
    }

    /**
     * The moment a payment is saved at: now for today (or no date), else 23:59:59 local of
     * the chosen day, so it sorts after that day's invoices. Whole seconds: payments.paid_at
     * has none, and the ledger row must match it exactly.
     */
    public function paidAtFor(?string $date): CarbonInterface
    {
        $timezone = LocalDateRange::businessTimezone();

        if ($date === null || $date >= LocalDateRange::today($timezone)->toDateString()) {
            return now();
        }

        return Carbon::parse("$date 23:59:59", $timezone)->utc();
    }

    /**
     * The details a retry must repeat. Keep the order: it is part of the hash.
     */
    private function keyDetails(array $data): array
    {
        return [
            'customer_id'       => (int) $data['customer_id'],
            'order_id'          => isset($data['order_id']) ? (int) $data['order_id'] : null,
            'amount'            => number_format((float) $data['amount'], 2, '.', ''),
            'method'            => $data['method'],
            'payment_reference' => $data['payment_reference'] ?? null,
        ] + (isset($data['paid_on']) ? ['paid_on' => $data['paid_on']] : []);
    }

    /**
     * One payment and one ledger row per invoice of the split, all with the receipt's details.
     *
     * @return Payment[]
     */
    private function payInvoices(CustomerReceipt $receipt, array $allocations, User $user, CarbonInterface $paidAt, ?int $sheetLineId = null): array
    {
        $payments = [];

        foreach ($allocations as ['order' => $order, 'amount' => $amount]) {
            $payment = Payment::create([
                'tenant_id'          => $receipt->tenant_id,
                'order_id'           => $order->id,
                'customer_id'        => $receipt->customer_id,
                'amount'             => $amount,
                'method'             => $receipt->method,
                'counts_as_cash'     => true,
                'is_auto_reversible' => false,
                'payment_reference'  => $receipt->payment_reference,
                'paid_at'            => $paidAt,
                'cash_sheet_line_id' => $sheetLineId,
                'receipt_id'         => $receipt->id,
            ]);

            $this->ledger->applyAmount([
                'tenant_id'      => $receipt->tenant_id,
                'order_id'       => $order->id,
                'customer_id'    => $receipt->customer_id,
                'store_id'       => $user->store_id ?? $order->store_id,
                'payment_id'     => $payment->id,
                'receipt_id'     => $receipt->id,
                'amount'         => $amount,
                'invoice_number' => $order->invoice_number,
                'user_id'        => $user->id,
                'dated_at'       => $paidAt,
            ]);

            $payments[] = $payment;
        }

        return $payments;
    }

    /** Replaces a receipt with a corrected one: undo first, so the invoices owe again, then split. */
    public function editReceipt(CustomerReceipt $receipt, array $data, User $user): CustomerReceipt
    {
        return DB::transaction(function () use ($receipt, $data, $user) {
            $customer = Customer::where('tenant_id', $receipt->tenant_id)->whereKey($receipt->customer_id)->lockForUpdate()->firstOrFail();
            $old      = CustomerReceipt::withTrashed()->lockForUpdate()->findOrFail($receipt->id);

            $amount = round((float) $data['amount'], 2);
            $wanted = [
                'amount'            => number_format($amount, 2, '.', ''),
                'method'            => $data['method'],
                'payment_reference' => array_key_exists('payment_reference', $data) ? $data['payment_reference'] : $old->payment_reference,
            ];
            $current = $old->only(array_keys($wanted));

            if ($old->trashed()) {
                $replacement = CustomerReceipt::where('replaces_receipt_id', $old->id)->first();
                if ($replacement?->only(array_keys($wanted)) !== $wanted) {
                    throw new ConflictHttpException(__('messages.receipt_changed'));
                }

                return $replacement;
            }

            if ($current === $wanted) {
                return $old;
            }

            $chosenId = $this->chosenInvoiceId($old);
            $orderIds = $old->payments()->pluck('order_id')->push($chosenId)->filter();
            $invoices = Order::withTrashed()->whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $pieces   = $old->payments()->lockForUpdate()->get();
            $this->refuseSettledPieces($pieces, $invoices);

            $usedCredit = max(0, round($old->credit_amount - $this->ledger->unspentCredit($old->tenant_id, $customer->id), 2));
            if ($amount < $usedCredit) {
                throw ValidationException::withMessages([
                    'amount' => __('messages.receipt_credit_used', ['used' => number_format($usedCredit, 2, '.', '')]),
                ]);
            }

            $paidAt = $old->ledgerEntries()->firstOrFail()->created_at;
            $this->ledger->reverseReceipt($old, $user, $paidAt);
            $old->payments()->delete();
            $old->delete();

            if ($current['amount'] === $wanted['amount']) {
                $allocations = $pieces->map(fn (Payment $piece) => ['order' => $invoices[$piece->order_id], 'amount' => $piece->amount])->all();
                $credit      = (float) $old->credit_amount;
            } else {
                $plan        = $this->splitAgain($customer, $invoices->get($chosenId), round($amount - $usedCredit, 2));
                $allocations = $plan['allocations'];
                $credit      = round($usedCredit + $plan['leftover'], 2);
            }

            $new = CustomerReceipt::create($wanted + [
                'tenant_id'           => $old->tenant_id,
                'store_id'            => $old->store_id,
                'customer_id'         => $old->customer_id,
                'user_id'             => $user->id,
                'credit_amount'       => $credit,
                'paid_at'             => $old->paid_at,
                'source'              => $old->source,
                'replaces_receipt_id' => $old->id,
            ]);

            $line     = $old->cashSheetLine;
            $payments = $this->payInvoices($new, $allocations, $user, $paidAt, $line?->id);
            $this->keepAsCredit($new, $credit, $payments[0] ?? null, $user, $paidAt);

            if ($line !== null) {
                $line->update([
                    'receipt_id'    => $new->id,
                    'amount'        => $new->amount,
                    'credit_amount' => $new->credit_amount,
                    'method'        => $new->method,
                ]);
                CashSheet::whereKey($line->cash_sheet_id)->increment('total', round($amount - $old->amount, 2));
            }

            AuditLog::create([
                'tenant_id'      => $new->tenant_id,
                'user_id'        => $user->id,
                'auditable_type' => CustomerReceipt::class,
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

    /** A refund or a cancel already settled a piece's money, so the receipt can't be split again. */
    private function refuseSettledPieces(Collection $pieces, Collection $invoices): void
    {
        foreach ($pieces as $piece) {
            $invoice = $invoices[$piece->order_id];

            $message = match (true) {
                $invoice->trashed()          => 'messages.receipt_invoice_cancelled',
                $piece->refunded_amount > 0  => 'messages.receipt_refunded',
                default                      => null,
            };

            if ($message !== null) {
                throw ValidationException::withMessages(['payment' => __($message, ['invoice' => $invoice->invoice_number])]);
            }
        }
    }

    /** The chosen invoice first; the oldest first when none was chosen, or it was cancelled since. */
    private function splitAgain(Customer $customer, ?Order $chosen, float $amount): array
    {
        $plan = match (true) {
            $chosen === null || $chosen->trashed() => $this->ledger->allocateOldestFirst($customer->tenant_id, $customer->id, $amount),
            (bool) $customer->is_walk_in           => $this->ledger->allocateToInvoice($chosen, $amount),
            default                                => $this->ledger->allocateInvoiceFirst($chosen, $amount),
        };

        if ($customer->is_walk_in && $plan['leftover'] > 0) {
            throw ValidationException::withMessages([
                'amount' => __('messages.walk_in_overpayment', [
                    'remaining' => number_format(round($amount - $plan['leftover'], 2), 2, '.', ''),
                ]),
            ]);
        }

        return $plan;
    }

    /** The statement shows the credit in one row with the payment it refers to, if it has one. */
    private function keepAsCredit(CustomerReceipt $receipt, float $amount, ?Payment $first, User $user, CarbonInterface $paidAt): void
    {
        if ($amount <= 0) {
            return;
        }

        $row = [
            'tenant_id'   => $receipt->tenant_id,
            'customer_id' => $receipt->customer_id,
            'store_id'    => $receipt->store_id,
            'receipt_id'  => $receipt->id,
            'amount'      => $amount,
            'user_id'     => $user->id,
            'dated_at'    => $paidAt,
        ];

        if ($first !== null && $this->paysChosenInvoice($receipt)) {
            $this->ledger->applyCreditOverPayment($row + [
                'order_id'       => $first->order_id,
                'payment_id'     => $first->id,
                'invoice_number' => $first->order->invoice_number,
            ]);
        } else {
            $this->ledger->addCredit($row + ['description' => 'Auto-payment excess credit']);
        }
    }

    /** Read from the original receipt: a corrected one may hold only credit, with no payment to read it from. */
    private function chosenInvoiceId(CustomerReceipt $receipt): ?int
    {
        if (! $this->paysChosenInvoice($receipt)) {
            return null;
        }

        while ($receipt->replaces_receipt_id !== null) {
            $receipt = CustomerReceipt::withTrashed()->findOrFail($receipt->replaces_receipt_id);
        }

        return $receipt->payments()->withTrashed()->value('order_id');
    }

    private function paysChosenInvoice(CustomerReceipt $receipt): bool
    {
        return in_array($receipt->source, [CustomerReceipt::SOURCE_INVOICE, CustomerReceipt::SOURCE_SALE], true);
    }
}
