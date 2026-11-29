<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class CustomerReturn extends Model
{
    /** @use HasFactory<\Database\Factories\CustomerReturnFactory> */
    use HasFactory, ScopedToTenant;

    public const STATUS_POSTED   = 'posted';
    public const STATUS_REVERSED = 'reversed';

    protected $fillable = [
        'tenant_id',
        'store_id',
        'customer_id',
        'order_id',
        'return_number',
        'return_date',
        'total_value',
        'offset_amount',
        'cash_amount',
        'credit_amount',
        'status',
        'reversed_at',
        'reversed_by',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'return_date'   => 'date',
        'reversed_at'   => 'datetime',
        'total_value'   => 'decimal:2',
        'offset_amount' => 'decimal:2',
        'cash_amount'   => 'decimal:2',
        'credit_amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::updating(function (CustomerReturn $return) {
            if ($return->isDirty('return_number')) {
                throw new LogicException('A return number cannot change once saved.');
            }
        });
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function order()
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    public function items()
    {
        return $this->hasMany(CustomerReturnItem::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reverser()
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
