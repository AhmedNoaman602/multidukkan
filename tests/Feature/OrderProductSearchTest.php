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

class OrderProductSearchTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $storeA;
    protected Store $storeB;
    protected User $admin;
    protected User $staffA;
    protected Customer $karim;
    protected Customer $samir;
    protected Product $hammer;
    protected Product $saw;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->storeA = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->storeB = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin  = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->staffA = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->storeA->id, 'role' => 'store_staff']);
        $this->karim  = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Karim', 'price_tier' => 'default']);
        $this->samir  = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Samir', 'price_tier' => 'default']);
        $this->hammer = Product::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Hammer', 'price' => 50, 'cost_price' => 20, 'unit' => 'piece']);
        $this->saw    = Product::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Saw', 'price' => 80, 'cost_price' => 30, 'unit' => 'piece']);

        foreach ([$this->storeA, $this->storeB] as $store) {
            $shelf = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $store->id]);
            foreach ([$this->hammer, $this->saw] as $product) {
                Inventory::factory()->create([
                    'tenant_id' => $this->tenant->id, 'warehouse_id' => $shelf->id, 'product_id' => $product->id, 'quantity' => 500,
                ]);
            }
        }
    }

    private function sell(array $products, ?Customer $customer = null, ?Store $store = null): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => ($store ?? $this->storeA)->id,
            'customer_id' => ($customer ?? $this->karim)->id,
            'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items'       => collect($products)->map(fn ($p) => ['product_id' => $p->id, 'quantity' => 2])->all(),
        ])->assertStatus(201)->json('id');

        return Order::findOrFail($id);
    }

    private function search(array $query, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->getJson('/api/orders?'.http_build_query($query));
    }

    private function ids($response): array
    {
        return collect($response->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    }

    public function test_product_filter_returns_only_invoices_containing_that_product(): void
    {
        $hammerSale = $this->sell([$this->hammer]);
        $mixedSale  = $this->sell([$this->saw, $this->hammer]);
        $this->sell([$this->saw]);

        $this->assertSame([$hammerSale->id, $mixedSale->id], $this->ids($this->search(['product_id' => $this->hammer->id])));
    }

    public function test_product_filter_combines_with_customer_search(): void
    {
        $karimSale = $this->sell([$this->hammer], $this->karim);
        $this->sell([$this->hammer], $this->samir);
        $this->sell([$this->saw], $this->karim);

        $this->assertSame([$karimSale->id], $this->ids($this->search(['product_id' => $this->hammer->id, 'search' => 'Karim'])));
    }

    public function test_product_filter_combines_with_a_date_range(): void
    {
        $old    = $this->sell([$this->hammer]);
        $recent = $this->sell([$this->hammer]);
        $old->forceFill(['order_date' => '2026-01-10'])->saveQuietly();
        $recent->forceFill(['order_date' => '2026-03-15'])->saveQuietly();

        $this->assertSame([$recent->id], $this->ids($this->search([
            'product_id' => $this->hammer->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31',
        ])));
    }

    public function test_items_carry_their_product_id(): void
    {
        $this->sell([$this->saw, $this->hammer]);

        $items = $this->search(['product_id' => $this->hammer->id])->assertOk()->json('data.0.items');

        $this->assertEqualsCanonicalizing([$this->saw->id, $this->hammer->id], array_column($items, 'product_id'));
    }

    public function test_cancelled_invoices_are_not_listed(): void
    {
        $order = $this->sell([$this->hammer]);
        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/cancel")->assertOk();
        $this->assertSoftDeleted('orders', ['id' => $order->id]);

        $this->assertSame([], $this->ids($this->search(['product_id' => $this->hammer->id])));
    }

    public function test_staff_only_see_their_own_stores_invoices(): void
    {
        $inA = $this->sell([$this->hammer], null, $this->storeA);
        $this->sell([$this->hammer], null, $this->storeB);

        $this->assertSame([$inA->id], $this->ids($this->search(['product_id' => $this->hammer->id], $this->staffA)));
    }

    public function test_product_from_another_tenant_is_rejected(): void
    {
        $this->sell([$this->hammer]);
        $foreignProduct = Product::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);

        $this->search(['product_id' => $foreignProduct->id])->assertStatus(422);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_another_tenant_cannot_search_by_this_tenants_product(): void
    {
        $this->sell([$this->hammer]);
        $otherTenant = Tenant::factory()->create();
        $outsider    = User::factory()->create(['tenant_id' => $otherTenant->id, 'store_id' => null, 'role' => 'tenant_admin']);

        $this->search(['product_id' => $this->hammer->id], $outsider)->assertStatus(422);
        $this->assertSame([], $this->ids($this->search(['search' => 'Karim'], $outsider)));
    }

    public function test_query_count_does_not_grow_with_the_number_of_invoices(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->search(['product_id' => $this->hammer->id])->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->sell([$this->hammer]);
        $withOne = $count();

        foreach (range(1, 5) as $i) {
            $this->sell([$this->hammer, $this->saw], $i % 2 ? $this->karim : $this->samir);
        }

        $this->assertSame($withOne, $count());
    }
}
