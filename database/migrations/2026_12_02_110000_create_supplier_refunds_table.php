<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A supplier paying back credit we held with him. The row keeps what the ledger has no place
// for: the method, who recorded it, and whether and why it was reversed. Both ledger entries
// (SUPPLIER_REFUND and SUPPLIER_REFUND_REVERSAL) reference it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('method', 20);
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->datetimes();

            $table->index(['tenant_id', 'supplier_id'], 'supplier_refunds_tenant_supplier_idx');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach ([
                'chk_supplier_refunds_amount'   => 'amount > 0',
                'chk_supplier_refunds_method'   => "method IN ('cash', 'bank_transfer', 'check')",
                'chk_supplier_refunds_reversed' => '(reversed_at IS NULL) = (reversal_reason IS NULL)',
            ] as $name => $rule) {
                DB::statement("ALTER TABLE supplier_refunds ADD CONSTRAINT {$name} CHECK ({$rule})");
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

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $used = DB::table('ledger_entries')->where('type', 'SUPPLIER_REFUND_REVERSAL')->count();
            if ($used > 0) {
                throw new RuntimeException("{$used} SUPPLIER_REFUND_REVERSAL ledger entries exist; removing the type would corrupt them.");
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
                'SUPPLIER_REFUND'
            ) NOT NULL");
        }

        Schema::dropIfExists('supplier_refunds');
    }
};
