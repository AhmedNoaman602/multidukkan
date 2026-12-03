<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $orphanOffsets = DB::table('supplier_payments')->where('method', 'return_offset')->count();

        if ($orphanOffsets > 0) {
            throw new RuntimeException(
                "{$orphanOffsets} supplier return_offset payment(s) exist without a supplier return. "
                .'They must be reviewed before supplier_payments.supplier_return_id can be required for them.'
            );
        }

        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->foreignId('supplier_return_id')->nullable()->after('purchase_order_id')
                ->constrained()->restrictOnDelete();
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE supplier_payments ADD CONSTRAINT chk_supplier_payments_return CHECK ((method = 'return_offset') = (supplier_return_id IS NOT NULL))");
        }
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE supplier_payments DROP CHECK chk_supplier_payments_return');
        }

        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_return_id');
        });
    }
};
