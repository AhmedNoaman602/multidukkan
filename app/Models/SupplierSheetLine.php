<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;

/** The supplier, amount and method are on the receipt. */
class SupplierSheetLine extends Model
{
    use ScopedToTenant;

    const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'supplier_sheet_id',
        'position',
        'supplier_receipt_id',
    ];

    protected $casts = [
        'position' => 'integer',
    ];

    public function sheet()
    {
        return $this->belongsTo(SupplierSheet::class, 'supplier_sheet_id');
    }

    public function receipt()
    {
        return $this->belongsTo(SupplierReceipt::class, 'supplier_receipt_id');
    }
}
