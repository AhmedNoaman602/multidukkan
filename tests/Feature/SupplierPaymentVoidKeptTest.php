<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierPaymentVoidKeptTest extends TestCase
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
        $this->user      = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->warehouse = Warehouse::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->warehouse->id, 'product_id' => $this->product->id, 'quantity' => 10,
        ]);
    }

    private function purchase(float $total): int
    {
        return $this->actingAs($this->user)->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'items'       => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'warehouse_id' => $this->warehouse->id, 'unit_price' => $total],
            ],
        ])->assertCreated()->json('data.id');
    }

    private function pay(float $amount, ?int $poId = null): void
    {
        $this->actingAs($this->user)->postJson('/api/supplier-payments', array_filter([
            'supplier_id'       => $this->supplier->id,
            'purchase_order_id' => $poId,
            'amount'            => $amount,
            'method'            => 'cash',
        ], fn ($value) => $value !== null))->assertCreated();
    }

    private function paymentOn(int $poId): SupplierPayment
    {
        return SupplierPayment::where('purchase_order_id', $poId)->firstOrFail();
    }

    private function void(int $paymentId): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->deleteJson("/api/supplier-payments/{$paymentId}");
    }

    private function balance(): float
    {
        return app(LedgerService::class)->getSupplierBalance($this->tenant->id, $this->supplier->id);
    }

    private function reversals(): int
    {
        return LedgerEntry::where('entity_type', 'supplier')->where('entity_id', $this->supplier->id)
            ->where('type', 'SUPPLIER_PAYMENT_REVERSAL')->count();
    }

    public function test_voiding_a_payment_keeps_it_marked_as_voided(): void
    {
        $poId = $this->purchase(200);
        $this->pay(200, $poId);
        $paymentId = $this->paymentOn($poId)->id;

        $this->void($paymentId)->assertOk();

        $this->assertSoftDeleted('supplier_payments', [
            'id' => $paymentId, 'purchase_order_id' => $poId, 'amount' => 200, 'method' => 'cash',
        ]);
        $this->assertEquals(200, $this->balance());
        $this->assertSame(1, $this->reversals());
    }

    public function test_a_purchase_whose_payment_was_voided_is_paid_by_the_next_payment(): void
    {
        $older = $this->purchase(200);
        $this->pay(200, $older);
        $this->void($this->paymentOn($older)->id)->assertOk();
        $newer = $this->purchase(100);

        $this->pay(200);

        $this->assertEquals(200, SupplierPayment::where('purchase_order_id', $older)->sum('amount'));
        $this->assertEquals(0, SupplierPayment::where('purchase_order_id', $newer)->sum('amount'));
        $this->assertDatabaseMissing('supplier_payments', ['supplier_id' => $this->supplier->id, 'purchase_order_id' => null]);
        $this->assertEquals(100, $this->balance());
    }

    public function test_the_purchases_list_does_not_count_a_voided_payment_as_paid(): void
    {
        $poId = $this->purchase(200);
        $this->pay(200, $poId);
        $this->void($this->paymentOn($poId)->id)->assertOk();

        $response = $this->actingAs($this->user)->getJson('/api/purchase-orders')->assertOk();

        $response->assertJsonPath('stats.paid_amount', 0);
        $response->assertJsonPath('stats.unpaid_amount', 200);
        $response->assertJsonPath('data.0.status', 'unpaid');
        $response->assertJsonPath('data.0.amount_remaining', 200);
    }

    public function test_cancelling_a_purchase_paid_from_credit_keeps_its_credit_payment(): void
    {
        $this->pay(300);
        $poId = $this->purchase(200);
        $creditPayment = $this->paymentOn($poId);
        $this->assertSame('credit', $creditPayment->method);

        $this->actingAs($this->user)->deleteJson("/api/purchase-orders/{$poId}")->assertOk();

        $this->assertSoftDeleted('supplier_payments', ['id' => $creditPayment->id, 'method' => 'credit', 'amount' => 200]);
        $this->assertEquals(-300, $this->balance());
    }

    public function test_a_purchase_can_be_cancelled_after_its_payment_was_voided(): void
    {
        $poId = $this->purchase(200);
        $this->pay(200, $poId);
        $this->void($this->paymentOn($poId)->id)->assertOk();

        $this->actingAs($this->user)->deleteJson("/api/purchase-orders/{$poId}")->assertOk();

        $this->assertSoftDeleted('purchase_orders', ['id' => $poId]);
        $this->assertEquals(0, $this->balance());
    }

    public function test_a_payment_cannot_be_voided_twice(): void
    {
        $poId = $this->purchase(200);
        $this->pay(200, $poId);
        $paymentId = $this->paymentOn($poId)->id;

        $this->void($paymentId)->assertOk();
        $this->void($paymentId)->assertNotFound();

        $this->assertSame(1, $this->reversals());
        $this->assertEquals(200, $this->balance());
    }
}
