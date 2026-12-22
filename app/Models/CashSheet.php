<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;

class CashSheet extends Model
{
    use ScopedToTenant;

    protected $fillable = [
        'tenant_id',
        'store_id',
        'user_id',
        'sheet_date',
        'total',
    ];

    protected $casts = [
        'sheet_date' => 'date',
        'total'      => 'decimal:2',
    ];

    public function lines()
    {
        return $this->hasMany(CashSheetLine::class)->orderBy('position');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}
