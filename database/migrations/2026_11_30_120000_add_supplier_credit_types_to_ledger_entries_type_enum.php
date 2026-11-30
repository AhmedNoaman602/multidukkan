<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// SUPPLIER_CREDIT_CONSUMED: supplier credit used to pay a purchase order (a supplier debit).
// SUPPLIER_CREDIT_RESTORED: that credit given back when the purchase order is cancelled (a supplier credit).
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
                'SUPPLIER_CREDIT_RESTORED'
            ) NOT NULL");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        $used = DB::table('ledger_entries')->whereIn('type', ['SUPPLIER_CREDIT_CONSUMED', 'SUPPLIER_CREDIT_RESTORED'])->count();
        if ($used > 0) {
            throw new RuntimeException("{$used} supplier credit ledger entries exist; removing the types would corrupt them.");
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
            'CREDIT_PAYOUT'
        ) NOT NULL");
    }
};
