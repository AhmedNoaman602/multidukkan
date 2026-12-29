<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\SupplierReceipt;
use App\Models\SupplierSheet;
use App\Models\User;
use App\Support\LocalDateRange;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A day's payments to suppliers saved as one record: every line or none.
 */
class SupplierSheetService
{
    public function __construct(
        protected SupplierPaymentService $payments,
        protected IdempotencyService $idempotency,
    ) {}

    /**
     * Suppliers are locked in id order before any line runs, so two sheets that share
     * suppliers always queue on the same first lock instead of waiting on each other.
     */
    public function create(array $data, User $user): SupplierSheet
    {
        return DB::transaction(function () use ($data, $user) {
            $lines       = array_values($data['lines']);
            $idempotency = $this->idempotency->reserve($user, $data['idempotency_key'] ?? null, 'supplier_sheet', $this->keyDetails($data, $lines));
            if ($idempotency?->supplier_sheet_id !== null) {
                return SupplierSheet::findOrFail($idempotency->supplier_sheet_id);
            }

            $suppliers = Supplier::where('tenant_id', $user->tenant_id)
                ->whereIn('id', array_column($lines, 'supplier_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $sheetDate = $data['sheet_date'] ?? LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();
            $paidAt    = LocalDateRange::paidAtFor($sheetDate);

            $sheet = SupplierSheet::create([
                'tenant_id'  => $user->tenant_id,
                'user_id'    => $user->id,
                'sheet_date' => $sheetDate,
                'total'      => round(array_sum(array_map(fn (array $line) => (float) $line['amount'], $lines)), 2),
            ]);

            foreach ($lines as $index => $line) {
                try {
                    $receipt = $this->payments->applyPayment(
                        $suppliers[$line['supplier_id']], $line, $user, $paidAt, SupplierReceipt::SOURCE_SHEET
                    );
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(["lines.$index.amount" => Arr::flatten($e->errors())]);
                }

                $sheet->lines()->create([
                    'tenant_id'           => $user->tenant_id,
                    'position'            => $index + 1,
                    'supplier_receipt_id' => $receipt->id,
                ]);
            }

            $idempotency?->update(['supplier_sheet_id' => $sheet->id]);

            return $sheet;
        }, attempts: 3);
    }

    /**
     * The details a retry must repeat. Keep the order: it is part of the hash.
     */
    private function keyDetails(array $data, array $lines): array
    {
        return [
            'sheet_date' => $data['sheet_date'] ?? null,
            'lines'      => array_map(fn (array $line) => [
                (int) $line['supplier_id'],
                number_format((float) $line['amount'], 2, '.', ''),
                $line['method'],
            ], $lines),
        ];
    }
}
