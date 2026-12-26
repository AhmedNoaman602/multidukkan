<?php

namespace App\Services;

use App\Models\LedgerEntry;
use App\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only: builds a customer's account statement (كشف حساب) from the ledger.
 * Every amount and date rule comes from LedgerService; this class only groups and labels.
 */
class CustomerStatementService
{
    public function __construct(protected LedgerService $ledger) {}

    public function forCustomer(int $tenantId, int $customerId, string $from, string $to): array
    {
        $opening = $this->ledger->balanceBefore($tenantId, $customerId, $from);
        $balance = $opening;
        $rows    = [];

        foreach ($this->documents($this->entries($tenantId, $customerId, $from, $to)) as $document) {
            $net     = round($document['debit'] - $document['credit'], 2);
            $balance = round($balance + $net, 2);

            $rows[] = [
                'date'     => $document['date'],
                'kind'     => $document['kind'],
                'document' => $document['document'],
                'method'   => $document['method'],
                'debit'    => max(0, $net),
                'credit'   => max(0, -$net),
                'balance'  => $balance,
                'amount'   => $document['amount'],
            ];
        }

        $total = fn (string $kind, string $side) => round(collect($rows)->where('kind', $kind)->sum($side), 2);

        return [
            'from'    => $from,
            'to'      => $to,
            'opening' => $opening,
            'rows'    => $rows,
            'totals'  => [
                'debit'  => round(collect($rows)->sum('debit'), 2),
                'credit' => round(collect($rows)->sum('credit'), 2),
            ],
            'summary' => [
                'opening'        => $total('opening', 'debit'),
                'opening_credit' => $total('opening', 'credit'),
                'sales'     => $total('sale', 'debit'),
                'cancelled' => $total('cancel', 'credit'),
                'returns'   => $total('return', 'credit'),
                'received'  => $total('payment', 'credit'),
                'paid_out'  => $total('payout', 'debit'),
            ],
            'closing' => $balance,
        ];
    }

    private function entries(int $tenantId, int $customerId, string $from, string $to): Collection
    {
        $orderId = "CASE WHEN ledger_entries.reference_type = 'order' THEN ledger_entries.reference_id
                         WHEN ledger_entries.reference_type = 'payment' THEN p.order_id END";
        $returnId = "CASE WHEN ledger_entries.reference_type = 'customer_return' THEN ledger_entries.reference_id
                          WHEN ledger_entries.reference_type = 'payment' THEN p.customer_return_id END";

        return LedgerEntry::query()
            ->where('ledger_entries.tenant_id', $tenantId)
            ->where('ledger_entries.customer_id', $customerId)
            ->whereIn('ledger_entries.type', [...LedgerService::CUSTOMER_DEBIT_TYPES, ...LedgerService::CUSTOMER_CREDIT_TYPES])
            ->where($this->ledger->datedBetween($from, $to))
            ->whereNotExists(LedgerEntry::receiptReplaced())
            ->leftJoin('payments as p', fn ($join) => $join
                ->on('p.id', '=', 'ledger_entries.reference_id')
                ->where('ledger_entries.reference_type', 'payment'))
            ->leftJoin('orders as o', 'o.id', '=', DB::raw($orderId))
            ->leftJoin('customer_returns as r', 'r.id', '=', DB::raw($returnId))
            ->orderBy('ledger_entries.id')
            ->get([
                'ledger_entries.id',
                'ledger_entries.type',
                'ledger_entries.amount',
                'ledger_entries.reference_type',
                'ledger_entries.reference_id',
                'ledger_entries.created_at',
                'p.method as payment_method',
                'o.invoice_number',
                'o.order_date',
                'o.kind as order_kind',
                'r.return_number',
            ]);
    }

    /**
     * Ledger entries of one real document become one row. A store-credit payment (its PAYMENT and
     * CREDIT_CONSUMED) nets to zero: when both halves fall inside the period it becomes a
     * paid_from_credit note that moves no balance and carries the amount for display. A half that
     * falls outside the period stays a credit_used row, so opening + rows = closing always holds.
     */
    private function documents(Collection $entries): Collection
    {
        return $entries
            ->groupBy(fn (LedgerEntry $entry) => $this->documentKey($entry))
            ->map(function (Collection $group, string $key) {
                $first = $group->first();
                $kind   = strtok($key, ':');
                $debit  = round($group->whereIn('type', LedgerService::CUSTOMER_DEBIT_TYPES)->sum('amount'), 2);
                $credit = round($group->sum('amount') - $debit, 2);
                $note   = $kind === 'credit_used' && $debit === $credit;

                return [
                    'first_id' => $first->id,
                    'date'     => $group->map(fn ($entry) => $this->ledger->entryDay(
                        $entry->type, $entry->order_date, $entry->created_at
                    ))->min(),
                    'kind'     => $note ? 'paid_from_credit' : $kind,
                    'document' => $first->return_number ?? $first->invoice_number,
                    'method'   => $kind === 'payment' ? $first->payment_method : null,
                    'debit'    => $note ? 0 : $debit,
                    'credit'   => $note ? 0 : $credit,
                    'amount'   => $note ? $credit : null,
                ];
            })
            ->sortBy([['date', 'asc'], ['first_id', 'asc']])
            ->values();
    }

    private function documentKey(LedgerEntry $entry): string
    {
        $method = $entry->payment_method;

        return match (true) {
            $entry->type === 'ORDER_CHARGE' && $entry->order_kind === Order::KIND_OPENING
                                                                  => "opening:{$entry->reference_id}",
            $entry->type === 'ORDER_CHARGE'                       => "sale:{$entry->reference_id}",
            $entry->type === 'CREDIT_APPLY' && $entry->reference_type === 'opening'
                                                                  => "opening:entry-{$entry->id}",
            $entry->type === 'REVERSAL',
            $entry->type === 'CREDIT_APPLY' && $entry->reference_type === 'order'
                                                                  => "cancel:{$entry->reference_id}",
            $entry->type === 'CREDIT_CONSUMED',
            $entry->type === 'PAYMENT' && $method === 'credit'    => "credit_used:{$entry->reference_id}",
            $entry->type === 'PAYMENT' && $method === 'return_offset',
            $entry->type === 'CREDIT_APPLY' && $entry->reference_type === 'customer_return'
                                                                  => 'return:'.$this->returnKey($entry),
            $entry->type === 'PAYMENT',
            $entry->type === 'CREDIT_APPLY' && $entry->reference_type === 'payment'
                                                                  => "payment:{$entry->reference_id}",
            $entry->type === 'CREDIT_APPLY'                       => "payment:entry-{$entry->id}",
            default                                               => "payout:{$entry->id}",
        };
    }

    private function returnKey(LedgerEntry $entry): string
    {
        return $entry->return_number ?? "entry-{$entry->id}";
    }
}
