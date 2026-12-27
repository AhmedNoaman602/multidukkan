<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierCreditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Supplier $supplier;
    protected Product $product;
    protected User $user;
    protected Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant    = Tenant::factory()->create();
        $this->store     = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier  = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product   = Product::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->user      = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => null,
            'role'      => 'tenant_admin',
        ]);
        $this->warehouse = Warehouse::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
        ]);
        Inventory::factory()->create([
            'tenant_id'    => $this->tenant->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id'   => $this->product->id,
            'quantity'     => 10,
        ]);
    }

    private function purchase(float $total, ?Supplier $supplier = null): int
    {
        return $this->actingAs($this->user)->postJson('/api/purchase-orders', [
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'items'       => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'warehouse_id' => $this->warehouse->id, 'unit_price' => $total],
            ],
        ])->assertStatus(201)->json('data.id');
    }

    private function pay(float $amount, ?int $poId = null, ?Supplier $supplier = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->postJson('/api/supplier-payments', array_filter([
            'supplier_id'       => ($supplier ?? $this->supplier)->id,
            'purchase_order_id' => $poId,
            'amount'            => $amount,
            'method'            => 'cash',
        ], fn ($value) => $value !== null));
    }

    private function balance(?Supplier $supplier = null): float
    {
        return app(LedgerService::class)->getSupplierBalance($this->tenant->id, ($supplier ?? $this->supplier)->id);
    }

    private function creditRow(): SupplierPayment
    {
        return SupplierPayment::where('supplier_id', $this->supplier->id)->whereNull('purchase_order_id')->firstOrFail();
    }

    private function ledgerCount(string $type): int
    {
        return LedgerEntry::where('entity_type', 'supplier')->where('entity_id', $this->supplier->id)->where('type', $type)->count();
    }

    // ── Paying ──

    public function test_paying_more_than_owed_without_a_purchase_keeps_the_rest_as_credit(): void
    {
        $poId = $this->purchase(200);

        $this->pay(300)->assertStatus(201);

        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $poId, 'amount' => 200, 'method' => 'cash']);
        $this->assertDatabaseHas('supplier_payments', ['supplier_id' => $this->supplier->id, 'purchase_order_id' => null, 'amount' => 100, 'method' => 'cash']);
        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_PAYMENT', 'direction' => 'credit', 'amount' => 100,
            'reference_type' => 'supplier_payment', 'reference_id' => $this->creditRow()->id,
        ]);
        $this->assertEquals(-100, $this->balance());
    }

    public function test_paying_with_nothing_owed_keeps_it_all_as_credit(): void
    {
        $this->pay(500)->assertStatus(201);

        $this->assertSame(1, SupplierPayment::where('supplier_id', $this->supplier->id)->count());
        $this->assertEquals(500, $this->creditRow()->amount);
        $this->assertEquals(-500, $this->balance());
    }

    public function test_overpaying_a_chosen_purchase_pays_it_then_the_oldest_others_then_keeps_credit(): void
    {
        $older = $this->purchase(100);
        $newer = $this->purchase(200);
        PurchaseOrder::where('id', $older)->update(['created_at' => now()->subDays(2)]);

        $this->pay(350, $newer)->assertStatus(201);

        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $newer, 'amount' => 200]);
        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $older, 'amount' => 100]);
        $this->assertEquals(50, $this->creditRow()->amount);
        $this->assertEquals(-50, $this->balance());
    }

    public function test_paying_a_fully_paid_purchase_is_refused(): void
    {
        $poId = $this->purchase(100);
        $this->pay(100, $poId)->assertStatus(201);

        $this->pay(10, $poId)->assertStatus(422);

        $this->assertSame(1, SupplierPayment::where('supplier_id', $this->supplier->id)->count());
        $this->assertEquals(0, $this->balance());
    }

    // ── A new purchase uses the credit ──

    public function test_a_new_purchase_uses_the_credit_automatically(): void
    {
        $this->pay(500)->assertStatus(201);

        $poId = $this->purchase(200);

        $creditUse = SupplierPayment::where('purchase_order_id', $poId)->firstOrFail();
        $this->assertSame('credit', $creditUse->method);
        $this->assertEquals(200, $creditUse->amount);
        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_PAYMENT', 'direction' => 'credit', 'amount' => 200,
            'reference_type' => 'supplier_payment', 'reference_id' => $creditUse->id,
        ]);
        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_CREDIT_CONSUMED', 'direction' => 'debit', 'amount' => 200,
            'reference_type' => 'supplier_payment', 'reference_id' => $creditUse->id,
        ]);
        $this->assertEquals(-300, $this->balance());

        $this->actingAs($this->user)->getJson("/api/purchase-orders/{$poId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.amount_remaining', 0);
    }

    public function test_credit_smaller_than_the_purchase_pays_part_of_it(): void
    {
        $this->pay(50)->assertStatus(201);

        $poId = $this->purchase(200);

        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $poId, 'method' => 'credit', 'amount' => 50]);
        $this->assertEquals(150, $this->balance());
        $this->actingAs($this->user)->getJson("/api/purchase-orders/{$poId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'unpaid')
            ->assertJsonPath('data.amount_remaining', 150);
    }

    public function test_a_purchase_without_credit_gets_no_credit_payment(): void
    {
        $poId = $this->purchase(200);

        $this->assertDatabaseMissing('supplier_payments', ['purchase_order_id' => $poId]);
        $this->assertSame(0, $this->ledgerCount('SUPPLIER_CREDIT_CONSUMED'));
        $this->assertEquals(200, $this->balance());
    }

    public function test_credit_is_not_shared_between_suppliers(): void
    {
        $other = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->pay(500)->assertStatus(201);

        $poId = $this->purchase(200, $other);

        $this->assertDatabaseMissing('supplier_payments', ['purchase_order_id' => $poId]);
        $this->assertEquals(200, $this->balance($other));
        $this->assertEquals(-500, $this->balance());
    }

    // ── Undo ──

    public function test_cancelling_a_purchase_paid_by_credit_gives_the_credit_back(): void
    {
        $this->pay(500)->assertStatus(201);
        $poId     = $this->purchase(200);
        $creditId = SupplierPayment::where('purchase_order_id', $poId)->value('id');

        $this->actingAs($this->user)->deleteJson("/api/purchase-orders/{$poId}")->assertOk();

        $this->assertSoftDeleted('purchase_orders', ['id' => $poId]);
        $this->assertSoftDeleted('supplier_payments', ['id' => $creditId]);
        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_PAYMENT_REVERSAL', 'direction' => 'debit', 'amount' => 200, 'reference_id' => $creditId,
        ]);
        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'SUPPLIER_CREDIT_RESTORED', 'direction' => 'credit', 'amount' => 200, 'reference_id' => $creditId,
        ]);
        $this->assertEquals(-500, $this->balance());
    }

    public function test_cancelling_a_purchase_with_a_cash_payment_is_still_refused_and_keeps_its_credit_payment(): void
    {
        $this->pay(50)->assertStatus(201);
        $poId = $this->purchase(200);
        $this->pay(50, $poId)->assertStatus(201);

        $this->actingAs($this->user)->deleteJson("/api/purchase-orders/{$poId}")->assertStatus(422);

        $this->assertDatabaseHas('purchase_orders', ['id' => $poId, 'deleted_at' => null]);
        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $poId, 'method' => 'credit', 'amount' => 50, 'deleted_at' => null]);
        $this->assertSame(0, $this->ledgerCount('SUPPLIER_CREDIT_RESTORED'));
        $this->assertEquals(100, $this->balance());
    }

    public function test_a_credit_payment_on_a_purchase_cannot_be_reversed_by_hand(): void
    {
        $this->pay(500)->assertStatus(201);
        $poId     = $this->purchase(200);
        $creditId = SupplierPayment::where('purchase_order_id', $poId)->value('id');

        $this->actingAs($this->user)->deleteJson("/api/supplier-payments/{$creditId}")->assertStatus(422);

        $this->assertDatabaseHas('supplier_payments', ['id' => $creditId, 'deleted_at' => null]);
        $this->assertSame(0, $this->ledgerCount('SUPPLIER_PAYMENT_REVERSAL'));
        $this->assertEquals(-300, $this->balance());
    }

    public function test_an_unused_advance_payment_can_be_reversed(): void
    {
        $this->pay(300)->assertStatus(201);
        $creditId = $this->creditRow()->id;

        $this->actingAs($this->user)->deleteJson("/api/supplier-payments/{$creditId}")->assertOk();

        $this->assertSoftDeleted('supplier_payments', ['id' => $creditId]);
        $this->assertEquals(0, $this->balance());
    }

    public function test_an_advance_payment_already_used_by_a_purchase_cannot_be_reversed(): void
    {
        $this->pay(300)->assertStatus(201);
        $creditId = $this->creditRow()->id;
        $this->purchase(200);

        $this->actingAs($this->user)->deleteJson("/api/supplier-payments/{$creditId}")->assertStatus(422);

        $this->assertDatabaseHas('supplier_payments', ['id' => $creditId, 'deleted_at' => null]);
        $this->assertSame(0, $this->ledgerCount('SUPPLIER_PAYMENT_REVERSAL'));
        $this->assertEquals(-100, $this->balance());
    }

    public function test_an_unused_advance_payment_can_be_reversed_while_another_purchase_is_unpaid(): void
    {
        $poId = $this->purchase(200);
        $this->pay(200)->assertStatus(201);
        $this->pay(100)->assertStatus(201);
        $this->reverse(SupplierPayment::where('purchase_order_id', $poId)->value('id'))->assertOk();
        $this->assertEquals(100, $this->balance());
        $creditId = $this->creditRow()->id;

        $this->reverse($creditId)->assertOk();

        $this->assertSoftDeleted('supplier_payments', ['id' => $creditId]);
        $this->assertEquals(200, $this->balance());
    }

    public function test_a_used_advance_payment_stays_refused_while_another_purchase_is_unpaid(): void
    {
        $poId = $this->purchase(200);
        $this->pay(200)->assertStatus(201);
        $this->pay(100)->assertStatus(201);
        $creditId = $this->creditRow()->id;
        $this->purchase(80);
        $this->reverse(SupplierPayment::where('purchase_order_id', $poId)->value('id'))->assertOk();

        $this->reverse($creditId)->assertStatus(422);

        $this->assertDatabaseHas('supplier_payments', ['id' => $creditId, 'deleted_at' => null]);
        $this->assertSame(1, $this->ledgerCount('SUPPLIER_PAYMENT_REVERSAL'));
        $this->assertEquals(180, $this->balance());
    }

    private function reverse(int $paymentId): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->deleteJson("/api/supplier-payments/{$paymentId}");
    }

    // ── Totals ──

    public function test_the_payments_list_counts_only_money_paid_not_credit_used(): void
    {
        $this->pay(500)->assertStatus(201);
        $this->purchase(200);

        $this->actingAs($this->user)->getJson('/api/supplier-payments')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('total', 500);
    }

    public function test_total_owed_adds_only_suppliers_you_owe(): void
    {
        $owed = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchase(200, $owed);
        $this->pay(100)->assertStatus(201);

        $this->actingAs($this->user)->getJson('/api/suppliers')
            ->assertOk()
            ->assertJsonPath('stats.total_owed', 200);
    }
}
