<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('sheet_date');
            $table->decimal('total', 14, 2);
            $table->datetimes();

            $table->index(['tenant_id', 'sheet_date']);
        });

        Schema::create('supplier_sheet_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_sheet_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->foreignId('supplier_receipt_id')->unique()->constrained()->restrictOnDelete();
            $table->dateTime('created_at');

            $table->unique(['supplier_sheet_id', 'position']);
        });

        Schema::table('idempotency_keys', function (Blueprint $table) {
            $table->foreignId('supplier_sheet_id')->nullable()->after('cash_sheet_id')
                ->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('supplier_sheets')->exists()) {
            throw new RuntimeException('Supplier sheets were saved, so their tables cannot be removed.');
        }

        Schema::table('idempotency_keys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_sheet_id');
        });

        Schema::dropIfExists('supplier_sheet_lines');
        Schema::dropIfExists('supplier_sheets');
    }
};
