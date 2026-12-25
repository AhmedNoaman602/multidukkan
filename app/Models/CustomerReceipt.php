<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Money a customer handed over once. Its payments plus credit_amount always equal amount.
 * A corrected receipt is soft-deleted with its payments, and the new one points at it.
 */
class CustomerReceipt extends Model
{
    use ScopedToTenant, SoftDeletes;

    const SOURCE_BALANCE = 'balance';
    const SOURCE_SHEET   = 'sheet';
    const SOURCE_INVOICE = 'invoice';
    const SOURCE_SALE    = 'sale';

    protected $fillable = [
        'tenant_id',
        'store_id',
        'customer_id',
        'user_id',
        'amount',
        'credit_amount',
        'method',
        'payment_reference',
        'paid_at',
        'source',
        'replaces_receipt_id',
    ];

    protected $casts = [
        'amount'        => 'decimal:2',
        'credit_amount' => 'decimal:2',
        'paid_at'       => 'datetime',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'receipt_id')->orderBy('id');
    }

    public function ledgerEntries()
    {
        return $this->hasMany(LedgerEntry::class, 'receipt_id')->orderBy('id');
    }

    public function cashSheetLine()
    {
        return $this->hasOne(CashSheetLine::class, 'receipt_id');
    }

    public function replaces()
    {
        return $this->belongsTo(self::class, 'replaces_receipt_id')->withTrashed();
    }

    /** Why it can't be corrected: one settled payment is enough. Null when it can. */
    public function editBlocked(): ?string
    {
        return $this->payments->map->settledReason()->first(fn (?string $reason) => $reason !== null);
    }
}
