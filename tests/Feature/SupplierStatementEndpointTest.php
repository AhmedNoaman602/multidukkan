<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SupplierStatementEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Supplier $supplier;
    protected Product $product;
    protected User $admin;
    protected Warehouse $shelf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-05 12:00', 'Africa/Cairo'));

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'cost_price' => 100]);
        $this->admin    = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => null,
            'role'      => 'tenant_admin',
        ]);
        $this->shelf = Warehouse::factory()->shelf()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
        ]);
        Inventory::factory()->create([
            'tenant_id'    => $this->tenant->id,
            'warehouse_id' => $this->shelf->id,
            'product_id'   => $this->product->id,
            'quantity'     => 0,
        ]);
    }

    private function statementUrl(Supplier $supplier, array $query = []): string
    {
        return "/api/suppliers/{$supplier->id}/statement".($query ? '?'.http_build_query($query) : '');
    }

    private function buyAndPay(): PurchaseOrder
    {
        $id = $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'order_date'  => '2026-12-03',
            'items'       => [[
                'product_id'   => $this->product->id,
                'quantity'     => 5,
                'warehouse_id' => $this->shelf->id,
                'unit_price'   => 100,
            ]],
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id'       => $this->supplier->id,
            'purchase_order_id' => $id,
            'amount'            => 200,
            'method'            => 'cash',
        ])->assertCreated();

        return PurchaseOrder::findOrFail($id);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
            'role'      => $role,
        ]);
    }

    public function test_it_returns_the_statement_with_money_as_strings(): void
    {
        $po = $this->buyAndPay();
        $this->supplier->update(['code' => 'S-007', 'phone' => '01001234567']);

        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($this->supplier, ['from' => '2026-12-01', 'to' => '2026-12-31']))
            ->assertOk()
            ->assertJsonPath('data.supplier.id', $this->supplier->id)
            ->assertJsonPath('data.supplier.name', $this->supplier->name)
            ->assertJsonPath('data.supplier.code', 'S-007')
            ->assertJsonPath('data.supplier.phone', '01001234567')
            ->assertJsonPath('data.from', '2026-12-01')
            ->assertJsonPath('data.to', '2026-12-31')
            ->assertJsonPath('data.opening', '0.00')
            ->assertJsonCount(2, 'data.rows')
            ->assertJsonPath('data.rows.0', [
                'date' => '2026-12-03', 'kind' => 'purchase', 'document' => $po->invoice_number, 'method' => null,
                'debit' => '500.00', 'credit' => '0.00', 'balance' => '500.00', 'amount' => null, 'edited' => false,
            ])
            ->assertJsonPath('data.rows.1.kind', 'payment')
            ->assertJsonPath('data.rows.1.method', 'cash')
            ->assertJsonPath('data.rows.1.credit', '200.00')
            ->assertJsonPath('data.totals', ['debit' => '500.00', 'credit' => '200.00'])
            ->assertJsonPath('data.summary', [
                'opening' => '0.00', 'opening_credit' => '0.00', 'purchases' => '500.00', 'cancelled' => '0.00', 'returns' => '0.00', 'paid' => '200.00', 'received' => '0.00',
            ])
            ->assertJsonPath('data.closing', '300.00');
    }

    public function test_without_dates_it_covers_the_current_year_up_to_today(): void
    {
        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($this->supplier))
            ->assertOk()
            ->assertJsonPath('data.from', '2026-01-01')
            ->assertJsonPath('data.to', '2026-12-05');
    }

    public function test_it_refuses_bad_dates(): void
    {
        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($this->supplier, ['from' => '05/12/2026']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('from');

        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($this->supplier, ['from' => '2026-12-05', 'to' => '2026-12-01']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');
    }

    public function test_another_tenants_supplier_is_not_found(): void
    {
        $otherTenant   = Tenant::factory()->create();
        $otherSupplier = Supplier::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->actingAs($this->admin)
            ->getJson($this->statementUrl($otherSupplier))
            ->assertNotFound();
    }

    public function test_a_store_manager_cannot_view_a_supplier_statement(): void
    {
        $this->actingAs($this->user('store_manager'))
            ->getJson($this->statementUrl($this->supplier))
            ->assertForbidden();
    }

    public function test_store_staff_cannot_view_a_statement_even_with_bad_dates(): void
    {
        $staff = $this->user('store_staff');

        $this->actingAs($staff)
            ->getJson($this->statementUrl($this->supplier))
            ->assertForbidden();

        $this->actingAs($staff)
            ->getJson($this->statementUrl($this->supplier, ['from' => 'not-a-date']))
            ->assertForbidden();
    }

    public function test_a_guest_gets_401(): void
    {
        $this->getJson($this->statementUrl($this->supplier))->assertUnauthorized();
    }
}
