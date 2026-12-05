<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierReturn;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Support\LocalDateRange;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SupplierReturnTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Supplier $supplier;
    protected Product $hammer;
    protected User $admin;
    protected Warehouse $shelf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->hammer   = Product::factory()->create(['tenant_id' => $this->tenant->id, 'cost_price' => 100]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->hammer->id, 'quantity' => 10,
        ]);
    }

    private function purchase(int $quantity, float $unitPrice = 100, ?Supplier $supplier = null): PurchaseOrder
    {
        $id = $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'items'       => [['product_id' => $this->hammer->id, 'quantity' => $quantity, 'warehouse_id' => $this->shelf->id, 'unit_price' => $unitPrice]],
        ])->assertStatus(201)->json('data.id');

        return PurchaseOrder::findOrFail($id);
    }

    private function pay(PurchaseOrder $po, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'purchase_order_id' => $po->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201);
    }

    private function line(PurchaseOrder $po): PurchaseOrderItem
    {
        return $po->items()->firstOrFail();
    }

    private function giveBack(PurchaseOrder $po, int $quantity, array $extra = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->postJson("/api/purchase-orders/{$po->id}/returns", array_merge([
            'items' => [array_merge(['purchase_order_item_id' => $this->line($po)->id, 'quantity' => $quantity], $extra['line'] ?? [])],
        ], array_diff_key($extra, ['line' => true])));
    }

    private function balance(): float
    {
        return app(LedgerService::class)->getSupplierBalance($this->tenant->id, $this->supplier->id);
    }

    private function stock(): int
    {
        return (int) Inventory::where('warehouse_id', $this->shelf->id)->where('product_id', $this->hammer->id)->value('quantity');
    }

    // ── Where the value goes ──

    public function test_a_return_from_an_unpaid_purchase_comes_off_that_purchase(): void
    {
        $po = $this->purchase(2);

        $response = $this->giveBack($po, 1)->assertStatus(201);
        $returnId = $response->json('data.id');

        $response->assertJsonPath('data.total_value', '100.00')
            ->assertJsonPath('data.offset_amount', '100.00')
            ->assertJsonPath('data.credit_amount', '0.00');
        $this->assertMatchesRegularExpression('/^SR\d{4}-001$/', $response->json('data.return_number'));
        $this->assertDatabaseHas('supplier_payments', [
            'purchase_order_id' => $po->id, 'method' => 'return_offset', 'amount' => 100, 'supplier_return_id' => $returnId,
        ]);
        $this->assertSame(1, LedgerEntry::where('type', 'SUPPLIER_RETURN')->where('direction', 'credit')->where('amount', 100)->count());
        $this->assertEquals(100, $this->balance());
        $this->actingAs($this->admin)->getJson("/api/purchase-orders/{$po->id}")
            ->assertOk()->assertJsonPath('data.amount_remaining', 100)->assertJsonPath('data.returned_amount', 100);
    }

    public function test_the_return_pays_its_own_purchase_first_then_the_oldest(): void
    {
        $older = $this->purchase(3);
        $own   = $this->purchase(2);
        PurchaseOrder::whereKey($older->id)->update(['created_at' => now()->subDays(2)]);
        $this->pay($own, 50);

        $this->giveBack($own, 2)->assertStatus(201);

        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $own->id, 'method' => 'return_offset', 'amount' => 150]);
        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $older->id, 'method' => 'return_offset', 'amount' => 50]);
        $this->assertEquals(250, $this->balance());
    }

    public function test_what_is_left_becomes_credit_by_default_and_pays_the_next_purchase(): void
    {
        $po = $this->purchase(2);
        $this->pay($po, 200);

        $returnId = $this->giveBack($po, 1)->assertStatus(201)->assertJsonPath('data.credit_amount', '100.00')->json('data.id');

        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_RETURN', 'direction' => 'credit', 'amount' => 100,
            'reference_type' => 'supplier_return', 'reference_id' => $returnId,
        ]);
        $this->assertEquals(-100, $this->balance());

        $next = $this->purchase(1, 60);
        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $next->id, 'method' => 'credit', 'amount' => 60]);
        $this->assertEquals(-40, $this->balance());
    }

    public function test_what_is_left_can_be_taken_in_cash(): void
    {
        $po = $this->purchase(2);
        $this->pay($po, 200);

        $returnId = $this->giveBack($po, 1, ['settlement' => 'cash'])->assertStatus(201)
            ->assertJsonPath('data.cash_amount', '100.00')->json('data.id');

        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_REFUND', 'direction' => 'debit', 'amount' => 100,
            'reference_type' => 'supplier_return', 'reference_id' => $returnId,
        ]);
        $this->assertEquals(0, $this->balance());
    }

    public function test_the_amount_can_be_raised_above_or_lowered_below_the_purchase_price(): void
    {
        $po = $this->purchase(2);

        $returnId = $this->giveBack($po, 1, ['line' => ['amount' => 120]])->assertStatus(201)
            ->assertJsonPath('data.total_value', '120.00')->json('data.id');
        $this->assertDatabaseHas('supplier_return_items', ['supplier_return_id' => $returnId, 'line_amount' => 120]);
        $this->assertEquals(80, $this->balance());

        $this->giveBack($po, 1, ['line' => ['amount' => 80]])->assertStatus(201)->assertJsonPath('data.total_value', '80.00');
        $this->assertEquals(0, $this->balance());
    }

    // ── Stock and cost ──

    public function test_stock_leaves_the_line_location_and_the_average_cost_stays(): void
    {
        $po = $this->purchase(2, 130);
        $stockBefore = $this->stock();
        $average     = (float) $this->hammer->fresh()->cost_price;

        $returnId = $this->giveBack($po, 1)->assertStatus(201)->json('data.id');

        $this->assertSame($stockBefore - 1, $this->stock());
        $this->assertEquals($average, (float) $this->hammer->fresh()->cost_price);
        $this->assertDatabaseHas('supplier_return_items', [
            'supplier_return_id' => $returnId, 'quantity' => 1, 'base_quantity' => 1, 'line_amount' => 130, 'unit_cost' => $average,
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_id' => $this->hammer->id, 'warehouse_id' => $this->shelf->id, 'quantity' => 1,
            'type' => 'PURCHASE_OUT', 'reference_type' => SupplierReturn::class, 'reference_id' => $returnId,
        ]);
    }

    public function test_cannot_return_more_than_was_bought_minus_returned(): void
    {
        $po = $this->purchase(2);
        $this->giveBack($po, 1)->assertStatus(201);

        $this->giveBack($po, 2)->assertStatus(422);

        $this->assertSame(1, SupplierReturn::count());
    }

    public function test_cannot_return_more_than_the_stock_at_the_location(): void
    {
        $po = $this->purchase(2);
        Inventory::where('warehouse_id', $this->shelf->id)->where('product_id', $this->hammer->id)->update(['quantity' => 0]);

        $this->giveBack($po, 1)->assertStatus(422);

        $this->assertSame(0, SupplierReturn::count());
        $this->assertSame(0, SupplierPayment::where('method', 'return_offset')->count());
    }

    public function test_goods_can_leave_from_another_location_of_the_same_store(): void
    {
        $storage = Warehouse::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'type' => 'storage']);
        Inventory::factory()->create(['tenant_id' => $this->tenant->id, 'warehouse_id' => $storage->id, 'product_id' => $this->hammer->id, 'quantity' => 5]);
        $po = $this->purchase(2);
        $shelfBefore = $this->stock();

        $returnId = $this->giveBack($po, 1, ['line' => ['warehouse_id' => $storage->id]])->assertStatus(201)->json('data.id');

        $this->assertSame($shelfBefore, $this->stock());
        $this->assertSame(4, (int) Inventory::where('warehouse_id', $storage->id)->where('product_id', $this->hammer->id)->value('quantity'));
        $this->assertDatabaseHas('supplier_return_items', ['supplier_return_id' => $returnId, 'warehouse_id' => $storage->id]);
        $this->assertDatabaseHas('inventory_transactions', [
            'warehouse_id' => $storage->id, 'type' => 'PURCHASE_OUT', 'reference_type' => SupplierReturn::class, 'reference_id' => $returnId,
        ]);
    }

    public function test_one_line_can_be_returned_from_two_locations_but_not_beyond_what_was_bought(): void
    {
        $storage = Warehouse::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'type' => 'storage']);
        Inventory::factory()->create(['tenant_id' => $this->tenant->id, 'warehouse_id' => $storage->id, 'product_id' => $this->hammer->id, 'quantity' => 5]);
        $po   = $this->purchase(3);
        $line = $this->line($po);

        $this->actingAs($this->admin)->postJson("/api/purchase-orders/{$po->id}/returns", ['items' => [
            ['purchase_order_item_id' => $line->id, 'quantity' => 2, 'warehouse_id' => $this->shelf->id],
            ['purchase_order_item_id' => $line->id, 'quantity' => 2, 'warehouse_id' => $storage->id],
        ]])->assertStatus(422);
        $this->assertSame(0, SupplierReturn::count());

        $this->actingAs($this->admin)->postJson("/api/purchase-orders/{$po->id}/returns", ['items' => [
            ['purchase_order_item_id' => $line->id, 'quantity' => 2, 'warehouse_id' => $this->shelf->id],
            ['purchase_order_item_id' => $line->id, 'quantity' => 1, 'warehouse_id' => $storage->id],
        ]])->assertStatus(201)->assertJsonPath('data.total_value', '300.00');
    }

    public function test_goods_cannot_leave_from_another_store(): void
    {
        $otherStore = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $otherShelf = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $otherStore->id]);
        Inventory::factory()->create(['tenant_id' => $this->tenant->id, 'warehouse_id' => $otherShelf->id, 'product_id' => $this->hammer->id, 'quantity' => 5]);
        $po = $this->purchase(2);

        $this->giveBack($po, 1, ['line' => ['warehouse_id' => $otherShelf->id]])->assertStatus(422);

        $this->assertSame(0, SupplierReturn::count());
        $this->assertSame(5, (int) Inventory::where('warehouse_id', $otherShelf->id)->value('quantity'));
    }

    // ── Guards ──

    public function test_a_purchase_with_a_return_cannot_be_cancelled(): void
    {
        $po = $this->purchase(2);
        $this->pay($po, 200);
        $this->giveBack($po, 1)->assertStatus(201);

        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$po->id}")->assertStatus(422);

        $this->assertDatabaseHas('purchase_orders', ['id' => $po->id, 'deleted_at' => null]);
    }

    public function test_a_return_offset_cannot_be_reversed_by_hand(): void
    {
        $po = $this->purchase(2);
        $this->giveBack($po, 1)->assertStatus(201);
        $offsetId = SupplierPayment::where('method', 'return_offset')->value('id');

        $this->actingAs($this->admin)->deleteJson("/api/supplier-payments/{$offsetId}")->assertStatus(422);

        $this->assertDatabaseHas('supplier_payments', ['id' => $offsetId]);
    }

    public function test_cannot_return_from_a_cancelled_purchase(): void
    {
        $po = $this->purchase(2);
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$po->id}")->assertOk();

        $this->giveBack($po, 1)->assertStatus(404);
    }

    public function test_only_the_owner_can_return_to_a_supplier(): void
    {
        $po      = $this->purchase(2);
        $manager = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_manager']);

        $this->giveBack($po, 1, [], $manager)->assertStatus(403);

        $this->assertSame(0, SupplierReturn::count());
    }

    // ── What the screens read ──

    public function test_the_options_show_what_can_still_go_back_and_from_where(): void
    {
        $storage    = Warehouse::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        $otherStore = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $elsewhere  = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $otherStore->id]);
        Inventory::factory()->create(['tenant_id' => $this->tenant->id, 'warehouse_id' => $storage->id, 'product_id' => $this->hammer->id, 'quantity' => 4]);
        Inventory::factory()->create(['tenant_id' => $this->tenant->id, 'warehouse_id' => $elsewhere->id, 'product_id' => $this->hammer->id, 'quantity' => 7]);

        $po = $this->purchase(3);
        $this->giveBack($po, 1)->assertStatus(201);

        $line = $this->actingAs($this->admin)->getJson("/api/purchase-orders/{$po->id}/returns/options")
            ->assertOk()->json('data.0');

        $this->assertSame($this->line($po)->id, $line['purchase_order_item_id']);
        $this->assertSame(3, $line['bought']);
        $this->assertSame(2, $line['returnable']);
        $this->assertSame($this->shelf->id, $line['default_warehouse_id']);
        $this->assertSame(
            [[$this->shelf->id, 12], [$storage->id, 4]],
            array_map(fn ($location) => [$location['warehouse_id'], $location['base_quantity']], $line['locations'])
        );
    }

    public function test_only_the_owner_can_read_the_return_options(): void
    {
        $po      = $this->purchase(2);
        $manager = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_manager']);

        $this->actingAs($manager)->getJson("/api/purchase-orders/{$po->id}/returns/options")->assertStatus(403);
    }

    public function test_the_purchase_order_lists_its_returns(): void
    {
        $po       = $this->purchase(2);
        $returnId = $this->giveBack($po, 1)->assertStatus(201)->json('data.id');

        $this->actingAs($this->admin)->getJson("/api/purchase-orders/{$po->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.returns')
            ->assertJsonPath('data.returns.0.id', $returnId)
            ->assertJsonPath('data.returns.0.total_value', '100.00')
            ->assertJsonPath('data.returns.0.offset_amount', '100.00')
            ->assertJsonPath('data.items.0.returned_quantity', 1);
    }

    public function test_the_supplier_summary_shows_returns_refunds_and_available_credit(): void
    {
        $po = $this->purchase(1);
        $this->pay($po, 100);
        $returnId = $this->giveBack($po, 1)->assertStatus(201)->json('data.id');

        $refundId = $this->actingAs($this->admin)->postJson("/api/suppliers/{$this->supplier->id}/refunds", [
            'amount' => 40, 'method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($this->admin)->getJson("/api/suppliers/{$this->supplier->id}/summary")
            ->assertOk()
            ->assertJsonPath('available_credit', 60)
            ->assertJsonPath('returns.0.id', $returnId)
            ->assertJsonPath('returns.0.invoice_number', $po->invoice_number)
            ->assertJsonPath('returns.0.credit_amount', '100.00')
            ->assertJsonPath('refunds.0.id', $refundId)
            ->assertJsonPath('refunds.0.reversed_at', null);
    }

    // ── Lists that must not count a return as cash ──

    public function test_payment_lists_keep_returns_apart_from_cash(): void
    {
        $po = $this->purchase(2);
        $this->pay($po, 50);
        $this->giveBack($po, 1)->assertStatus(201);

        $this->actingAs($this->admin)->getJson('/api/supplier-payments')
            ->assertOk()->assertJsonPath('count', 1)->assertJsonPath('total', 50);

        $this->actingAs($this->admin)->getJson('/api/purchase-orders')
            ->assertOk()
            ->assertJsonPath('stats.paid_amount', 50)
            ->assertJsonPath('stats.returned_amount', 100)
            ->assertJsonPath('stats.unpaid_amount', 50);
    }

    // ── Preview ──

    public function test_the_preview_shows_the_split_and_saves_nothing(): void
    {
        $po = $this->purchase(2);
        $this->pay($po, 150);

        $this->actingAs($this->admin)->postJson("/api/purchase-orders/{$po->id}/returns/preview", [
            'items' => [['purchase_order_item_id' => $this->line($po)->id, 'quantity' => 1]],
        ])->assertOk()
            ->assertJsonPath('data.total_value', 100)
            ->assertJsonPath('data.offset_amount', 50)
            ->assertJsonPath('data.leftover', 50);

        $this->assertSame(0, SupplierReturn::count());
        $this->assertEquals(50, $this->balance());
    }

    // ── Returns list and one return ──

    public function test_the_returns_list_shows_the_newest_first_with_totals(): void
    {
        $first  = $this->purchase(2);
        $second = $this->purchase(3, 50);
        $this->giveBack($first, 1)->assertStatus(201);
        $newest = $this->giveBack($second, 2)->assertStatus(201)->json('data.id');

        $this->actingAs($this->admin)->getJson('/api/supplier-returns')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newest)
            ->assertJsonPath('data.0.supplier.name', $this->supplier->name)
            ->assertJsonPath('data.0.invoice_number', $second->invoice_number)
            ->assertJsonPath('data.0.items.0.product_name', $this->hammer->name)
            ->assertJsonPath('data.0.items.0.unit_name', $this->line($second)->unit_name)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('totals.count', 2)
            ->assertJsonPath('totals.total_value', '200.00')
            ->assertJsonPath('years', [$this->shopToday()->year]);
    }

    private function shopToday(): CarbonInterface
    {
        return LocalDateRange::today(LocalDateRange::businessTimezone());
    }

    public function test_the_returns_list_filters_by_supplier_search_and_date(): void
    {
        $other = Supplier::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Nile Tools']);
        $ours  = $this->giveBack($this->purchase(2), 1)->assertStatus(201)->json();
        $this->giveBack($this->purchase(2, 100, $other), 1)->assertStatus(201);

        $list = fn (array $query) => $this->actingAs($this->admin)->getJson('/api/supplier-returns?'.http_build_query($query))->assertOk();

        $list(['supplier_id' => $this->supplier->id])->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ours['data']['id']);
        $list(['search' => 'Nile'])->assertJsonCount(1, 'data')->assertJsonPath('data.0.supplier.name', 'Nile Tools');
        $list(['search' => $ours['data']['return_number']])->assertJsonCount(1, 'data')->assertJsonPath('totals.total_value', '100.00');
        $list(['date_from' => $this->shopToday()->addDay()->toDateString()])->assertJsonCount(0, 'data')->assertJsonPath('totals.count', 0);
    }

    public function test_another_tenant_cannot_list_or_open_our_returns(): void
    {
        $returnId = $this->giveBack($this->purchase(2), 1)->assertStatus(201)->json('data.id');
        $stranger = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'store_id' => null, 'role' => 'tenant_admin']);

        $this->actingAs($stranger)->getJson('/api/supplier-returns')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('totals.count', 0);
        $this->actingAs($stranger)->getJson("/api/supplier-returns/{$returnId}")->assertNotFound();
        $this->assertDatabaseCount('supplier_returns', 1);
    }

    public function test_only_the_owner_can_list_or_open_supplier_returns(): void
    {
        $returnId = $this->giveBack($this->purchase(2), 1)->assertStatus(201)->json('data.id');
        $manager  = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_manager']);

        $this->actingAs($manager)->getJson('/api/supplier-returns')->assertStatus(403);
        $this->actingAs($manager)->getJson("/api/supplier-returns/{$returnId}")->assertStatus(403);
    }

    public function test_one_return_shows_where_its_value_went_and_where_the_goods_left_from(): void
    {
        $older = $this->purchase(1);
        $own   = $this->purchase(2);
        PurchaseOrder::whereKey($older->id)->update(['created_at' => now()->subDay()]);
        $this->pay($own, 200);
        $returnId = $this->giveBack($own, 1)->assertStatus(201)->json('data.id');

        $this->actingAs($this->admin)->getJson("/api/supplier-returns/{$returnId}")
            ->assertOk()
            ->assertJsonPath('data.supplier.name', $this->supplier->name)
            ->assertJsonPath('data.creator.name', $this->admin->name)
            ->assertJsonCount(1, 'data.offsets')
            ->assertJsonPath('data.offsets.0.invoice_number', $older->invoice_number)
            ->assertJsonPath('data.offsets.0.amount', '100.00')
            ->assertJsonPath('data.items.0.warehouse_name', $this->shelf->name)
            ->assertJsonPath('data.items.0.quantity', 1);
    }
}
