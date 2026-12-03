<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;

class SupplierReturnItem extends Model
{
    use ScopedToTenant;

    protected $fillable = [
        'tenant_id',
        'supplier_return_id',
        'purchase_order_item_id',
        'product_id',
        'warehouse_id',
        'quantity',
        'conversion_factor',
        'base_quantity',
        'line_amount',
        'unit_cost',
    ];

    protected $casts = [
        'quantity'          => 'integer',
        'conversion_factor' => 'integer',
        'base_quantity'     => 'integer',
        'line_amount'       => 'decimal:2',
        'unit_cost'         => 'decimal:4',
    ];

    public function supplierReturn()
    {
        return $this->belongsTo(SupplierReturn::class);
    }

    public function purchaseOrderItem()
    {
        return $this->belongsTo(PurchaseOrderItem::class);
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
