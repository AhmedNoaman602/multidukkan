<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('return_number');
            $table->date('return_date');
            $table->decimal('total_value', 10, 2);
            $table->decimal('offset_amount', 10, 2)->default(0);
            $table->decimal('cash_amount', 10, 2)->default(0);
            $table->decimal('credit_amount', 10, 2)->default(0);
            $table->string('status', 20)->default('posted');
            $table->dateTime('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->datetimes();

            $table->unique(['tenant_id', 'return_number']);
            $table->index(['tenant_id', 'return_date'], 'customer_returns_tenant_date_idx');
            $table->index(['tenant_id', 'customer_id'], 'customer_returns_tenant_customer_idx');
        });

        Schema::create('customer_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('conversion_factor');
            $table->unsignedInteger('base_quantity');
            $table->decimal('line_value', 10, 2);
            $table->decimal('unit_cost', 12, 4);
            $table->datetimes();
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach ([
                'chk_customer_returns_amounts_not_negative' => 'total_value >= 0 AND offset_amount >= 0 AND cash_amount >= 0 AND credit_amount >= 0',
                'chk_customer_returns_breakdown_adds_up'    => 'total_value = offset_amount + cash_amount + credit_amount',
                'chk_customer_returns_status'               => "status IN ('posted', 'reversed')",
                'chk_customer_returns_reversed_at'          => "(status = 'reversed') = (reversed_at IS NOT NULL)",
            ] as $name => $rule) {
                DB::statement("ALTER TABLE customer_returns ADD CONSTRAINT {$name} CHECK ({$rule})");
            }

            foreach ([
                'chk_customer_return_items_quantity'      => 'quantity > 0 AND conversion_factor > 0',
                'chk_customer_return_items_base_quantity' => 'base_quantity = quantity * conversion_factor',
                'chk_customer_return_items_amounts'       => 'line_value >= 0 AND unit_cost >= 0',
            ] as $name => $rule) {
                DB::statement("ALTER TABLE customer_return_items ADD CONSTRAINT {$name} CHECK ({$rule})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_return_items');
        Schema::dropIfExists('customer_returns');
    }
};
