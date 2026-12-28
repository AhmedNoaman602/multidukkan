<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierReceipt;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// Cancelling a payment to a supplier that never happened: all of it at once, or not at all.
class SupplierReceiptCancelTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Supplier $supplier;
    private Product $product;
    private User $admin;
    private Warehouse $shelf;
    private LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin    = $this->user('tenant_admin');
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        $this->ledger   = app(LedgerService::class);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
    }

    private function user(string $role, ?int $storeId = null): User
    {
        return User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => $role, 'store_id' => $storeId]);
    }

    private function purchase(float $total): int
    {
        return $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'items'       => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'warehouse_id' => $this->shelf->id, 'unit_price' => $total],
            ],
        ])->assertCreated()->json('data.id');
    }

    private function pay(float $amount): SupplierReceipt
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertCreated();

        return SupplierReceipt::latest('id')->first();
    }

    private function edit(SupplierReceipt $receipt, float $amount): SupplierReceipt
    {
        $this->actingAs($this->admin)
            ->patchJson("/api/supplier-receipts/{$receipt->id}", ['amount' => $amount, 'method' => 'cash'])
            ->assertOk();

        return SupplierReceipt::where('replaces_receipt_id', $receipt->id)->sole();
    }

    private function cancel(SupplierReceipt $receipt, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->deleteJson("/api/supplier-receipts/{$receipt->id}");
    }

    private function balance(): float
    {
        return $this->ledger->getSupplierBalance($this->tenant->id, $this->supplier->id);
    }

    private function unspent(): float
    {
        return $this->ledger->unspentSupplierCredit($this->tenant->id, $this->supplier->id);
    }

    private function paidOn(int $purchaseId): float
    {
        return (float) SupplierPayment::where('purchase_order_id', $purchaseId)->sum('amount');
    }

    private function moneyTables(): array
    {
        return collect(['supplier_receipts', 'supplier_payments', 'supplier_refunds', 'ledger_entries', 'audit_logs'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])
            ->all();
    }

    private function assertRefused(SupplierReceipt $receipt, int $status, ?string $message = null, ?User $as = null): void
    {
        $before   = $this->moneyTables();
        $response = $this->cancel($receipt, $as)->assertStatus($status);

        if ($message !== null) {
            $this->assertSame($message, $response->json('message'));
        }
        $this->assertSame($before, $this->moneyTables());
    }

    // ── The whole payment ──

    public function test_cancelling_takes_back_every_purchase_it_paid_and_its_credit(): void
    {
        $first   = $this->purchase(200);
        $second  = $this->purchase(250);
        $receipt = $this->pay(500);
        $this->assertEquals(-50, $this->balance());

        $this->cancel($receipt)
            ->assertOk()
            ->assertJsonPath('message', __('messages.supplier_payment_cancelled'))
            ->assertJsonPath('data.id', $receipt->id)
            ->assertJsonPath('data.reversed_amount', '500.00')
            ->assertJsonPath('data.purchases.0.cancelled', true)
            ->assertJsonPath('data.purchases.1.cancelled', true)
            ->assertJsonPath('data.credit.cancelled', true);

        $this->assertEquals(450, $this->balance());
        $this->assertEquals(0, $this->unspent());
        $this->assertEquals(0, $this->paidOn($first));
        $this->assertEquals(0, $this->paidOn($second));

        // The payment itself stays on record, with one opposite entry per part.
        $this->assertNotSoftDeleted($receipt);
        $this->assertSame(3, SupplierPayment::onlyTrashed()->where('supplier_receipt_id', $receipt->id)->count());
        $this->assertEquals(
            [200.0, 250.0, 50.0],
            LedgerEntry::where('type', 'SUPPLIER_PAYMENT_REVERSAL')->orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all()
        );
    }

    public function test_a_payment_kept_only_as_credit_can_be_cancelled(): void
    {
        $receipt = $this->pay(100);

        $this->cancel($receipt)->assertOk();

        $this->assertEquals(0, $this->balance());
        $this->assertEquals(0, $this->unspent());
    }

    public function test_only_this_payment_is_cancelled(): void
    {
        $purchase = $this->purchase(300);
        $kept     = $this->pay(100);
        $mistake  = $this->pay(150);

        $this->cancel($mistake)->assertOk();

        $this->assertEquals(100, $this->paidOn($purchase));
        $this->assertEquals(200, $this->balance());
        $this->assertSame(1, $kept->payments()->count());
    }

    public function test_what_is_left_of_a_partly_cancelled_payment_can_be_cancelled(): void
    {
        $this->purchase(200);
        $receipt = $this->pay(300);
        $this->actingAs($this->admin)->deleteJson('/api/supplier-payments/'.$receipt->payments()->first()->id)->assertOk();

        $this->cancel($receipt)->assertOk()->assertJsonPath('data.reversed_amount', '300.00');

        $this->assertEquals(200, $this->balance());
        $this->assertSame(2, LedgerEntry::where('type', 'SUPPLIER_PAYMENT_REVERSAL')->count());
    }

    // ── Credit that was already used ──

    public function test_a_payment_whose_credit_paid_a_purchase_cannot_be_cancelled(): void
    {
        $this->purchase(500);
        $receipt = $this->pay(600);
        $this->purchase(300);

        $this->assertRefused($receipt, 422, __('messages.supplier_receipt_credit_used', ['used' => '100.00']));
    }

    public function test_it_can_be_cancelled_once_the_purchase_that_used_its_credit_is(): void
    {
        $first   = $this->purchase(500);
        $receipt = $this->pay(600);
        $second  = $this->purchase(100);
        $this->assertRefused($receipt, 422);

        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$second}")->assertOk();
        $this->cancel($receipt)->assertOk();

        $this->assertEquals(0, $this->paidOn($first));
        $this->assertEquals(500, $this->balance());
    }

    public function test_credit_from_two_payments_protects_only_what_was_spent(): void
    {
        $first  = $this->pay(100);
        $second = $this->pay(50);
        $this->purchase(40);

        $this->cancel($second)->assertOk();
        $this->assertEquals(60, $this->unspent());

        $this->assertRefused($first, 422, __('messages.supplier_receipt_credit_used', ['used' => '40.00']));
    }

    public function test_credit_the_supplier_paid_back_counts_as_used_until_that_is_reversed(): void
    {
        $receipt = $this->pay(100);
        $refund  = $this->actingAs($this->admin)->postJson("/api/suppliers/{$this->supplier->id}/refunds", [
            'amount' => 30, 'method' => 'cash',
        ])->assertCreated()->json('data.id');

        $this->assertRefused($receipt, 422, __('messages.supplier_receipt_credit_used', ['used' => '30.00']));

        $this->actingAs($this->admin)->postJson("/api/supplier-refunds/{$refund}/reverse", ['reason' => 'typo'])->assertOk();
        $this->cancel($receipt)->assertOk();
        $this->assertEquals(0, $this->balance());
    }

    public function test_unused_credit_hidden_by_an_unpaid_purchase_does_not_block_it(): void
    {
        $this->purchase(200);
        $paid  = $this->pay(200);
        $extra = $this->pay(100);
        $this->cancel($paid)->assertOk();
        $this->assertEquals(100, $this->balance());

        $this->cancel($extra)->assertOk();

        $this->assertEquals(200, $this->balance());
        $this->assertEquals(0, $this->unspent());
    }

    // ── Twice, and together with a correction ──

    public function test_cancelling_twice_writes_once(): void
    {
        $this->purchase(200);
        $receipt = $this->pay(300);
        $this->cancel($receipt)->assertOk();
        $before = $this->moneyTables();

        $this->cancel($receipt)->assertOk()->assertJsonPath('data.reversed_amount', '300.00');

        $this->assertSame($before, $this->moneyTables());
    }

    public function test_a_payment_corrected_meanwhile_is_refused(): void
    {
        $this->purchase(200);
        $old = $this->pay(200);
        $this->edit($old, 150);

        $this->assertRefused($old, 409, __('messages.receipt_changed'));
    }

    public function test_a_corrected_payment_can_be_cancelled_and_its_purchase_is_not_marked(): void
    {
        $purchase = $this->purchase(200);
        $new      = $this->edit($this->pay(200), 150);
        $marked   = fn () => $this->getJson("/api/suppliers/{$this->supplier->id}/summary")->assertOk()->json('purchase_orders.0.unpaid_after_correction');
        $this->assertTrue($marked());

        $this->cancel($new)->assertOk();

        $this->assertFalse($marked());
        $this->assertEquals(0, $this->paidOn($purchase));
        $this->assertEquals(200, $this->balance());
    }

    public function test_a_cancelled_payment_cannot_be_corrected(): void
    {
        $this->purchase(200);
        $receipt = $this->pay(200);
        $this->cancel($receipt)->assertOk();
        $before = $this->moneyTables();

        $this->patchJson("/api/supplier-receipts/{$receipt->id}", ['amount' => 100, 'method' => 'cash'])->assertStatus(422);

        $this->assertSame($before, $this->moneyTables());
    }

    // ── After it ──

    public function test_a_purchase_can_be_cancelled_after_its_payment(): void
    {
        $purchase = $this->purchase(200);
        $receipt  = $this->pay(200);
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$purchase}")->assertStatus(422);

        $this->cancel($receipt)->assertOk();
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$purchase}")->assertOk();

        $this->assertEquals(0, $this->balance());
    }

    public function test_the_payments_list_still_shows_it(): void
    {
        $this->purchase(200);
        $receipt = $this->pay(300);
        $this->cancel($receipt)->assertOk();

        $this->getJson("/api/suppliers/{$this->supplier->id}/receipts")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount', '300.00')
            ->assertJsonPath('data.0.reversed_amount', '300.00')
            ->assertJsonPath('data.0.edit_blocked', 'reversed');
    }

    // ── Who ──

    public function test_only_the_owner_of_this_shop_can_cancel(): void
    {
        $this->purchase(200);
        $receipt = $this->pay(150);
        $other   = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => 'tenant_admin', 'store_id' => null]);

        $this->assertRefused($receipt, 403, null, $this->user('store_manager', $this->store->id));
        $this->assertRefused($receipt, 403, null, $this->user('store_staff', $this->store->id));
        $this->assertRefused($receipt, 404, null, $other);
    }
}
