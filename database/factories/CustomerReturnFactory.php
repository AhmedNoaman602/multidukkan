<?php

namespace Database\Factories;

use App\Models\CustomerReturn;
use App\Models\Order;
use App\Support\LocalDateRange;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerReturn>
 */
class CustomerReturnFactory extends Factory
{
    public function definition(): array
    {
        $order = fn (array $attributes) => Order::withoutGlobalScopes()->withTrashed()->findOrFail($attributes['order_id']);

        return [
            'order_id'      => null,
            'tenant_id'     => fn (array $attributes) => $order($attributes)->tenant_id,
            'store_id'      => fn (array $attributes) => $order($attributes)->store_id,
            'customer_id'   => fn (array $attributes) => $order($attributes)->customer_id,
            'return_number' => fn () => 'R'.now()->year.'-'.str_pad((string) $this->faker->unique()->numberBetween(1, 999999), 3, '0', STR_PAD_LEFT),
            'return_date'   => fn () => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'total_value'   => 0,
            'offset_amount' => 0,
            'cash_amount'   => 0,
            'credit_amount' => 0,
            'status'        => CustomerReturn::STATUS_POSTED,
            'created_by'    => null,
        ];
    }
}
