<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Credit the shop had with a supplier in the previous program. Neither a payment nor restored
// credit: no money moved and nothing was cancelled, so it gets its own type.
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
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
                'SUPPLIER_REFUND',
                'SUPPLIER_REFUND_REVERSAL',
                'SUPPLIER_OPENING_CREDIT'
            ) NOT NULL");
        }
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $used = DB::table('ledger_entries')->where('type', 'SUPPLIER_OPENING_CREDIT')->count();
            if ($used > 0) {
                throw new RuntimeException("{$used} SUPPLIER_OPENING_CREDIT ledger entries exist; removing the type would corrupt them.");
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
                'SUPPLIER_CREDIT_RESTORED',
                'SUPPLIER_RETURN',
                'SUPPLIER_REFUND',
                'SUPPLIER_REFUND_REVERSAL'
            ) NOT NULL");
        }
    }
};
