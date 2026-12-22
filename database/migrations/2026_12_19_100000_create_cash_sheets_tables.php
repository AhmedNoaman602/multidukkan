<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('sheet_date');
            $table->decimal('total', 14, 2);
            $table->datetimes();

            $table->index(['tenant_id', 'sheet_date']);
        });

        Schema::create('cash_sheet_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_sheet_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->decimal('credit_amount', 10, 2);
            $table->string('method', 20);
            $table->dateTime('created_at');

            $table->unique(['cash_sheet_id', 'position']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('cash_sheet_line_id')->nullable()->after('customer_return_id')
                ->constrained()->restrictOnDelete();
        });

        Schema::table('idempotency_keys', function (Blueprint $table) {
            $table->foreignId('cash_sheet_id')->nullable()->after('payment_ids')
                ->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_sheet_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_sheet_line_id');
        });

        Schema::dropIfExists('cash_sheet_lines');
        Schema::dropIfExists('cash_sheets');
    }
};
