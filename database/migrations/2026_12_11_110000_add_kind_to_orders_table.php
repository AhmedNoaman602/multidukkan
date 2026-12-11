<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('kind', 16)->default('sale')->after('customer_id');
            // Virtual, not stored: customer_id has a cascading foreign key (same as warehouses.shelf_store_id).
            $table->unsignedBigInteger('opening_customer_id')->nullable()
                ->virtualAs("CASE WHEN kind = 'opening' AND deleted_at IS NULL THEN customer_id END");
            $table->unique('opening_customer_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['opening_customer_id']);
            $table->dropColumn(['opening_customer_id', 'kind']);
        });
    }
};
