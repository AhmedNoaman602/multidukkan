<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OpeningBalanceService;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An opening supplier balance is an old debt, not spending: purchase figures leave it out,
 * everything that shows what we still owe keeps it.
 */
class SupplierOpeningBalanceReadersTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Warehouse $shelf;
    private User $admin;
    private Supplier $supplier;
    private Product $product;
    private string $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $store          = Store::factory()->withShelf()->create(['tenant_id' => $this->tenant->id]);
        $this->shelf    = $store->shelf;
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'unit' => 'pcs']);
        $this->today    = LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();
    }

    private function open(float $amount = 1000): PurchaseOrder
    {
        return app(OpeningBalanceService::class)->openSupplier($this->supplier, $amount, $this->today, $this->admin);
    }

    private function purchase(): PurchaseOrder
    {
        $id = $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'items'       => [[
                'product_id'   => $this->product->id,
                'warehouse_id' => $this->shelf->id,
                'quantity'     => 30,
                'unit_price'   => 10,
            ]],
        ])->assertStatus(201)->json('data.id');

        return PurchaseOrder::findOrFail($id);
    }

    private function pay(PurchaseOrder $purchaseOrder, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id'       => $this->supplier->id,
            'purchase_order_id' => $purchaseOrder->id,
            'amount'            => $amount,
            'method'            => 'cash',
        ])->assertStatus(201);
    }

    // S1, S2, S3 — purchases page

    public function test_purchases_page_stats_count_purchases_and_show_the_opening_left_separately(): void
    {
        $opening = $this->open();
        $this->purchase();
        $this->pay($opening, 400);

        $this->actingAs($this->admin)->getJson('/api/purchase-orders')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('stats.total_orders', 1)
            ->assertJsonPath('stats.total_spent', 300)
            ->assertJsonPath('stats.paid_amount', 0)
            ->assertJsonPath('stats.returned_amount', 0)
            ->assertJsonPath('stats.unpaid_amount', 300)
            ->assertJsonPath('stats.opening_unpaid', 600);
    }

    public function test_paying_the_opening_is_not_counted_as_paid_for_purchases(): void
    {
        $opening = $this->open();
        $later = $this->purchase();
        $this->pay($opening, 1000);
        $this->pay($later, 100);

        $this->actingAs($this->admin)->getJson('/api/purchase-orders')
            ->assertOk()
            ->assertJsonPath('stats.total_spent', 300)
            ->assertJsonPath('stats.paid_amount', 100)
            ->assertJsonPath('stats.unpaid_amount', 200)
            ->assertJsonPath('stats.opening_unpaid', 0);
    }

    public function test_the_opening_left_ignores_the_search_filter(): void
    {
        $this->open();
        $later = $this->purchase();

        $this->actingAs($this->admin)->getJson('/api/purchase-orders?search='.urlencode($later->invoice_number))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('stats.opening_unpaid', 1000);
    }

    public function test_the_opening_left_is_zero_without_openings(): void
    {
        $this->purchase();

        $this->actingAs($this->admin)->getJson('/api/purchase-orders')
            ->assertOk()
            ->assertJsonPath('stats.opening_unpaid', 0);
    }

    public function test_a_cancelled_opening_is_not_left_to_pay(): void
    {
        $opening = $this->open();
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$opening->id}")->assertOk();

        $this->actingAs($this->admin)->getJson('/api/purchase-orders')
            ->assertOk()
            ->assertJsonPath('stats.opening_unpaid', 0);
    }

    public function test_the_list_labels_each_document_with_its_kind(): void
    {
        $opening = $this->open();
        $later = $this->purchase();

        $kinds = collect($this->actingAs($this->admin)->getJson('/api/purchase-orders')->json('data'))->pluck('kind', 'id');

        $this->assertSame(PurchaseOrder::KIND_OPENING, $kinds[$opening->id]);
        $this->assertSame(PurchaseOrder::KIND_PURCHASE, $kinds[$later->id]);
    }

    // S4 — global search

    public function test_search_sends_the_kind(): void
    {
        $opening = $this->open();

        $found = collect($this->actingAs($this->admin)->getJson('/api/search?q=POB')->assertOk()->json('purchase_orders'));

        $this->assertSame(PurchaseOrder::KIND_OPENING, $found->firstWhere('id', $opening->id)['kind']);
    }

    // S6 — supplier page

    public function test_supplier_page_lists_the_opening_with_its_kind_and_what_is_left(): void
    {
        $opening = $this->open();
        $this->pay($opening, 250);

        $row = collect($this->actingAs($this->admin)->getJson("/api/suppliers/{$this->supplier->id}/summary")
            ->assertOk()
            ->assertJsonPath('balance', 750)
            ->json('purchase_orders'))->firstWhere('id', $opening->id);

        $this->assertSame(PurchaseOrder::KIND_OPENING, $row['kind']);
        $this->assertEquals(750, $row['amount_remaining']);
    }

    // S7 — account statement

    public function test_statement_shows_an_opening_row_outside_total_purchases(): void
    {
        $opening = $this->open();
        $this->purchase();

        $response = $this->actingAs($this->admin)
            ->getJson("/api/suppliers/{$this->supplier->id}/statement?from={$this->today}&to={$this->today}")
            ->assertOk()
            ->assertJsonPath('data.summary.purchases', '300.00')
            ->assertJsonPath('data.summary.opening', '1000.00')
            ->assertJsonPath('data.closing', '1300.00');

        $row = collect($response->json('data.rows'))->firstWhere('document', $opening->invoice_number);
        $this->assertSame('opening', $row['kind']);
        $this->assertSame('1000.00', $row['debit']);
    }

    public function test_cancelling_an_opening_shows_a_cancel_row_and_nets_to_zero(): void
    {
        $opening = $this->open();
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$opening->id}")->assertOk();

        $this->actingAs($this->admin)
            ->getJson("/api/suppliers/{$this->supplier->id}/statement?from={$this->today}&to={$this->today}")
            ->assertOk()
            ->assertJsonPath('data.summary.opening', '1000.00')
            ->assertJsonPath('data.summary.cancelled', '1000.00')
            ->assertJsonPath('data.closing', '0.00');
    }

    // S8 — purchase page

    public function test_purchase_page_sends_the_kind(): void
    {
        $opening = $this->open();

        $this->actingAs($this->admin)->getJson("/api/purchase-orders/{$opening->id}")
            ->assertOk()
            ->assertJsonPath('data.kind', 'opening')
            ->assertJsonPath('data.items_count', 0)
            ->assertJsonPath('data.total', 1000);
    }
}
