<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $orphanOffsets = DB::table('payments')->where('method', 'return_offset')->count();

        if ($orphanOffsets > 0) {
            throw new RuntimeException(
                "{$orphanOffsets} return_offset payment(s) exist without a customer return. "
                .'They must be reviewed before payments.customer_return_id can be required for them.'
            );
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('customer_return_id')->nullable()->after('order_id')
                ->constrained()->restrictOnDelete();
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE payments ADD CONSTRAINT chk_payments_customer_return CHECK ((method = 'return_offset') = (customer_return_id IS NOT NULL))");
        }
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE payments DROP CHECK chk_payments_customer_return');
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_return_id');
        });
    }
};
