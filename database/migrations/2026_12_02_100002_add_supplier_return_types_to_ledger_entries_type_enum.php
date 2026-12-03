<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// SUPPLIER_RETURN: goods sent back to a supplier lower what we owe (a supplier credit).
// SUPPLIER_REFUND: cash the supplier hands back from our credit with him (a supplier debit).
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE ledger_entries MODIFY COLUMN type ENUM(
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
                'SUPPLIER_REFUND'
            ) NOT NULL");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        $used = DB::table('ledger_entries')->whereIn('type', ['SUPPLIER_RETURN', 'SUPPLIER_REFUND'])->count();
        if ($used > 0) {
            throw new RuntimeException("{$used} supplier return ledger entries exist; removing the types would corrupt them.");
        }

        DB::statement("ALTER TABLE ledger_entries MODIFY COLUMN type ENUM(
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
            'SUPPLIER_CREDIT_RESTORED'
        ) NOT NULL");
    }
};
