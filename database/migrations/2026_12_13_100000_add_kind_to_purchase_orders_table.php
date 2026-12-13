<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('kind', 16)->default('purchase')->after('supplier_id');
            // Virtual, not stored: supplier_id has a cascading foreign key (same as orders.opening_customer_id).
            $table->unsignedBigInteger('opening_supplier_id')->nullable()
                ->virtualAs("CASE WHEN kind = 'opening' AND deleted_at IS NULL THEN supplier_id END");
            $table->unique('opening_supplier_id');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropUnique(['opening_supplier_id']);
            $table->dropColumn(['opening_supplier_id', 'kind']);
        });
    }
};
