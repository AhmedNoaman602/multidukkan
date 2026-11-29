<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Tenant extends Model
{
    /** @use HasFactory<\Database\Factories\TenantFactory> */
    use HasFactory;

    const PLAN_STARTER = 'starter';
    const PLAN_PRO     = 'pro';
    const PLAN_MAX     = 'max';

    protected $fillable = [
        'name',
        'plan',
        'staff_cash_refunds_enabled',
    ];

    protected $casts = [
        'staff_cash_refunds_enabled' => 'boolean',
    ];
    public function stores()
    {
        return $this->hasMany(Store::class);
    }
    public function products()
    {
        return $this->hasMany(Product::class);
    }
    public function customers()
    {
        return $this->hasMany(Customer::class);
    }
    public function ledgerEntries()
    {
        return $this->hasMany(LedgerEntry::class);
    }
    public function warehouses()
    {
        return $this->hasMany(Warehouse::class);
    }
    public function inventories()
    {
        return $this->hasMany(Inventory::class);
    }
}
