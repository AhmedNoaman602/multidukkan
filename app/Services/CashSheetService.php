<?php

namespace App\Services;

use App\Models\CashSheet;
use App\Models\CashSheetLine;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\User;
use App\Support\LocalDateRange;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A day's collections saved as one record: every line or none.
 */
class CashSheetService
{
    public function __construct(
        protected PaymentService $payments,
        protected IdempotencyService $idempotency,
    ) {}

    /**
     * Customers are locked in id order before any line runs, so two sheets that share
     * customers always queue on the same first lock instead of waiting on each other.
     */
    public function create(array $data, User $user): CashSheet
    {
        return DB::transaction(function () use ($data, $user) {
            $idempotency = $this->idempotency->reserve($user, $data['idempotency_key'] ?? null, 'cash_sheet', $this->keyDetails($data));
            if ($idempotency?->cash_sheet_id !== null) {
                return CashSheet::with(['lines.customer', 'user'])->findOrFail($idempotency->cash_sheet_id);
            }

            $customers = Customer::where('tenant_id', $user->tenant_id)
                ->whereIn('id', array_column($data['lines'], 'customer_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $sheetDate = $data['sheet_date'] ?? LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();
            $paidAt    = $this->payments->paidAtFor($sheetDate);

            $sheet = CashSheet::create([
                'tenant_id'  => $user->tenant_id,
                'store_id'   => $user->store_id,
                'user_id'    => $user->id,
                'sheet_date' => $sheetDate,
                'total'      => round(array_sum(array_map(fn (array $line) => (float) $line['amount'], $data['lines'])), 2),
            ]);

            foreach (array_values($data['lines']) as $index => $line) {
                $sheetLine = CashSheetLine::create([
                    'tenant_id'     => $user->tenant_id,
                    'cash_sheet_id' => $sheet->id,
                    'position'      => $index + 1,
                    'customer_id'   => $line['customer_id'],
                    'amount'        => $line['amount'],
                    'credit_amount' => 0,
                    'method'        => $line['method'],
                ]);

                try {
                    $receipt = $this->payments->applyAuto(
                        $customers[$line['customer_id']],
                        $line + ['cash_sheet_line_id' => $sheetLine->id],
                        $user,
                        $paidAt,
                        CustomerReceipt::SOURCE_SHEET,
                    );
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(["lines.$index.amount" => Arr::flatten($e->errors())]);
                }

                $sheetLine->update([
                    'receipt_id'    => $receipt->id,
                    'credit_amount' => $receipt->credit_amount,
                ]);
            }

            $idempotency?->update(['cash_sheet_id' => $sheet->id]);

            return $sheet->load(['lines.customer', 'user']);
        }, attempts: 3);
    }

    /**
     * The details a retry must repeat. Keep the order: it is part of the hash.
     */
    private function keyDetails(array $data): array
    {
        return [
            'sheet_date' => $data['sheet_date'] ?? null,
            'lines'      => array_map(fn (array $line) => [
                (int) $line['customer_id'],
                number_format((float) $line['amount'], 2, '.', ''),
                $line['method'],
            ], array_values($data['lines'])),
        ];
    }
}
