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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PurchaseOrderDateTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Supplier $supplier;
    protected Product $product;
    protected User $admin;
    protected Warehouse $shelf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $store          = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'cost_price' => 100]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
    }

    private function now(string $cairoTime): void
    {
        $this->travelTo(Carbon::parse($cairoTime, 'Africa/Cairo'));
    }

    private function purchase(?string $orderDate): TestResponse
    {
        return $this->actingAs($this->admin)->postJson('/api/purchase-orders', array_filter([
            'supplier_id' => $this->supplier->id,
            'order_date'  => $orderDate,
            'items'       => [[
                'product_id'   => $this->product->id,
                'quantity'     => 2,
                'warehouse_id' => $this->shelf->id,
                'unit_price'   => 100,
            ]],
        ], fn ($value) => $value !== null));
    }

    public function test_a_purchase_keeps_the_date_that_was_picked(): void
    {
        $this->now('2026-12-07 12:00');

        $id = $this->purchase('2026-12-03')
            ->assertCreated()
            ->assertJsonPath('data.order_date', '2026-12-03')
            ->json('data.id');

        $this->assertDatabaseHas('purchase_orders', ['id' => $id, 'order_date' => '2026-12-03']);
    }

    public function test_without_a_date_it_is_dated_today_in_the_shops_time(): void
    {
        $this->now('2026-12-07 00:30');

        $id = $this->purchase(null)->assertCreated()->json('data.id');

        $this->assertDatabaseHas('purchase_orders', ['id' => $id, 'order_date' => '2026-12-07']);
    }

    public function test_a_future_date_is_refused_and_nothing_is_saved(): void
    {
        $this->now('2026-12-07 23:30');

        $this->purchase('2026-12-08')->assertUnprocessable()->assertJsonValidationErrors('order_date');

        $this->assertDatabaseCount('purchase_orders', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_the_date_cannot_be_changed_after_saving(): void
    {
        $this->now('2026-12-07 12:00');
        $id = $this->purchase('2026-12-03')->assertCreated()->json('data.id');

        $this->actingAs($this->admin)
            ->patchJson("/api/purchase-orders/{$id}", ['order_date' => '2026-12-01', 'notes' => 'checked'])
            ->assertOk();

        $this->assertDatabaseHas('purchase_orders', ['id' => $id, 'order_date' => '2026-12-03', 'notes' => 'checked']);
    }

    public function test_the_list_filters_by_the_picked_date_not_the_entry_day(): void
    {
        $this->now('2026-12-07 12:00');
        $this->purchase('2026-11-30')->assertCreated();
        $december = $this->purchase('2026-12-03')->assertCreated()->json('data.id');

        $this->actingAs($this->admin)
            ->getJson('/api/purchase-orders?date_from=2026-12-01&date_to=2026-12-07')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $december);

        $this->actingAs($this->admin)
            ->getJson('/api/purchase-orders?year=2026&month=11')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_date', '2026-11-30');
    }

    public function test_the_years_come_from_the_picked_date(): void
    {
        $this->now('2026-01-02 12:00');
        $this->purchase('2025-12-28')->assertCreated();

        $this->actingAs($this->admin)
            ->getJson('/api/purchase-orders')
            ->assertOk()
            ->assertJsonPath('years', [2025]);

        $this->assertSame(1, PurchaseOrder::count());
    }
}
