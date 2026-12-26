<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('method', 20);
            $table->dateTime('paid_at');
            $table->string('source', 20);
            $table->datetimes();

            $table->index(['tenant_id', 'supplier_id', 'paid_at']);
        });

        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->foreignId('supplier_receipt_id')->nullable()->after('supplier_return_id')
                ->constrained()->restrictOnDelete();
        });

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->foreignId('supplier_receipt_id')->nullable()->after('receipt_id')
                ->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['ledger_entries', 'supplier_payments'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('supplier_receipt_id');
            });
        }

        Schema::dropIfExists('supplier_receipts');
    }
};
