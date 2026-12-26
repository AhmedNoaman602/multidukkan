<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;

class CashSheetLine extends Model
{
    use ScopedToTenant;

    const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'cash_sheet_id',
        'position',
        'customer_id',
        'amount',
        'credit_amount',
        'method',
        'receipt_id',
    ];

    protected $casts = [
        'position'      => 'integer',
        'amount'        => 'decimal:2',
        'credit_amount' => 'decimal:2',
    ];

    public function cashSheet()
    {
        return $this->belongsTo(CashSheet::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function receipt()
    {
        return $this->belongsTo(CustomerReceipt::class, 'receipt_id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }
}
