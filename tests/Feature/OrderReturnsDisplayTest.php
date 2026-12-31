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
use Tests\TestCase;

class OrderReturnsDisplayTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected User $admin;
    protected Customer $customer;
    protected Product $hammer;
    protected Product $nails;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $shelf          = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'price_tier' => 'default']);
        $this->hammer   = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 50, 'cost_price' => 20, 'unit' => 'piece']);
        $this->nails    = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 5, 'cost_price' => 2, 'unit' => 'piece']);

        foreach ([$this->hammer, $this->nails] as $product) {
            Inventory::factory()->create([
                'tenant_id' => $this->tenant->id, 'warehouse_id' => $shelf->id, 'product_id' => $product->id, 'quantity' => 500,
            ]);
        }
    }

    private function sell(): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items'       => [['product_id' => $this->hammer->id, 'quantity' => 3], ['product_id' => $this->nails->id, 'quantity' => 10]],
        ])->assertStatus(201)->json('id');

        return Order::with('items')->findOrFail($id);
    }

    private function giveBack(Order $order, int $hammers): int
    {
        $lineId = $order->items->firstWhere('product_id', $this->hammer->id)->id;

        return $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/returns", [
            'items' => [['order_item_id' => $lineId, 'quantity' => $hammers]], 'settlement' => 'credit',
        ])->assertStatus(201)->json('data.id');
    }

    private function show(Order $order)
    {
        return $this->actingAs($this->admin)->getJson("/api/orders/{$order->id}")->assertOk();
    }

    private function itemOf($response, Product $product): array
    {
        return collect($response->json('items'))->firstWhere('product_name', $product->name);
    }

    public function test_an_invoice_without_returns_says_so(): void
    {
        $order = $this->sell();

        $response = $this->show($order)
            ->assertJsonPath('has_active_return', false)
            ->assertJsonPath('date_editable', true)
            ->assertJsonPath('returns', []);

        $this->assertSame(0, $this->itemOf($response, $this->hammer)['returned_quantity']);
    }

    public function test_the_invoice_lists_its_returns_and_what_each_line_returned(): void
    {
        $order    = $this->sell();
        $returnId = $this->giveBack($order, 2);

        $response = $this->show($order)
            ->assertJsonPath('has_active_return', true)
            ->assertJsonPath('date_editable', false)
            ->assertJsonCount(1, 'returns')
            ->assertJsonPath('returns.0.id', $returnId)
            ->assertJsonPath('returns.0.return_number', 'R'.now(LocalDateRange::businessTimezone())->year.'-001')
            ->assertJsonPath('returns.0.status', 'posted')
            ->assertJsonPath('returns.0.total_value', '100.00')
            ->assertJsonPath('returns.0.offset_amount', '100.00')
            ->assertJsonPath('returns.0.creator.name', $this->admin->name)
            ->assertJsonPath('returns.0.items.0.product_name', $this->hammer->name)
            ->assertJsonPath('returns.0.items.0.quantity', 2);

        $this->assertSame(2, $this->itemOf($response, $this->hammer)['returned_quantity']);
        $this->assertSame(0, $this->itemOf($response, $this->nails)['returned_quantity']);
    }

    public function test_a_reversed_return_is_listed_but_no_longer_counts(): void
    {
        $order    = $this->sell();
        $returnId = $this->giveBack($order, 2);
        DB::table('customer_returns')->where('id', $returnId)->update(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by' => $this->admin->id]);

        $response = $this->show($order)
            ->assertJsonPath('has_active_return', false)
            ->assertJsonPath('date_editable', true)
            ->assertJsonPath('returns.0.status', 'reversed');

        $this->assertSame(0, $this->itemOf($response, $this->hammer)['returned_quantity']);
    }

    public function test_saving_an_edit_answers_with_the_same_invoice_as_opening_it(): void
    {
        $order    = $this->sell();
        $returnId = $this->giveBack($order, 2);

        $saved = $this->actingAs($this->admin)
            ->patchJson("/api/orders/{$order->id}", ['notes' => 'Call before delivery'])
            ->assertOk()
            ->assertJsonPath('notes', 'Call before delivery')
            ->assertJsonCount(1, 'returns')
            ->assertJsonPath('returns.0.id', $returnId);

        $this->assertSame(2, $this->itemOf($saved, $this->hammer)['returned_quantity']);
        $this->assertSame($this->show($order)->json(), $saved->json());
    }

    public function test_the_orders_list_shows_the_freeze_but_not_the_returns(): void
    {
        $returned = $this->sell();
        $this->giveBack($returned, 1);
        $plain = $this->sell();

        $rows = collect($this->actingAs($this->admin)->getJson('/api/orders')->assertOk()->json('data'))->keyBy('id');

        $this->assertTrue($rows[$returned->id]['has_active_return']);
        $this->assertFalse($rows[$returned->id]['date_editable']);
        $this->assertFalse($rows[$plain->id]['has_active_return']);
        $this->assertArrayNotHasKey('returns', $rows[$returned->id]);
    }

    public function test_the_orders_list_runs_the_same_queries_however_many_invoices_have_returns(): void
    {
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->getJson('/api/orders')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->giveBack($this->sell(), 1);
        $withOne = $count();

        foreach (range(1, 3) as $i) {
            $this->giveBack($this->sell(), 1);
        }

        $this->assertSame($withOne, $count());
    }
}
