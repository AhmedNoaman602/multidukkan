<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payment extends Model
{
    /** @use HasFactory<\Database\Factories\PaymentFactory> */
    use HasFactory, ScopedToTenant, SoftDeletes;
    protected $fillable = [
        'tenant_id',
        'order_id',
        'customer_id',
        'amount',
        'method',
        'paid_at',
        'is_auto_reversible',
        'counts_as_cash',
        'payment_reference',
        'customer_return_id',
        'cash_sheet_line_id',
        'receipt_id',
    ];

    protected $casts = [
        'is_auto_reversible' => 'boolean',
        'counts_as_cash'     => 'boolean',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function customerReturn()
    {
        return $this->belongsTo(CustomerReturn::class);
    }

    public function receipt()
    {
        return $this->belongsTo(CustomerReceipt::class, 'receipt_id');
    }

    /** Why this payment's money is already settled, so its receipt can't be split again. */
    public function settledReason(): ?string
    {
        return match (true) {
            (bool) $this->order?->trashed() => 'cancelled',
            $this->refunded_amount > 0      => 'refunded',
            default                         => null,
        };
    }

    public function scopeCashOnly($query)
    {
        return $query->where('counts_as_cash', true);
    }

    public function scopeCreditOnly($query)
    {
        return $query->where('is_auto_reversible', true);
    }
}
