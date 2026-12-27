<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Money paid to a supplier once. Its payments always add up to amount: one per purchase it
 * paid, and one with no purchase for what was kept as credit.
 * A corrected receipt is soft-deleted with its payments, and the new one points at it.
 */
class SupplierReceipt extends Model
{
    use ScopedToTenant, SoftDeletes;

    const SOURCE_BALANCE  = 'balance';
    const SOURCE_PURCHASE = 'purchase';
    const SOURCE_SHEET    = 'sheet';

    protected $fillable = [
        'tenant_id',
        'supplier_id',
        'user_id',
        'amount',
        'method',
        'paid_at',
        'source',
        'replaces_receipt_id',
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

    /** The reversed ones, only for a live receipt: correcting one soft-deletes its payments too. */
    public function cancelledPayments()
    {
        return $this->hasMany(SupplierPayment::class)->onlyTrashed()->orderBy('id');
    }

    public function ledgerEntries()
    {
        return $this->hasMany(LedgerEntry::class)->orderBy('id');
    }

    public function replaces()
    {
        return $this->belongsTo(self::class, 'replaces_receipt_id')->withTrashed();
    }

    public function sheetLine()
    {
        return $this->hasOne(SupplierSheetLine::class);
    }

    /** A reversed payment is soft-deleted, so it is what the remaining payments fall short by. */
    public function reversedAmount(): float
    {
        return round((float) $this->amount - (float) $this->payments->sum('amount'), 2);
    }

    /** Why it can't be corrected: one reversed payment is enough. Null when it can. */
    public function editBlocked(): ?string
    {
        return $this->reversedAmount() === 0.0 ? null : 'reversed';
    }
}
