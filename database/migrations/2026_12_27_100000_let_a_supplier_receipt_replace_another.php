<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Same as customer receipts: correcting one keeps the old receipt, marked deleted, and points the
// new one at it. SUPPLIER_RECEIPT_REVERSAL (a supplier debit) undoes the old one in the ledger.
return new class extends Migration
{
    private const TYPES = [
        'ORDER_CHARGE',
        'PAYMENT',
        'CREDIT_APPLY',
        'CREDIT_CONSUMED',
        'REVERSAL',
        'PURCHASE_CHARGE',
        'PURCHASE_REVERSAL',
        'SUPPLIER_PAYMENT',
        'REFUND',
        'SUPPLIER_PAYMENT_REVERSAL',
        'CREDIT_PAYOUT',
        'SUPPLIER_CREDIT_CONSUMED',
        'SUPPLIER_CREDIT_RESTORED',
        'SUPPLIER_RETURN',
        'SUPPLIER_REFUND',
        'SUPPLIER_REFUND_REVERSAL',
        'SUPPLIER_OPENING_CREDIT',
        'RECEIPT_REVERSAL',
    ];

    public function up(): void
    {
        Schema::table('supplier_receipts', function (Blueprint $table) {
            $table->foreignId('replaces_receipt_id')->nullable()->unique()->after('source')
                ->constrained('supplier_receipts')->restrictOnDelete();
            $table->softDeletesDatetime();
        });

        $this->setTypes([...self::TYPES, 'SUPPLIER_RECEIPT_REVERSAL']);
    }

    public function down(): void
    {
        $replaced = DB::table('supplier_receipts')->whereNotNull('deleted_at')->count();
        $reversed = DB::table('ledger_entries')->where('type', 'SUPPLIER_RECEIPT_REVERSAL')->count();

        if ($replaced + $reversed > 0) {
            throw new RuntimeException('Some supplier receipts were corrected; removing the marks would show the old ones as current.');
        }

        $this->setTypes(self::TYPES);

        Schema::table('supplier_receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replaces_receipt_id');
            $table->dropSoftDeletes();
        });
    }

    private function setTypes(array $types): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE ledger_entries MODIFY COLUMN type ENUM('".implode("','", $types)."') NOT NULL");
        }
    }
};
