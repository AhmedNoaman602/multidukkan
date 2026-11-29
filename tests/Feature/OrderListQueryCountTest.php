<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderListQueryCountTest extends TestCase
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
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->hammer   = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 50]);
        $this->nails    = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 5]);

        foreach ([$this->hammer, $this->nails] as $product) {
            Inventory::factory()->create([
                'tenant_id' => $this->tenant->id, 'warehouse_id' => $shelf->id, 'product_id' => $product->id, 'quantity' => 500,
            ]);
        }
    }

    private function sell(): void
    {
        $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items'       => [['product_id' => $this->hammer->id, 'quantity' => 1], ['product_id' => $this->nails->id, 'quantity' => 2]],
        ])->assertStatus(201);
    }

    private function queriesFor(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin)->getJson($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_the_orders_list_runs_the_same_queries_for_one_invoice_or_five(): void
    {
        $this->sell();
        $one = $this->queriesFor('/api/orders');

        foreach (range(1, 4) as $i) {
            $this->sell();
        }

        $this->assertSame($one, $this->queriesFor('/api/orders'));
    }

    public function test_opening_an_invoice_runs_the_same_queries_for_one_line_or_five(): void
    {
        $shelfId = DB::table('warehouses')->where('store_id', $this->store->id)->value('id');
        $invoice = function (int $lines) use ($shelfId) {
            $items = collect(range(1, $lines))->map(function () use ($shelfId) {
                $product = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 10]);
                Inventory::factory()->create([
                    'tenant_id' => $this->tenant->id, 'warehouse_id' => $shelfId, 'product_id' => $product->id, 'quantity' => 50,
                ]);

                return ['product_id' => $product->id, 'quantity' => 1];
            })->all();

            return $this->actingAs($this->admin)->postJson('/api/orders', [
                'store_id'    => $this->store->id,
                'customer_id' => $this->customer->id,
                'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
                'items'       => $items,
            ])->assertStatus(201)->json('id');
        };

        $oneLine   = $invoice(1);
        $fiveLines = $invoice(5);

        $this->assertSame($this->queriesFor("/api/orders/{$oneLine}"), $this->queriesFor("/api/orders/{$fiveLines}"));
    }

    public function test_the_dashboard_runs_the_same_queries_for_one_recent_invoice_or_five(): void
    {
        $this->sell();
        $one = $this->queriesFor('/api/dashboard');

        foreach (range(1, 4) as $i) {
            $this->sell();
        }

        $this->assertSame($one, $this->queriesFor('/api/dashboard'));
    }
}
