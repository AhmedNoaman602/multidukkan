<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Money paid to a supplier once. Its payments always add up to amount: one per purchase it
 * paid, and one with no purchase for what was kept as credit.
 */
class SupplierReceipt extends Model
{
    use ScopedToTenant;

    const SOURCE_BALANCE  = 'balance';
    const SOURCE_PURCHASE = 'purchase';

    protected $fillable = [
        'tenant_id',
        'supplier_id',
        'user_id',
        'amount',
        'method',
        'paid_at',
        'source',
    ];

    protected $casts = [
        'amount'  => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function payments()
    {
        return $this->hasMany(SupplierPayment::class)->orderBy('id');
    }

    public function ledgerEntries()
    {
        return $this->hasMany(LedgerEntry::class)->orderBy('id');
    }
}
