<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    use ScopedToTenant;

    protected $fillable = [
        'tenant_id',
        'idempotency_key',
        'operation',
        'request_hash',
        'payment_ids',
        'cash_sheet_id',
        'supplier_sheet_id',
    ];

    protected $casts = [
        'payment_ids' => 'array',
    ];
}
