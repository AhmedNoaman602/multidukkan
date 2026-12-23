<?php

namespace App\Services;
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
                $leftover = $this->applyFifo(
                    excess: $excess,
                    customerId: $data['customer_id'],
                    excludeOrderId: $order->id,
                    user: $user,
                    receiptId: $receipt->id,
                    method: $data['method'],
                    paidAt: $paidAt,
                    paymentReference: $data['payment_reference'] ?? null,
                );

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
        $payments  = [];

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

        foreach ($plan['allocations'] as ['order' => $order, 'amount' => $applyAmount]) {
            $payment = Payment::create([
                'tenant_id'   => $user->tenant_id,
                'order_id'    => $order->id,
                'customer_id' => $customerId,
                'amount'      => $applyAmount,
                'method'      => $method,
                'counts_as_cash'     => true,
                'is_auto_reversible' => false,
                'payment_reference'  => $data['payment_reference'] ?? null,
                'paid_at'     => $paidAt,
                'cash_sheet_line_id' => $data['cash_sheet_line_id'] ?? null,
                'receipt_id'  => $receipt->id,
            ]);

            $this->ledger->applyAmount([
                'tenant_id'   => $user->tenant_id,
                'order_id'    => $order->id,
                'customer_id' => $customerId,
                'store_id'    => $user->store_id ?? $order->store_id,
                'payment_id'  => $payment->id,
                'receipt_id'  => $receipt->id,
                'amount'      => $applyAmount,
                'invoice_number' => $order->invoice_number,
                'user_id'     => $user->id,
                'dated_at'    => $paidAt,
            ]);

            $payments[] = $payment;
        }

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


    private function applyFifo(
        float $excess,
        int $customerId,
        int $excludeOrderId,
        User $user,
        int $receiptId,
        string $method,
        CarbonInterface $paidAt,
        ?string $paymentReference = null,
    ): float {
        $plan = $this->ledger->allocateOldestFirst($user->tenant_id, $customerId, $excess, $excludeOrderId);

        foreach ($plan['allocations'] as ['order' => $unpaidOrder, 'amount' => $applyAmount]) {
            $fifoPayment = Payment::create([
                'tenant_id'   => $user->tenant_id,
                'order_id'    => $unpaidOrder->id,
                'customer_id' => $customerId,
                'amount'      => $applyAmount,
                'method'      => $method,
                'counts_as_cash'     => true,
                'is_auto_reversible' => false,
                'payment_reference'  => $paymentReference,
                'paid_at'     => $paidAt,
                'receipt_id'  => $receiptId,
            ]);

            $this->ledger->applyAmount([
                'tenant_id'      => $user->tenant_id,
                'order_id'       => $unpaidOrder->id,
                'customer_id'    => $customerId,
                'store_id'       => $user->store_id ?? $unpaidOrder->store_id,
                'payment_id'     => $fifoPayment->id,
                'receipt_id'     => $receiptId,
                'amount'         => $applyAmount,
                'invoice_number' => $unpaidOrder->invoice_number,
                'user_id'        => $user->id,
                'dated_at'       => $paidAt,
            ]);
        }

        return $plan['leftover'];
    }
}
