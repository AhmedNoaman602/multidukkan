<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CustomerReturnItem extends Model
{
    /** @use HasFactory<\Database\Factories\CustomerReturnItemFactory> */
    use HasFactory, ScopedToTenant;

    protected $fillable = [
        'tenant_id',
        'customer_return_id',
        'order_item_id',
        'product_id',
        'warehouse_id',
        'quantity',
        'conversion_factor',
        'base_quantity',
        'line_value',
        'unit_cost',
    ];

    protected $casts = [
        'quantity'          => 'integer',
        'conversion_factor' => 'integer',
        'base_quantity'     => 'integer',
        'line_value'        => 'decimal:2',
        'unit_cost'         => 'decimal:4',
    ];

    public function customerReturn()
    {
        return $this->belongsTo(CustomerReturn::class);
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
