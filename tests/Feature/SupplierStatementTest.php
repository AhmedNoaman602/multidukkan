<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SupplierStatementTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Supplier $supplier;
    protected Product $product;
    protected User $admin;
    protected Warehouse $shelf;
    protected LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'cost_price' => 100]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
        $this->ledger = app(LedgerService::class);
    }

    private function enteredAt(string $cairoTime): void
    {
        $this->travelTo(Carbon::parse($cairoTime, 'Africa/Cairo'));
    }

    private function purchase(int $quantity, float $unitPrice = 100, ?Supplier $supplier = null): PurchaseOrder
    {
        $id = $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'items'       => [[
                'product_id'   => $this->product->id,
                'quantity'     => $quantity,
                'warehouse_id' => $this->shelf->id,
                'unit_price'   => $unitPrice,
            ]],
        ])->assertCreated()->json('data.id');

        return PurchaseOrder::findOrFail($id);
    }

    private function pay(PurchaseOrder $po, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id'       => $this->supplier->id,
            'purchase_order_id' => $po->id,
            'amount'            => $amount,
            'method'            => 'cash',
        ])->assertCreated();
    }

    private function openingOn(string $date): float
    {
        return $this->ledger->supplierBalanceBefore($this->tenant->id, $this->supplier->id, $date);
    }

    public function test_the_opening_balance_counts_only_entries_before_the_day(): void
    {
        $this->enteredAt('2026-12-01 12:00');
        $po = $this->purchase(5);

        $this->enteredAt('2026-12-05 12:00');
        $this->pay($po, 200);

        $this->assertEquals(0, $this->openingOn('2026-12-01'));
        $this->assertEquals(500, $this->openingOn('2026-12-02'));
        $this->assertEquals(500, $this->openingOn('2026-12-05'));
        $this->assertEquals(300, $this->openingOn('2026-12-06'));
        $this->assertEquals(
            $this->ledger->getSupplierBalance($this->tenant->id, $this->supplier->id),
            $this->openingOn('2026-12-06'),
        );
    }

    public function test_a_payment_entered_just_after_midnight_belongs_to_the_shops_day_not_the_utc_day(): void
    {
        $this->enteredAt('2026-11-20 12:00');
        $po = $this->purchase(5);

        $this->enteredAt('2026-12-01 00:30');
        $this->pay($po, 200);

        $this->assertEquals(500, $this->openingOn('2026-12-01'));
        $this->assertEquals(300, $this->openingOn('2026-12-02'));
    }

    public function test_another_suppliers_purchases_are_not_counted(): void
    {
        $other = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->enteredAt('2026-12-01 12:00');
        $this->purchase(5);
        $this->purchase(3, 100, $other);

        $this->assertEquals(500, $this->openingOn('2026-12-02'));
        $this->assertEquals(300, $this->ledger->supplierBalanceBefore($this->tenant->id, $other->id, '2026-12-02'));
    }
}
