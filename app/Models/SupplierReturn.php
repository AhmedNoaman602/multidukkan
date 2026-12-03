<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class SupplierReturn extends Model
{
    use ScopedToTenant;

    public const STATUS_POSTED = 'posted';

    protected $fillable = [
        'tenant_id',
        'supplier_id',
        'purchase_order_id',
        'return_number',
        'return_date',
        'total_value',
        'offset_amount',
        'cash_amount',
        'credit_amount',
        'status',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'return_date'   => 'date',
        'total_value'   => 'decimal:2',
        'offset_amount' => 'decimal:2',
        'cash_amount'   => 'decimal:2',
        'credit_amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::updating(function (SupplierReturn $return) {
            if ($return->isDirty('return_number')) {
                throw new LogicException('A return number cannot change once saved.');
            }
        });
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class)->withTrashed();
    }

    public function items()
    {
        return $this->hasMany(SupplierReturnItem::class);
    }

    public function offsets()
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
