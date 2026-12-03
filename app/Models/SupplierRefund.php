<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;

class SupplierRefund extends Model
{
    use ScopedToTenant;

    public const METHODS = ['cash', 'bank_transfer', 'check'];

    protected $fillable = [
        'tenant_id',
        'supplier_id',
        'amount',
        'method',
        'notes',
        'created_by',
        'reversed_at',
        'reversed_by',
        'reversal_reason',
    ];

    protected $casts = [
        'amount'      => 'decimal:2',
        'reversed_at' => 'datetime',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function isReversed(): bool
    {
        return $this->reversed_at !== null;
    }
}
