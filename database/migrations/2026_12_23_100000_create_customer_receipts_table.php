<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->decimal('credit_amount', 10, 2)->default(0);
            $table->string('method', 20);
            $table->string('payment_reference')->nullable();
            $table->dateTime('paid_at');
            $table->string('source', 20);
            $table->datetimes();

            $table->index(['tenant_id', 'customer_id', 'paid_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('receipt_id')->nullable()->after('cash_sheet_line_id')
                ->constrained('customer_receipts')->restrictOnDelete();
        });

        Schema::table('cash_sheet_lines', function (Blueprint $table) {
            $table->foreignId('receipt_id')->nullable()->after('method')
                ->constrained('customer_receipts')->restrictOnDelete();
        });

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->foreignId('receipt_id')->nullable()->after('reference_type')
                ->constrained('customer_receipts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['ledger_entries', 'cash_sheet_lines', 'payments'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('receipt_id');
            });
        }

        Schema::dropIfExists('customer_receipts');
    }
};
