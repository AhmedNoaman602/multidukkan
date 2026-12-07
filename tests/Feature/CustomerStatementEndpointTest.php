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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CustomerStatementEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Customer $customer;
    protected Product $product;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-05 12:00', 'Africa/Cairo'));

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 100]);
        $this->admin    = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => null,
            'role'      => 'tenant_admin',
        ]);
        $warehouse = Warehouse::factory()->shelf()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
        ]);
        Inventory::factory()->create([
            'tenant_id'    => $this->tenant->id,
            'warehouse_id' => $warehouse->id,
            'product_id'   => $this->product->id,
            'quantity'     => 100,
        ]);
    }

    private function statementUrl(Customer $customer, array $query = []): string
    {
        return "/api/customers/{$customer->id}/statement".($query ? '?'.http_build_query($query) : '');
    }

    private function sellAndPay(): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => '2026-12-03',
            'items'       => [['product_id' => $this->product->id, 'quantity' => 5]],
        ])->assertCreated()->json('id');

        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id'    => $id,
            'customer_id' => $this->customer->id,
            'amount'      => 200,
            'method'      => 'cash',
        ])->assertCreated();

        return Order::findOrFail($id);
    }

    public function test_it_returns_the_statement_with_money_as_strings(): void
    {
        $order = $this->sellAndPay();
        $this->customer->update(['code' => 'C-007', 'phone' => '01001234567']);

        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($this->customer, ['from' => '2026-12-01', 'to' => '2026-12-31']))
            ->assertOk()
            ->assertJsonPath('data.customer.id', $this->customer->id)
            ->assertJsonPath('data.customer.name', $this->customer->name)
            ->assertJsonPath('data.customer.code', 'C-007')
            ->assertJsonPath('data.customer.phone', '01001234567')
            ->assertJsonPath('data.from', '2026-12-01')
            ->assertJsonPath('data.to', '2026-12-31')
            ->assertJsonPath('data.opening', '0.00')
            ->assertJsonCount(2, 'data.rows')
            ->assertJsonPath('data.rows.0', [
                'date' => '2026-12-03', 'kind' => 'sale', 'document' => $order->invoice_number, 'method' => null,
                'debit' => '500.00', 'credit' => '0.00', 'balance' => '500.00', 'amount' => null,
            ])
            ->assertJsonPath('data.rows.1.kind', 'payment')
            ->assertJsonPath('data.rows.1.method', 'cash')
            ->assertJsonPath('data.rows.1.credit', '200.00')
            ->assertJsonPath('data.totals', ['debit' => '500.00', 'credit' => '200.00'])
            ->assertJsonPath('data.summary.sales', '500.00')
            ->assertJsonPath('data.summary.received', '200.00')
            ->assertJsonPath('data.closing', '300.00');
    }

    public function test_without_dates_it_covers_the_current_year_up_to_today(): void
    {
        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($this->customer))
            ->assertOk()
            ->assertJsonPath('data.from', '2026-01-01')
            ->assertJsonPath('data.to', '2026-12-05');
    }

    public function test_it_refuses_bad_dates(): void
    {
        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($this->customer, ['from' => '05/12/2026']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('from');

        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($this->customer, ['from' => '2026-12-05', 'to' => '2026-12-01']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');
    }

    public function test_the_walk_in_customer_has_no_statement(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);

        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($walkIn))
            ->assertStatus(422)
            ->assertJsonValidationErrors('customer');
    }

    public function test_another_tenants_customer_is_not_found(): void
    {
        $otherTenant   = Tenant::factory()->create();
        $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($otherCustomer))
            ->assertNotFound();
    }

    public function test_a_store_manager_can_view_a_statement(): void
    {
        $manager = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
            'role'      => 'store_manager',
        ]);

        $this->actingAs($manager)
            ->getJson($this->statementUrl($this->customer))
            ->assertOk();
    }

    public function test_store_staff_cannot_view_a_statement_even_with_bad_dates(): void
    {
        $staff = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
            'role'      => 'store_staff',
        ]);

        $this->actingAs($staff)
            ->getJson($this->statementUrl($this->customer))
            ->assertForbidden();

        $this->actingAs($staff)
            ->getJson($this->statementUrl($this->customer, ['from' => 'not-a-date']))
            ->assertForbidden();
    }

    public function test_a_guest_gets_401(): void
    {
        $this->getJson($this->statementUrl($this->customer))->assertUnauthorized();
    }
}
