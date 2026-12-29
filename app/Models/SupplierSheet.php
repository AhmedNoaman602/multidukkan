<?php

namespace App\Models;

use App\Models\Concerns\ScopedToTenant;
use Illuminate\Database\Eloquent\Model;

class SupplierSheet extends Model
{
    use ScopedToTenant;

    protected $fillable = [
        'tenant_id',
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
        return $this->hasMany(SupplierSheetLine::class)->orderBy('position');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
