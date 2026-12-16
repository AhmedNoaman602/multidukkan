<?php

namespace App\Services;
use App\Models\Payment;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\Order;
use App\Models\Customer;
use App\Models\IdempotencyKey;
use Illuminate\Database\UniqueConstraintViolationException;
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
    public function __construct(protected LedgerService $ledger) {}

    /**
     * What is left to collect is orders.total (ADR-004) minus payments net of refunds,
     * read after the order lock so it includes a payment that just committed.
     * The walk-in account never holds credit, so it can't pay more than is owed.
     */
    public function processDirectPayment(array $data , User $user) : Payment
    {
        return DB::transaction(function () use ($data , $user) {
            $idempotency = $this->reserveIdempotencyKey($user, 'payment.direct', $data);
            if ($idempotency?->payment_ids !== null) {
                return Payment::findOrFail($idempotency->payment_ids[0]);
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

            $payment = Payment::create([
                'tenant_id'   => $user->tenant_id,
                'order_id'    => $data['order_id'],
                'customer_id' => $data['customer_id'],
                'amount'      => $appliedAmount,
                'method'      => $data['method'],
                'counts_as_cash'     => true,
                'is_auto_reversible' => false,
                'payment_reference'  => $data['payment_reference'] ?? null,
                'paid_at'     => now(),
            ]);

            $this->ledger->applyAmount([
                'tenant_id'   => $user->tenant_id,
                'order_id' =>    $payment->order_id,
                'customer_id' => $payment->customer_id,
                'store_id'    => $user->store_id ?? $payment->order->store_id,
                'payment_id'  => $payment->id,
                'amount'      => $appliedAmount,
                'invoice_number' => $order->invoice_number,
                'user_id'     => $user->id,
            ]);

            if ($excess > 0) {
                $leftover = $this->applyFifo(
                    excess: $excess,
                    customerId: $data['customer_id'],
                    excludeOrderId: $order->id,
                    user: $user,
                    method: $data['method'],
                    paymentReference: $data['payment_reference'] ?? null,
                );

                if ($leftover > 0) {
                    $this->ledger->applyCreditOverPayment([
                        'tenant_id'      => $user->tenant_id,
                        'customer_id'    => $payment->customer_id,
                        'store_id'       => $user->store_id ?? $payment->order->store_id,
                        'order_id'       => $payment->order_id,
                        'payment_id'     => $payment->id,
                        'amount'         => $leftover,
                        'invoice_number' => $order->invoice_number,
                        'user_id'        => $user->id,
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
            $idempotency = $this->reserveIdempotencyKey($user, 'payment.auto', $data);
            if ($idempotency?->payment_ids !== null) {
                return Payment::whereKey($idempotency->payment_ids)->orderBy('id')->get()->all();
            }

            $customer = Customer::where('tenant_id' , $user->tenant_id)->whereKey($data['customer_id'])->lockForUpdate()->firstOrFail();
            $customerId = $customer->id;
            $method     = $data['method'];

            $plan      = $this->ledger->allocateOldestFirst($user->tenant_id, $customerId, (float) $data['amount']);
            $remaining = $plan['leftover'];
            $payments  = [];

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
                    'paid_at'     => now(),
                ]);

                $this->ledger->applyAmount([
                    'tenant_id'   => $user->tenant_id,
                    'order_id'    => $order->id,
                    'customer_id' => $customerId,
                    'store_id'    => $user->store_id ?? $order->store_id,
                    'payment_id'  => $payment->id,
                    'amount'      => $applyAmount,
                    'invoice_number' => $order->invoice_number,
                    'user_id'     => $user->id,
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
                $storeId = $user->store_id ?? ($plan['allocations'][0]['order']->store_id ?? null);
                $this->ledger->addCredit([
                    'tenant_id'   => $user->tenant_id,
                    'customer_id' => $customerId,
                    'store_id'    => $storeId,
                    'amount'      => $remaining,
                    'description' => 'Auto-payment excess credit',
                    'user_id'     => $user->id,
                ]);
            }

            $idempotency?->update(['payment_ids' => array_map(fn (Payment $p) => $p->id, $payments)]);

            return $payments;
        }, attempts: 3);
    }

    private function reserveIdempotencyKey(User $user, string $operation, array $data): ?IdempotencyKey
    {
        $key = $data['idempotency_key'] ?? null;
        if ($key === null) {
            return null;
        }

        $requestHash = hash('sha256', json_encode([
            'operation'         => $operation,
            'customer_id'       => (int) $data['customer_id'],
            'order_id'          => isset($data['order_id']) ? (int) $data['order_id'] : null,
            'amount'            => number_format((float) $data['amount'], 2, '.', ''),
            'method'            => $data['method'],
            'payment_reference' => $data['payment_reference'] ?? null,
        ]));

        try {
            return IdempotencyKey::create([
                'tenant_id'       => $user->tenant_id,
                'idempotency_key' => $key,
                'operation'       => $operation,
                'request_hash'    => $requestHash,
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = IdempotencyKey::where('tenant_id', $user->tenant_id)
                ->where('idempotency_key', $key)
                ->sharedLock()
                ->firstOrFail();

            if ($existing->operation !== $operation || $existing->request_hash !== $requestHash) {
                throw new ConflictHttpException(__('messages.idempotency_key_reused'));
            }

            return $existing;
        }
    }


    private function applyFifo(
        float $excess,
        int $customerId,
        int $excludeOrderId,
        User $user,
        string $method,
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
                'paid_at'     => now(),
            ]);

            $this->ledger->applyAmount([
                'tenant_id'      => $user->tenant_id,
                'order_id'       => $unpaidOrder->id,
                'customer_id'    => $customerId,
                'store_id'       => $user->store_id ?? $unpaidOrder->store_id,
                'payment_id'     => $fifoPayment->id,
                'amount'         => $applyAmount,
                'invoice_number' => $unpaidOrder->invoice_number,
                'user_id'        => $user->id,
            ]);
        }

        return $plan['leftover'];
    }
}
