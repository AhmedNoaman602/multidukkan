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

class CustomerReturnListTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $storeA;
    protected Store $storeB;
    protected User $admin;
    protected User $managerA;
    protected User $staffB;
    protected Customer $customer;
    protected Product $hammer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->storeA   = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->storeB   = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->managerA = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->storeA->id, 'role' => 'store_manager']);
        $this->staffB   = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->storeB->id, 'role' => 'store_staff']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Karim', 'price_tier' => 'default']);
        $this->hammer   = Product::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Hammer', 'price' => 50, 'cost_price' => 20, 'unit' => 'piece']);

        foreach ([$this->storeA, $this->storeB] as $store) {
            $shelf = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $store->id]);
            Inventory::factory()->create([
                'tenant_id' => $this->tenant->id, 'warehouse_id' => $shelf->id, 'product_id' => $this->hammer->id, 'quantity' => 500,
            ]);
        }
    }

    private function today(): string
    {
        return LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();
    }

    private function sell(Store $store, int $quantity = 2, bool $paid = false): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => $this->today(),
            'items'       => [['product_id' => $this->hammer->id, 'quantity' => $quantity]],
        ] + ($paid ? ['pay_immediately' => true, 'payment_method' => 'cash'] : []))->assertStatus(201)->json('id');

        return Order::with('items')->findOrFail($id);
    }

    private function giveBack(Order $order, int $quantity = 1, string $settlement = 'credit'): int
    {
        return $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/returns", [
            'items' => [['order_item_id' => $order->items->first()->id, 'quantity' => $quantity]], 'settlement' => $settlement,
        ])->assertStatus(201)->json('data.id');
    }

    private function list(User $as, array $query = [])
    {
        return $this->actingAs($as)->getJson('/api/returns?'.http_build_query($query))->assertOk();
    }

    private function returnsListed($response): array
    {
        return collect($response->json('data'))->pluck('id')->all();
    }

    public function test_each_return_is_its_own_row_newest_first_with_its_invoice(): void
    {
        $older  = $this->sell($this->storeA, 3);
        $first  = $this->giveBack($older);
        $second = $this->giveBack($older, 1, 'credit');
        $newer  = $this->sell($this->storeA);
        $third  = $this->giveBack($newer);
        $year   = now(LocalDateRange::businessTimezone())->year;

        $this->list($this->admin)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $third)
            ->assertJsonPath('data.1.id', $second)
            ->assertJsonPath('data.2.id', $first)
            ->assertJsonPath('data.2.return_number', "R{$year}-001")
            ->assertJsonPath('data.2.return_date', $this->today())
            ->assertJsonPath('data.2.order.id', $older->id)
            ->assertJsonPath('data.2.order.invoice_number', $older->invoice_number)
            ->assertJsonPath('data.2.customer.name', 'Karim')
            ->assertJsonPath('data.2.creator.name', $this->admin->name)
            ->assertJsonPath('data.2.items.0.product_name', 'Hammer')
            ->assertJsonPath('data.2.items.0.quantity', 1)
            ->assertJsonPath('data.2.total_value', '50.00')
            ->assertJsonPath('data.2.offset_amount', '50.00')
            ->assertJsonPath('data.0.order.id', $newer->id);
    }

    public function test_a_reversed_return_is_still_listed_and_says_so(): void
    {
        $order    = $this->sell($this->storeA, 2, paid: true);
        $kept     = $this->giveBack($order, 1, 'cash');
        $reversed = $this->giveBack($order, 1, 'credit');
        DB::table('customer_returns')->where('id', $reversed)->update(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by' => $this->admin->id]);

        $this->list($this->admin)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $reversed)
            ->assertJsonPath('data.0.status', 'reversed')
            ->assertJsonPath('data.1.id', $kept)
            ->assertJsonPath('data.1.status', 'posted');
    }

    public function test_managers_and_staff_see_only_their_own_store(): void
    {
        $inA = $this->giveBack($this->sell($this->storeA));
        $inB = $this->giveBack($this->sell($this->storeB));

        $this->assertSame([$inA], $this->returnsListed($this->list($this->managerA)));
        $this->assertSame([$inB], $this->returnsListed($this->list($this->staffB)));
        $this->assertSame([$inB], $this->returnsListed($this->list($this->staffB, ['store_id' => $this->storeA->id])));
        $this->assertSame([$inA], $this->returnsListed($this->list($this->admin, ['store_id' => $this->storeA->id])));
        $this->assertCount(2, $this->list($this->admin)->json('data'));
    }

    public function test_another_shops_returns_are_never_listed(): void
    {
        $this->giveBack($this->sell($this->storeA));
        $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'store_id' => null, 'role' => 'tenant_admin']);

        $this->list($outsider)->assertJsonPath('meta.total', 0);
    }

    public function test_search_finds_a_return_by_its_number_invoice_or_customer(): void
    {
        $order    = $this->sell($this->storeA);
        $returnId = $this->giveBack($order);
        $other    = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Somebody Else']);
        $year     = now(LocalDateRange::businessTimezone())->year;

        foreach (["R{$year}-001", $order->invoice_number, 'Kar'] as $search) {
            $this->assertSame([$returnId], $this->returnsListed($this->list($this->admin, ['search' => $search])), $search);
        }

        $this->list($this->admin, ['search' => $other->name])->assertJsonPath('meta.total', 0);
    }

    public function test_search_finds_a_return_by_the_name_of_a_product_it_returned(): void
    {
        $saw   = Product::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Saw', 'price' => 80, 'cost_price' => 30, 'unit' => 'piece']);
        $shelf = Warehouse::where('store_id', $this->storeA->id)->firstOrFail();
        Inventory::factory()->create(['tenant_id' => $this->tenant->id, 'warehouse_id' => $shelf->id, 'product_id' => $saw->id, 'quantity' => 50]);

        $orderId = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->storeA->id,
            'customer_id' => $this->customer->id,
            'order_date'  => $this->today(),
            'items'       => [['product_id' => $this->hammer->id, 'quantity' => 1], ['product_id' => $saw->id, 'quantity' => 1]],
        ])->assertStatus(201)->json('id');
        $sawLine = Order::with('items')->findOrFail($orderId)->items->firstWhere('product_id', $saw->id);

        $sawReturnId = $this->actingAs($this->admin)->postJson("/api/orders/{$orderId}/returns", [
            'items' => [['order_item_id' => $sawLine->id, 'quantity' => 1]], 'settlement' => 'credit',
        ])->assertStatus(201)->json('data.id');
        $hammerReturnId = $this->giveBack($this->sell($this->storeA));

        $this->assertSame([$sawReturnId], $this->returnsListed($this->list($this->admin, ['search' => 'Sa'])));
        $this->assertSame([$hammerReturnId], $this->returnsListed($this->list($this->admin, ['search' => 'Hamm'])));
    }

    public function test_the_date_filter_uses_the_return_date(): void
    {
        $returnId  = $this->giveBack($this->sell($this->storeA));
        $yesterday = LocalDateRange::today(LocalDateRange::businessTimezone())->subDay()->toDateString();

        $this->assertSame([$returnId], $this->returnsListed($this->list($this->admin, ['date_exact' => $this->today()])));
        $this->list($this->admin, ['date_exact' => $yesterday])->assertJsonPath('meta.total', 0);
    }

    public function test_the_years_with_returns_come_with_the_list_for_the_year_and_month_filters(): void
    {
        $this->giveBack($this->sell($this->storeA));
        DB::table('customer_returns')->insertUsing(
            ['tenant_id', 'store_id', 'customer_id', 'order_id', 'return_number', 'return_date', 'total_value', 'offset_amount', 'cash_amount', 'credit_amount', 'status', 'created_by', 'created_at', 'updated_at'],
            DB::table('customer_returns')->selectRaw("tenant_id, store_id, customer_id, order_id, 'R2024-001', '2024-03-05', total_value, offset_amount, cash_amount, credit_amount, status, created_by, created_at, updated_at")
        );
        $year = (int) now(LocalDateRange::businessTimezone())->year;

        $this->list($this->admin)->assertJsonPath('years', [$year, 2024]);
        $this->list($this->admin, ['year' => 2024])->assertJsonPath('meta.total', 1)->assertJsonPath('years', [$year, 2024]);
        $this->list($this->staffB)->assertJsonPath('years', []);
    }

    public function test_totals_add_up_active_returns_by_how_they_were_settled(): void
    {
        $unpaid = $this->sell($this->storeA, 1);
        $this->giveBack($unpaid);
        $paid = $this->sell($this->storeA, 2, paid: true);
        $this->giveBack($paid, 1, 'cash');
        $reversed = $this->giveBack($paid, 1, 'credit');
        DB::table('customer_returns')->where('id', $reversed)->update(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by' => $this->admin->id]);

        $this->list($this->admin)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('totals.count', 2)
            ->assertJsonPath('totals.total_value', '100.00')
            ->assertJsonPath('totals.offset_amount', '50.00')
            ->assertJsonPath('totals.cash_amount', '50.00')
            ->assertJsonPath('totals.credit_amount', '0.00');
    }

    public function test_filters_are_validated(): void
    {
        $this->actingAs($this->admin)->getJson('/api/returns?date_exact=yesterday')->assertStatus(422)->assertJsonValidationErrors('date_exact');
        $this->actingAs($this->admin)->getJson('/api/returns?store_id=abc')->assertStatus(422)->assertJsonValidationErrors('store_id');
    }

    public function test_the_list_runs_the_same_queries_for_one_return_or_five(): void
    {
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->list($this->admin);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->giveBack($this->sell($this->storeA));
        $one = $count();

        foreach (range(1, 4) as $i) {
            $this->giveBack($this->sell($i % 2 ? $this->storeA : $this->storeB));
        }

        $this->assertSame($one, $count());
    }
}
