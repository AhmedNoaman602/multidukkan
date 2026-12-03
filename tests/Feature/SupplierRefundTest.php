<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierRefund;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SupplierRefundTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Supplier $supplier;
    protected Product $hammer;
    protected User $admin;
    protected Warehouse $shelf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->hammer   = Product::factory()->create(['tenant_id' => $this->tenant->id, 'cost_price' => 100]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->hammer->id, 'quantity' => 10,
        ]);
    }

    private function advance(float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201);
    }

    private function purchase(int $quantity, float $unitPrice = 100): PurchaseOrder
    {
        $id = $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'items'       => [['product_id' => $this->hammer->id, 'quantity' => $quantity, 'warehouse_id' => $this->shelf->id, 'unit_price' => $unitPrice]],
        ])->assertStatus(201)->json('data.id');

        return PurchaseOrder::findOrFail($id);
    }

    private function refund(float $amount, string $method = 'cash', ?User $as = null, ?Supplier $supplier = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->postJson('/api/suppliers/'.($supplier ?? $this->supplier)->id.'/refunds', [
            'amount' => $amount, 'method' => $method, 'notes' => 'counted at the shop',
        ]);
    }

    private function reverse(int $refundId, string $reason = 'Typed 200 instead of 20', ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->postJson("/api/supplier-refunds/{$refundId}/reverse", ['reason' => $reason]);
    }

    private function balance(): float
    {
        return app(LedgerService::class)->getSupplierBalance($this->tenant->id, $this->supplier->id);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => $role]);
    }

    // ── Refund ──

    public function test_a_refund_lowers_our_credit_with_the_supplier(): void
    {
        $this->advance(300);

        $response = $this->refund(200, 'bank_transfer')->assertStatus(201)
            ->assertJsonPath('balance', -100)
            ->assertJsonPath('data.method', 'bank_transfer')
            ->assertJsonPath('data.amount', '200.00');

        $refundId = $response->json('data.id');
        $this->assertDatabaseHas('supplier_refunds', [
            'id' => $refundId, 'supplier_id' => $this->supplier->id, 'amount' => 200, 'method' => 'bank_transfer',
            'notes' => 'counted at the shop', 'reversed_at' => null,
        ]);
        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_REFUND', 'direction' => 'debit', 'amount' => 200, 'entity_type' => 'supplier',
            'entity_id' => $this->supplier->id, 'reference_type' => 'supplier_refund', 'reference_id' => $refundId,
        ]);
        $this->assertEquals(-100, $this->balance());
    }

    public function test_a_refund_above_the_credit_is_refused_and_writes_nothing(): void
    {
        $this->advance(300);

        $this->refund(300.01)->assertStatus(422);

        $this->assertSame(0, SupplierRefund::count());
        $this->assertSame(0, LedgerEntry::where('type', 'SUPPLIER_REFUND')->count());
        $this->assertEquals(-300, $this->balance());
    }

    public function test_a_refund_without_any_credit_is_refused(): void
    {
        $this->purchase(1);

        $this->refund(10)->assertStatus(422);

        $this->assertSame(0, SupplierRefund::count());
        $this->assertEquals(100, $this->balance());
    }

    public function test_a_zero_amount_is_refused(): void
    {
        $this->advance(300);

        $this->refund(0)->assertStatus(422);

        $this->assertSame(0, SupplierRefund::count());
    }

    public function test_credit_left_by_a_supplier_return_can_be_paid_back(): void
    {
        $po = $this->purchase(2);
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'purchase_order_id' => $po->id, 'amount' => 200, 'method' => 'cash',
        ])->assertStatus(201);
        $this->actingAs($this->admin)->postJson("/api/purchase-orders/{$po->id}/returns", [
            'items' => [['purchase_order_item_id' => $po->items()->value('id'), 'quantity' => 1]],
        ])->assertStatus(201);
        $this->assertEquals(-100, $this->balance());

        $this->refund(100)->assertStatus(201)->assertJsonPath('balance', 0);
    }

    public function test_the_next_purchase_uses_only_the_credit_left_after_a_refund(): void
    {
        $this->advance(300);
        $this->refund(200)->assertStatus(201);

        $po = $this->purchase(2);

        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $po->id, 'method' => 'credit', 'amount' => 100]);
        $this->assertEquals(100, $this->balance());
    }

    public function test_an_advance_whose_credit_was_paid_back_cannot_be_reversed(): void
    {
        $this->advance(300);
        $advanceId = SupplierPayment::whereNull('purchase_order_id')->value('id');
        $this->refund(200)->assertStatus(201);

        $this->actingAs($this->admin)->deleteJson("/api/supplier-payments/{$advanceId}")->assertStatus(422);

        $this->assertDatabaseHas('supplier_payments', ['id' => $advanceId]);
        $this->assertEquals(-100, $this->balance());
    }

    public function test_managers_and_staff_cannot_record_a_refund(): void
    {
        $this->advance(300);

        $this->refund(100, 'cash', $this->user('store_manager'))->assertStatus(403);
        $this->refund(100, 'cash', $this->user('store_staff'))->assertStatus(403);

        $this->assertSame(0, SupplierRefund::count());
    }

    public function test_another_tenants_supplier_is_not_found(): void
    {
        $otherTenant   = Tenant::factory()->create();
        $otherSupplier = Supplier::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->refund(100, 'cash', null, $otherSupplier)->assertStatus(404);

        $this->assertSame(0, SupplierRefund::count());
    }

    public function test_a_supplier_refund_does_not_touch_customer_cash_reports(): void
    {
        $this->advance(300);
        $this->refund(200)->assertStatus(201);

        $outflows = app(LedgerService::class)->cashOutflows($this->tenant->id, now()->subDay(), now()->addDay());

        $this->assertEquals(['refunded' => 0, 'credit_paid_out' => 0], $outflows);
    }

    // ── Reversal ──

    public function test_reversing_a_refund_gives_the_credit_back(): void
    {
        $this->advance(300);
        $refundId = $this->refund(200)->json('data.id');

        $this->reverse($refundId)->assertOk()
            ->assertJsonPath('balance', -300)
            ->assertJsonPath('data.reversal_reason', 'Typed 200 instead of 20');

        $this->assertEquals(-300, $this->balance());
        $refund = SupplierRefund::findOrFail($refundId);
        $this->assertNotNull($refund->reversed_at);
        $this->assertSame($this->admin->id, $refund->reversed_by);
    }

    public function test_the_original_and_the_reversal_entries_both_stay(): void
    {
        $this->advance(300);
        $refundId = $this->refund(200)->json('data.id');

        $this->reverse($refundId)->assertOk();

        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_REFUND', 'direction' => 'debit', 'amount' => 200,
            'reference_type' => 'supplier_refund', 'reference_id' => $refundId,
        ]);
        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_REFUND_REVERSAL', 'direction' => 'credit', 'amount' => 200,
            'reference_type' => 'supplier_refund', 'reference_id' => $refundId,
        ]);
    }

    public function test_a_refund_cannot_be_reversed_twice(): void
    {
        $this->advance(300);
        $refundId = $this->refund(200)->json('data.id');
        $this->reverse($refundId)->assertOk();

        $this->reverse($refundId)->assertStatus(422);

        $this->assertSame(1, LedgerEntry::where('type', 'SUPPLIER_REFUND_REVERSAL')->count());
        $this->assertEquals(-300, $this->balance());
    }

    public function test_a_reason_is_required(): void
    {
        $this->advance(300);
        $refundId = $this->refund(200)->json('data.id');

        $this->reverse($refundId, '')->assertStatus(422);

        $this->assertSame(0, LedgerEntry::where('type', 'SUPPLIER_REFUND_REVERSAL')->count());
        $this->assertNull(SupplierRefund::findOrFail($refundId)->reversed_at);
    }

    public function test_a_refund_can_be_reversed_after_the_remaining_credit_was_used(): void
    {
        $this->advance(300);
        $refundId = $this->refund(200)->json('data.id');
        $po = $this->purchase(1);
        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $po->id, 'method' => 'credit', 'amount' => 100]);
        $this->assertEquals(0, $this->balance());

        $this->reverse($refundId)->assertOk()->assertJsonPath('balance', -200);

        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $po->id, 'method' => 'credit', 'amount' => 100]);
        $this->actingAs($this->admin)->getJson("/api/purchase-orders/{$po->id}")->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertEquals(-200, $this->balance());
    }

    public function test_managers_and_staff_cannot_reverse_a_refund(): void
    {
        $this->advance(300);
        $refundId = $this->refund(200)->json('data.id');

        $this->reverse($refundId, 'mistake', $this->user('store_manager'))->assertStatus(403);
        $this->reverse($refundId, 'mistake', $this->user('store_staff'))->assertStatus(403);

        $this->assertNull(SupplierRefund::findOrFail($refundId)->reversed_at);
        $this->assertEquals(-100, $this->balance());
    }

    public function test_another_tenants_refund_cannot_be_reversed(): void
    {
        $this->advance(300);
        $refundId = $this->refund(200)->json('data.id');

        $otherTenant = Tenant::factory()->create();
        $otherAdmin  = User::factory()->create(['tenant_id' => $otherTenant->id, 'store_id' => null, 'role' => 'tenant_admin']);

        $this->reverse($refundId, 'mistake', $otherAdmin)->assertStatus(404);

        $this->assertDatabaseHas('supplier_refunds', ['id' => $refundId, 'reversed_at' => null]);
        $this->assertDatabaseMissing('ledger_entries', ['type' => 'SUPPLIER_REFUND_REVERSAL']);
    }

    public function test_cash_back_from_a_supplier_return_is_not_reversible_here(): void
    {
        $po = $this->purchase(2);
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'purchase_order_id' => $po->id, 'amount' => 200, 'method' => 'cash',
        ])->assertStatus(201);
        $this->actingAs($this->admin)->postJson("/api/purchase-orders/{$po->id}/returns", [
            'items' => [['purchase_order_item_id' => $po->items()->value('id'), 'quantity' => 1]], 'settlement' => 'cash',
        ])->assertStatus(201);

        $this->assertSame(0, SupplierRefund::count());
        $this->assertEquals(0, $this->balance());
    }
}
