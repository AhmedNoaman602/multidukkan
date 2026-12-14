<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Customers and suppliers are found by their area everywhere they are searched.
class AreaSearchTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Customer $customer;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Hassan Ali', 'area' => 'Maadi']);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Nile Hardware', 'area' => 'Maadi']);

        Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Other Customer', 'area' => 'Giza']);
        Supplier::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Other Supplier', 'area' => 'Giza']);
    }

    public function test_the_customers_page_finds_a_customer_by_area(): void
    {
        $this->actingAs($this->admin)->getJson('/api/customers?search=maad')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->customer->id);
    }

    public function test_the_suppliers_page_finds_a_supplier_by_area(): void
    {
        $this->actingAs($this->admin)->getJson('/api/suppliers?search=maad')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->supplier->id);
    }

    public function test_global_search_finds_customers_and_suppliers_by_area_and_shows_it(): void
    {
        $this->actingAs($this->admin)->getJson('/api/search?q=maad')
            ->assertOk()
            ->assertJsonCount(1, 'customers')
            ->assertJsonPath('customers.0.id', $this->customer->id)
            ->assertJsonPath('customers.0.area', 'Maadi')
            ->assertJsonCount(1, 'suppliers')
            ->assertJsonPath('suppliers.0.id', $this->supplier->id)
            ->assertJsonPath('suppliers.0.area', 'Maadi');
    }
}
