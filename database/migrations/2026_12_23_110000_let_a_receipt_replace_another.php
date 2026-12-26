<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Correcting a receipt keeps the old one and its payments, marked deleted, and points the new
// one at it. RECEIPT_REVERSAL (a customer debit) undoes the old receipt in the ledger.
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
    ];

    public function up(): void
    {
        Schema::table('customer_receipts', function (Blueprint $table) {
            $table->foreignId('replaces_receipt_id')->nullable()->unique()->after('source')
                ->constrained('customer_receipts')->restrictOnDelete();
            $table->softDeletesDatetime();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->softDeletesDatetime();
        });

        $this->setTypes([...self::TYPES, 'RECEIPT_REVERSAL']);
    }

    public function down(): void
    {
        $replaced = DB::table('customer_receipts')->whereNotNull('deleted_at')->count();
        $reversed = DB::table('ledger_entries')->where('type', 'RECEIPT_REVERSAL')->count();
        $hidden   = DB::table('payments')->whereNotNull('deleted_at')->count();

        if ($replaced + $reversed + $hidden > 0) {
            throw new RuntimeException('Some receipts were corrected; removing the marks would count their old payments again.');
        }

        $this->setTypes(self::TYPES);

        Schema::table('payments', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });

        Schema::table('customer_receipts', function (Blueprint $table) {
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
