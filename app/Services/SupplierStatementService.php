<?php

namespace App\Services;

use App\Models\LedgerEntry;
use App\Models\PurchaseOrder;
use Illuminate\Support\Collection;

/**
 * Read-only: builds a supplier's account statement (كشف حساب مورد) from the ledger.
 * debit / credit keep the ledger's direction (a purchase is a debit, positive balance = we owe
 * the supplier); the page decides which column is له and which is عليه.
 */
class SupplierStatementService
{
    public function __construct(protected LedgerService $ledger) {}

    public function forSupplier(int $tenantId, int $supplierId, string $from, string $to): array
    {
        $opening = $this->ledger->supplierBalanceBefore($tenantId, $supplierId, $from);
        $balance = $opening;
        $rows    = [];

        $creditPayments = $this->creditPaymentIds($tenantId, $supplierId);

        foreach ($this->documents($this->entries($tenantId, $supplierId, $from, $to), $creditPayments) as $document) {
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
                'edited'   => $document['edited'],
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
                'purchases' => $total('purchase', 'debit'),
                'cancelled' => $total('cancel', 'credit'),
                'returns'   => $total('return', 'credit'),
                'paid'      => round($total('payment', 'credit') - $total('payment_cancelled', 'debit'), 2),
                'received'  => round($total('refund', 'debit') - $total('refund_cancelled', 'credit'), 2),
            ],
            'closing' => $balance,
        ];
    }

    private function entries(int $tenantId, int $supplierId, string $from, string $to): Collection
    {
        return LedgerEntry::query()
            ->where('ledger_entries.tenant_id', $tenantId)
            ->where('ledger_entries.entity_type', 'supplier')
            ->where('ledger_entries.entity_id', $supplierId)
            ->where($this->ledger->datedBetween($from, $to))
            ->whereNotExists(LedgerEntry::supplierReceiptReplaced())
            ->leftJoin('supplier_receipts as rc', 'rc.id', '=', 'ledger_entries.supplier_receipt_id')
            ->leftJoin('supplier_payments as sp', fn ($join) => $join
                ->on('sp.id', '=', 'ledger_entries.reference_id')
                ->where('ledger_entries.reference_type', 'supplier_payment'))
            ->leftJoin('purchase_orders as po', fn ($join) => $join
                ->on(fn ($own) => $own
                    ->on('po.id', '=', 'ledger_entries.reference_id')
                    ->where('ledger_entries.reference_type', PurchaseOrder::class))
                ->orOn(fn ($paid) => $paid
                    ->on('po.id', '=', 'sp.purchase_order_id')
                    ->where('ledger_entries.reference_type', 'supplier_payment')))
            ->leftJoin('supplier_returns as sr', fn ($join) => $join
                ->on(fn ($own) => $own
                    ->on('sr.id', '=', 'ledger_entries.reference_id')
                    ->where('ledger_entries.reference_type', 'supplier_return'))
                ->orOn(fn ($offset) => $offset
                    ->on('sr.id', '=', 'sp.supplier_return_id')
                    ->where('ledger_entries.reference_type', 'supplier_payment')))
            ->leftJoin('supplier_refunds as rf', fn ($join) => $join
                ->on('rf.id', '=', 'ledger_entries.reference_id')
                ->where('ledger_entries.reference_type', 'supplier_refund'))
            ->orderBy('ledger_entries.id')
            ->get([
                'ledger_entries.id',
                'ledger_entries.type',
                'ledger_entries.direction',
                'ledger_entries.amount',
                'ledger_entries.reference_type',
                'ledger_entries.reference_id',
                'ledger_entries.created_at',
                'sp.method as payment_method',
                'rf.method as refund_method',
                'po.invoice_number',
                'po.order_date',
                'po.kind as purchase_kind',
                'sr.return_number',
                'rc.replaces_receipt_id',
            ]);
    }

    /**
     * Payments made from our credit with the supplier, known by their SUPPLIER_CREDIT_CONSUMED half:
     * a credit payment voided before payments were kept has no row left to read its method from.
     */
    private function creditPaymentIds(int $tenantId, int $supplierId): array
    {
        return LedgerEntry::where('tenant_id', $tenantId)
            ->where('entity_type', 'supplier')
            ->where('entity_id', $supplierId)
            ->where('type', 'SUPPLIER_CREDIT_CONSUMED')
            ->pluck('reference_id')
            ->flip()
            ->all();
    }

    /**
     * Ledger entries of one real document become one row. Paying a purchase from our credit (its
     * SUPPLIER_PAYMENT and SUPPLIER_CREDIT_CONSUMED) and giving that credit back on cancel (its
     * SUPPLIER_PAYMENT_REVERSAL and SUPPLIER_CREDIT_RESTORED) each net to zero: inside the period they
     * become a note that moves no balance and carries the amount for display. A half that falls
     * outside the period stays a balance row, so opening + rows = closing always holds.
     */
    private function documents(Collection $entries, array $creditPayments): Collection
    {
        return $entries
            ->groupBy(fn (LedgerEntry $entry) => $this->documentKey($entry, $creditPayments))
            ->map(function (Collection $group, string $key) {
                $first  = $group->first();
                $kind   = strtok($key, ':');
                $debit  = round($group->where('direction', 'debit')->sum('amount'), 2);
                $credit = round($group->sum('amount') - $debit, 2);
                $note   = in_array($kind, ['credit_used', 'credit_back'], true) && $debit === $credit;

                return [
                    'first_id' => $first->id,
                    'date'     => $group->map(fn ($entry) => $this->ledger->entryDay(
                        $entry->type, $entry->order_date, $entry->created_at
                    ))->min(),
                    'kind'     => $note && $kind === 'credit_used' ? 'paid_from_credit' : $kind,
                    'document' => $first->return_number ?? $first->invoice_number,
                    'method'   => $this->method($kind, $first),
                    'debit'    => $note ? 0 : $debit,
                    'credit'   => $note ? 0 : $credit,
                    'amount'   => $note ? $credit : null,
                    'edited'   => $kind === 'payment' && $first->replaces_receipt_id !== null,
                ];
            })
            ->sortBy([['date', 'asc'], ['first_id', 'asc']])
            ->values();
    }

    private function documentKey(LedgerEntry $entry, array $creditPayments): string
    {
        $fromCredit = $entry->reference_type === 'supplier_payment' && isset($creditPayments[$entry->reference_id]);

        return match (true) {
            $entry->type === 'PURCHASE_CHARGE' && $entry->purchase_kind === PurchaseOrder::KIND_OPENING
                                                                       => "opening:{$entry->reference_id}",
            $entry->type === 'PURCHASE_CHARGE'                         => "purchase:{$entry->reference_id}",
            $entry->type === 'SUPPLIER_OPENING_CREDIT'                 => "opening:entry-{$entry->id}",
            $entry->type === 'PURCHASE_REVERSAL'                       => "cancel:{$entry->reference_id}",
            $entry->type === 'SUPPLIER_CREDIT_CONSUMED',
            $entry->type === 'SUPPLIER_PAYMENT' && $fromCredit         => "credit_used:{$entry->reference_id}",
            $entry->type === 'SUPPLIER_CREDIT_RESTORED',
            $entry->type === 'SUPPLIER_PAYMENT_REVERSAL' && $fromCredit => "credit_back:{$entry->reference_id}",
            $entry->type === 'SUPPLIER_PAYMENT'                        => "payment:{$entry->reference_id}",
            $entry->type === 'SUPPLIER_PAYMENT_REVERSAL'               => "payment_cancelled:{$entry->reference_id}",
            $entry->type === 'SUPPLIER_RETURN'                         => 'return:'.($entry->return_number ?? "entry-{$entry->id}"),
            $entry->type === 'SUPPLIER_REFUND_REVERSAL'                => "refund_cancelled:{$entry->reference_id}",
            default                                                    => "refund:{$entry->id}",
        };
    }

    private function method(string $kind, LedgerEntry $entry): ?string
    {
        return match ($kind) {
            'payment', 'payment_cancelled' => $entry->payment_method,
            'refund', 'refund_cancelled'   => $entry->reference_type === 'supplier_return' ? 'cash' : $entry->refund_method,
            default                        => null,
        };
    }
}
