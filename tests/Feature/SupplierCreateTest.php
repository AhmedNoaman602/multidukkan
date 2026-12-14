<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierCreateTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->admin  = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
    }

    public function test_every_field_of_a_new_supplier_is_saved(): void
    {
        $this->actingAs($this->admin)->postJson('/api/suppliers', [
            'code'    => 'NT-1',
            'name'    => 'Nile Tools',
            'phone'   => '01222222222',
            'email'   => 'nile@example.test',
            'address' => '15 Port Said St',
            'area'    => 'Ataba',
            'notes'   => 'Delivers on Mondays',
        ])->assertStatus(201);

        $this->assertDatabaseHas('suppliers', [
            'tenant_id' => $this->tenant->id,
            'code'      => 'NT-1',
            'name'      => 'Nile Tools',
            'phone'     => '01222222222',
            'email'     => 'nile@example.test',
            'address'   => '15 Port Said St',
            'area'      => 'Ataba',
            'notes'     => 'Delivers on Mondays',
        ]);
    }

    public function test_a_field_the_form_rules_do_not_know_is_not_saved(): void
    {
        $this->actingAs($this->admin)->postJson('/api/suppliers', [
            'name'      => 'Nile Tools',
            'tenant_id' => Tenant::factory()->create()->id,
        ])->assertStatus(201);

        $this->assertSame($this->tenant->id, Supplier::where('name', 'Nile Tools')->value('tenant_id'));
    }
}
