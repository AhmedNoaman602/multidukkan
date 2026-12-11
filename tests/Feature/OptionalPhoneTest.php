<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OptionalPhoneTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->admin  = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => null,
            'role'      => 'tenant_admin',
        ]);
    }

    // ── Customers ────────────────────────────────────────────────

    public function test_a_customer_can_be_created_without_a_phone(): void
    {
        $this->actingAs($this->admin)->postJson('/api/customers', ['name' => 'Hassan'])
            ->assertStatus(201)
            ->assertJsonPath('data.phone', null);

        $this->assertDatabaseHas('customers', ['tenant_id' => $this->tenant->id, 'name' => 'Hassan', 'phone' => null]);
    }

    public function test_an_empty_customer_phone_is_saved_as_null(): void
    {
        $this->actingAs($this->admin)->postJson('/api/customers', ['name' => 'Hassan', 'phone' => ''])
            ->assertStatus(201);

        $this->assertDatabaseHas('customers', ['tenant_id' => $this->tenant->id, 'name' => 'Hassan', 'phone' => null]);
    }

    public function test_a_customer_phone_can_be_cleared(): void
    {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'phone' => '01001234567']);

        $this->actingAs($this->admin)->putJson("/api/customers/{$customer->id}", ['phone' => ''])
            ->assertOk()
            ->assertJsonPath('data.phone', null);

        $this->assertNull($customer->fresh()->phone);
    }

    public function test_leaving_the_customer_phone_out_of_an_update_keeps_it(): void
    {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'phone' => '01001234567']);

        $this->actingAs($this->admin)->putJson("/api/customers/{$customer->id}", ['name' => 'New name'])
            ->assertOk();

        $this->assertSame('01001234567', $customer->fresh()->phone);
    }

    public function test_a_badly_formatted_customer_phone_is_still_rejected(): void
    {
        $this->actingAs($this->admin)->postJson('/api/customers', ['name' => 'Hassan', 'phone' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertDatabaseMissing('customers', ['tenant_id' => $this->tenant->id, 'name' => 'Hassan']);
    }

    // ── Suppliers ────────────────────────────────────────────────

    public function test_a_supplier_can_be_created_without_a_phone(): void
    {
        $this->actingAs($this->admin)->postJson('/api/suppliers', ['name' => 'Cairo Tools'])
            ->assertStatus(201)
            ->assertJsonPath('data.phone', null);

        $this->assertDatabaseHas('suppliers', ['tenant_id' => $this->tenant->id, 'name' => 'Cairo Tools', 'phone' => null]);
    }

    public function test_a_supplier_phone_can_be_cleared(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id, 'phone' => '01001234567']);

        $this->actingAs($this->admin)->putJson("/api/suppliers/{$supplier->id}", ['name' => $supplier->name, 'phone' => ''])
            ->assertOk()
            ->assertJsonPath('data.phone', null);

        $this->assertNull($supplier->fresh()->phone);
    }

    public function test_a_badly_formatted_supplier_phone_is_still_rejected(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id, 'phone' => '01001234567']);

        $this->actingAs($this->admin)->putJson("/api/suppliers/{$supplier->id}", ['name' => $supplier->name, 'phone' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertSame('01001234567', $supplier->fresh()->phone);
    }
}
