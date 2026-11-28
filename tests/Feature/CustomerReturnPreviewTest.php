<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerReturnPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Warehouse $shelf;
    protected User $admin;
    protected User $manager;
    protected User $staff;
    protected Customer $customer;
    protected Product $hammer;
    protected Product $nails;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->manager  = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_manager']);
        $this->staff    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_staff']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'price_tier' => 'default']);

        $this->hammer = $this->stocked(['price' => 50, 'cost_price' => 20, 'unit' => 'piece']);
        $this->nails  = $this->stocked(['price' => 5, 'cost_price' => 2, 'unit' => 'piece']);
    }

    private function stocked(array $attributes): Product
    {
        $product = Product::factory()->create(['tenant_id' => $this->tenant->id] + $attributes);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $product->id, 'quantity' => 500,
        ]);

        return $product;
    }

    private function sell(array $lines, array $extra = [], ?Customer $customer = null): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => ($customer ?? $this->customer)->id,
            'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items'       => $lines,
        ] + $extra)->assertStatus(201)->json('id');

        return Order::with('items')->findOrFail($id);
    }

    private function pay(Order $order, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $order->id, 'customer_id' => $order->customer_id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201);
    }

    private function line(Order $order, Product $product)
    {
        return $order->items->firstWhere('product_id', $product->id);
    }

    private function body(Order $order, Product $product, int $quantity, array $extra = []): array
    {
        return ['items' => [['order_item_id' => $this->line($order, $product)->id, 'quantity' => $quantity]]] + $extra;
    }

    private function preview(Order $order, Product $product, int $quantity, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->postJson("/api/orders/{$order->id}/returns/preview", $this->body($order, $product, $quantity));
    }

    private function snapshot(): array
    {
        $rows = fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        return [
            'customer_returns' => $rows('customer_returns'), 'customer_return_items' => $rows('customer_return_items'),
            'payments' => $rows('payments'), 'ledger' => $rows('ledger_entries'),
            'inventory' => $rows('inventory'), 'inventory_transactions' => $rows('inventory_transactions'),
            'products' => $rows('products'), 'orders' => $rows('orders'),
        ];
    }

    // ─── What the preview answers ───────────────────────────────────────────

    public function test_the_preview_shows_what_the_return_then_writes(): void
    {
        $older = $this->sell([['product_id' => $this->nails->id, 'quantity' => 6]]);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);

        $this->preview($order, $this->hammer, 1)->assertOk()
            ->assertJsonPath('data.total_value', '50.00')
            ->assertJsonPath('data.lines.0.order_item_id', $this->line($order, $this->hammer)->id)
            ->assertJsonPath('data.lines.0.quantity', 1)
            ->assertJsonPath('data.lines.0.value', '50.00')
            ->assertJsonPath('data.offsets.0.order_id', $older->id)
            ->assertJsonPath('data.offsets.0.invoice_number', $older->invoice_number)
            ->assertJsonPath('data.offsets.0.amount', '30.00')
            ->assertJsonPath('data.offset_amount', '30.00')
            ->assertJsonPath('data.leftover', '20.00')
            ->assertJsonPath('data.settlement_required', true)
            ->assertJsonPath('data.settlements', ['cash', 'credit'])
            ->assertJsonPath('data.cash_allowed', true);

        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/returns", $this->body($order, $this->hammer, 1, ['settlement' => 'credit']))
            ->assertStatus(201)
            ->assertJsonPath('data.total_value', '50.00')
            ->assertJsonPath('data.offset_amount', '30.00')
            ->assertJsonPath('data.credit_amount', '20.00');
    }

    public function test_the_preview_writes_nothing(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);
        $before = $this->snapshot();

        $this->preview($order, $this->hammer, 1)->assertOk();

        $this->assertEquals($before, $this->snapshot());
        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/returns", $this->body($order, $this->hammer, 1, ['settlement' => 'credit']))
            ->assertJsonPath('data.return_number', 'R'.now(LocalDateRange::businessTimezone())->year.'-001');
    }

    public function test_a_return_that_only_pays_invoices_needs_no_settlement(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);

        $this->preview($order, $this->hammer, 1)->assertOk()
            ->assertJsonPath('data.offset_amount', '50.00')
            ->assertJsonPath('data.leftover', '0.00')
            ->assertJsonPath('data.settlement_required', false);
    }

    public function test_the_preview_counts_earlier_returns_of_the_line(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 3]], ['discount' => 50, 'discount_type' => 'amount']);
        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/returns", $this->body($order, $this->hammer, 1))->assertStatus(201);

        $this->preview($order, $this->hammer, 1)->assertOk()->assertJsonPath('data.total_value', '33.34');
    }

    public function test_a_walk_in_preview_offers_cash_only_and_pays_only_its_own_invoice(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
        $this->sell([['product_id' => $this->nails->id, 'quantity' => 6]], [], $walkIn);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]], [], $walkIn);
        $this->pay($order, 60);

        $this->preview($order, $this->hammer, 1)->assertOk()
            ->assertJsonCount(1, 'data.offsets')
            ->assertJsonPath('data.offsets.0.order_id', $order->id)
            ->assertJsonPath('data.offsets.0.amount', '40.00')
            ->assertJsonPath('data.leftover', '10.00')
            ->assertJsonPath('data.settlements', ['cash']);
    }

    public function test_staff_see_cash_is_not_allowed_while_the_switch_is_off(): void
    {
        DB::table('tenants')->where('id', $this->tenant->id)->update(['staff_cash_refunds_enabled' => false]);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);

        $this->preview($order, $this->hammer, 1, $this->staff)->assertOk()->assertJsonPath('data.cash_allowed', false);
        $this->preview($order, $this->hammer, 1, $this->manager)->assertOk()->assertJsonPath('data.cash_allowed', true);
    }

    // ─── Same refusals as the return ────────────────────────────────────────

    public function test_the_preview_refuses_what_the_return_refuses(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);

        $this->preview($order, $this->hammer, 3)->assertStatus(422)->assertJsonValidationErrors('items');

        $otherStore   = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $otherManager = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $otherStore->id, 'role' => 'store_manager']);
        $this->preview($order, $this->hammer, 1, $otherManager)->assertStatus(403);

        $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->preview($order, $this->hammer, 1, $outsider)->assertStatus(404);

        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/cancel")->assertOk();
        $this->preview($order, $this->hammer, 1)->assertStatus(422)
            ->assertJsonPath('errors.order.0', __('messages.return_order_cancelled'));
    }
}
