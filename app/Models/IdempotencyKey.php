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
    ];

    protected $casts = [
        'payment_ids' => 'array',
    ];
}
