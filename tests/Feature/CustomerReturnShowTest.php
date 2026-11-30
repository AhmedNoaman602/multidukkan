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
use Tests\TestCase;

/** One return: its own page and its own printout. */
class CustomerReturnShowTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $storeA;
    protected Store $storeB;
    protected User $admin;
    protected User $managerA;
    protected User $staffA;
    protected User $staffB;
    protected Customer $customer;
    protected Product $hammer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->storeA   = Store::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
        $this->storeB   = Store::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Branch']);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->managerA = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->storeA->id, 'role' => 'store_manager']);
        $this->staffA   = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->storeA->id, 'role' => 'store_staff']);
        $this->staffB   = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->storeB->id, 'role' => 'store_staff']);
        $this->customer = Customer::factory()->create([
            'tenant_id' => $this->tenant->id, 'name' => 'Karim', 'phone' => '01000000000', 'price_tier' => 'default',
        ]);
        $this->hammer = Product::factory()->create([
            'tenant_id' => $this->tenant->id, 'name' => 'Hammer', 'price' => 50, 'cost_price' => 20, 'unit' => 'piece',
        ]);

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

    private function sell(int $quantity, ?Customer $customer = null): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->storeA->id,
            'customer_id' => ($customer ?? $this->customer)->id,
            'order_date'  => $this->today(),
            'items'       => [['product_id' => $this->hammer->id, 'quantity' => $quantity]],
        ])->assertStatus(201)->json('id');

        return Order::with('items')->findOrFail($id);
    }

    private function pay(Order $order, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $order->id, 'customer_id' => $order->customer_id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201);
    }

    private function giveBack(Order $order, int $quantity, string $settlement = 'credit'): int
    {
        return $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/returns", [
            'items'      => [['order_item_id' => $order->items->first()->id, 'quantity' => $quantity]],
            'settlement' => $settlement,
        ])->assertStatus(201)->json('data.id');
    }

    public function test_a_return_comes_with_its_invoice_customer_store_and_lines(): void
    {
        $order = $this->sell(3);
        $this->pay($order, 150);
        $id = $this->giveBack($order, 2, 'cash');

        $this->actingAs($this->admin)->getJson("/api/returns/{$id}")
            ->assertOk()
            ->assertJsonPath('data.return_number', 'R'.now(LocalDateRange::businessTimezone())->year.'-001')
            ->assertJsonPath('data.return_date', $this->today())
            ->assertJsonPath('data.order.id', $order->id)
            ->assertJsonPath('data.order.invoice_number', $order->invoice_number)
            ->assertJsonPath('data.order.order_date', $this->today())
            ->assertJsonPath('data.customer.name', 'Karim')
            ->assertJsonPath('data.customer.phone', '01000000000')
            ->assertJsonPath('data.customer.is_walk_in', false)
            ->assertJsonPath('data.store.name', 'Main')
            ->assertJsonPath('data.total_value', '100.00')
            ->assertJsonPath('data.cash_amount', '100.00')
            ->assertJsonPath('data.offsets', [])
            ->assertJsonPath('data.creator.name', $this->admin->name)
            ->assertJsonPath('data.items.0.product_name', 'Hammer')
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.items.0.line_value', '100.00');
    }

    public function test_it_lists_each_invoice_the_value_was_taken_off(): void
    {
        $older = $this->sell(1);                 // 50 owed
        $paid  = $this->sell(3);
        $this->pay($paid, 150);

        $id = $this->giveBack($paid, 2);         // 100: 50 off the older invoice, 50 credit

        $this->actingAs($this->admin)->getJson("/api/returns/{$id}")
            ->assertOk()
            ->assertJsonPath('data.offset_amount', '50.00')
            ->assertJsonPath('data.credit_amount', '50.00')
            ->assertJsonCount(1, 'data.offsets')
            ->assertJsonPath('data.offsets.0.invoice_number', $older->invoice_number)
            ->assertJsonPath('data.offsets.0.amount', '50.00');
    }

    public function test_a_walk_in_return_says_so(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
        $order  = $this->sell(1, $walkIn);
        $this->pay($order, 50);
        $id = $this->giveBack($order, 1, 'cash');

        $this->actingAs($this->admin)->getJson("/api/returns/{$id}")
            ->assertOk()
            ->assertJsonPath('data.customer.is_walk_in', true);
    }

    public function test_the_stores_own_manager_and_staff_can_open_it_but_staff_see_no_cost(): void
    {
        $id = $this->giveBack($this->sell(1), 1);

        $this->actingAs($this->managerA)->getJson("/api/returns/{$id}")->assertOk();
        $this->actingAs($this->staffA)->getJson("/api/returns/{$id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.unit_cost', null);
    }

    public function test_staff_of_another_store_cannot_open_it(): void
    {
        $id = $this->giveBack($this->sell(1), 1);

        $this->actingAs($this->staffB)->getJson("/api/returns/{$id}")->assertForbidden();
    }

    public function test_another_tenant_cannot_open_it(): void
    {
        $id = $this->giveBack($this->sell(1), 1);
        $stranger = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'store_id' => null, 'role' => 'tenant_admin']);

        $this->actingAs($stranger)->getJson("/api/returns/{$id}")->assertNotFound();
    }
}
