<?php

namespace Database\Factories;

use App\Models\CustomerReturn;
use App\Models\CustomerReturnItem;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerReturnItem>
 */
class CustomerReturnItemFactory extends Factory
{
    public function definition(): array
    {
        $line = fn (array $attributes) => OrderItem::findOrFail($attributes['order_item_id']);

        return [
            'customer_return_id' => null,
            'order_item_id'      => null,
            'tenant_id'          => fn (array $attributes) => CustomerReturn::withoutGlobalScopes()->findOrFail($attributes['customer_return_id'])->tenant_id,
            'product_id'         => fn (array $attributes) => $line($attributes)->product_id,
            'warehouse_id'       => fn (array $attributes) => $line($attributes)->warehouse_id,
            'quantity'           => 1,
            'conversion_factor'  => fn (array $attributes) => $line($attributes)->conversion_factor,
            'base_quantity'      => fn (array $attributes) => $attributes['quantity'] * $attributes['conversion_factor'],
            'line_value'         => 0,
            'unit_cost'          => fn (array $attributes) => Product::withoutGlobalScopes()->whereKey($attributes['product_id'])->value('cost_price') ?? 0,
        ];
    }
}
