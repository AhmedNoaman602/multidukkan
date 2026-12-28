<?php

namespace Tests\Feature;

use App\Models\Inventory;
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
use Tests\TestCase;

// The supplier page marks a purchase that would be fully paid if no payment had been corrected.
// A cancelled payment never marks one.
class PurchaseUnpaidAfterCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Supplier $supplier;
    private Product $product;
    private User $admin;
    private Warehouse $shelf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'tenant_admin', 'store_id' => null]);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
    }

    private function purchase(float $price, ?Supplier $supplier = null, int $quantity = 1): int
    {
        return $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'items'       => [
                ['product_id' => $this->product->id, 'quantity' => $quantity, 'warehouse_id' => $this->shelf->id, 'unit_price' => $price],
            ],
        ])->assertCreated()->json('data.id');
    }

    private function pay(float $amount, ?Supplier $supplier = null): SupplierReceipt
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => ($supplier ?? $this->supplier)->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertCreated();

        return SupplierReceipt::latest('id')->first();
    }

    private function correct(SupplierReceipt $receipt, float $amount, string $method = 'cash'): SupplierReceipt
    {
        $this->actingAs($this->admin)
            ->patchJson("/api/supplier-receipts/{$receipt->id}", ['amount' => $amount, 'method' => $method])
            ->assertOk();

        return SupplierReceipt::where('replaces_receipt_id', $receipt->id)->sole();
    }

    private function cancelPaymentOf(SupplierReceipt $receipt, int $purchaseId): void
    {
        $payment = SupplierPayment::where('supplier_receipt_id', $receipt->id)->where('purchase_order_id', $purchaseId)->sole();

        $this->actingAs($this->admin)->deleteJson("/api/supplier-payments/{$payment->id}")->assertSuccessful();
    }

    /** @param array<int, array{0: float, 1: bool}> $expected purchase id => what it still owes, marked or not */
    private function assertPurchases(array $expected, ?Supplier $supplier = null): void
    {
        $purchases = $this->actingAs($this->admin)
            ->getJson('/api/suppliers/'.($supplier ?? $this->supplier)->id.'/summary')
            ->assertOk()
            ->json('purchase_orders');

        $this->assertEquals($expected, collect($purchases)
            ->mapWithKeys(fn (array $purchase) => [$purchase['id'] => [$purchase['amount_remaining'], $purchase['unpaid_after_correction']]])
            ->sortKeys()
            ->all());
    }

    // ── A correction marks ──

    public function test_only_the_purchase_that_was_fully_paid_is_marked(): void
    {
        [$first, $second, $third] = [$this->purchase(200), $this->purchase(250), $this->purchase(300)];
        $receipt = $this->pay(500);
        $this->pay(40);
        $this->assertPurchases([$first => [0, false], $second => [0, false], $third => [210, false]]);

        $this->correct($receipt, 300);

        $this->assertPurchases([$first => [0, false], $second => [150, true], $third => [260, false]]);
    }

    public function test_every_purchase_a_correction_reopened_is_marked(): void
    {
        [$first, $second] = [$this->purchase(200), $this->purchase(250)];

        $this->correct($this->pay(450), 100);

        $this->assertPurchases([$first => [100, true], $second => [250, true]]);
    }

    public function test_a_second_correction_still_counts_from_the_original_payment(): void
    {
        [$first, $second] = [$this->purchase(200), $this->purchase(250)];

        $this->correct($this->correct($this->pay(450), 300), 250);

        $this->assertPurchases([$first => [0, false], $second => [200, true]]);
    }

    public function test_a_payment_corrected_twice_is_not_counted_twice(): void
    {
        $purchase = $this->purchase(300);

        $this->correct($this->correct($this->pay(150), 150, 'instapay'), 100);

        $this->assertPurchases([$purchase => [200, false]]);
    }

    public function test_correcting_it_back_removes_the_mark(): void
    {
        [$first, $second] = [$this->purchase(200), $this->purchase(250)];
        $lowered = $this->correct($this->pay(450), 300);
        $this->assertPurchases([$first => [0, false], $second => [150, true]]);

        $this->correct($lowered, 450);

        $this->assertPurchases([$first => [0, false], $second => [0, false]]);
    }

    public function test_changing_only_the_method_marks_nothing(): void
    {
        [$first, $second] = [$this->purchase(200), $this->purchase(250)];

        $this->correct($this->pay(300), 300, 'instapay');

        $this->assertPurchases([$first => [0, false], $second => [150, false]]);
    }

    public function test_the_mark_stays_until_the_purchase_is_paid(): void
    {
        [$first, $second] = [$this->purchase(200), $this->purchase(250)];
        $this->correct($this->pay(450), 300);

        $this->pay(50);
        $this->assertPurchases([$first => [0, false], $second => [100, true]]);

        $this->pay(100);
        $this->assertPurchases([$first => [0, false], $second => [0, false]]);
    }

    public function test_a_payment_that_also_left_credit(): void
    {
        $purchase = $this->purchase(200);

        $this->correct($this->pay(300), 150);

        $this->assertPurchases([$purchase => [50, true]]);
    }

    public function test_credit_and_returned_goods_count_as_paid(): void
    {
        $this->pay(50);
        $byCredit = $this->purchase(200);
        $this->correct($this->pay(150), 100);
        $this->assertPurchases([$byCredit => [50, true]]);

        $this->pay(50);
        $byReturn = $this->purchase(100, quantity: 2);
        $receipt  = $this->pay(100);
        $this->postJson("/api/purchase-orders/{$byReturn}/returns", ['items' => [
            ['purchase_order_item_id' => DB::table('purchase_order_items')->where('purchase_order_id', $byReturn)->value('id'), 'quantity' => 1],
        ]])->assertCreated();
        $this->correct($receipt, 60);

        $this->assertPurchases([$byCredit => [0, false], $byReturn => [40, true]]);
    }

    // ── A cancelled payment never marks ──

    public function test_a_purchase_opened_by_a_cancelled_payment_is_not_marked(): void
    {
        $purchase = $this->purchase(250);

        $this->cancelPaymentOf($this->pay(250), $purchase);

        $this->assertPurchases([$purchase => [250, false]]);
    }

    public function test_a_method_change_followed_by_a_cancel_is_not_marked(): void
    {
        $purchase = $this->purchase(250);

        $this->cancelPaymentOf($this->correct($this->pay(250), 250, 'instapay'), $purchase);

        $this->assertPurchases([$purchase => [250, false]]);
    }

    public function test_a_lower_amount_followed_by_a_cancel_is_not_marked(): void
    {
        $purchase = $this->purchase(250);
        $receipt  = $this->correct($this->pay(250), 100);
        $this->assertPurchases([$purchase => [150, true]]);

        $this->cancelPaymentOf($receipt, $purchase);

        $this->assertPurchases([$purchase => [250, false]]);
    }

    public function test_cancelling_one_purchase_leaves_the_mark_on_the_other(): void
    {
        [$first, $second] = [$this->purchase(200), $this->purchase(250)];
        $receipt = $this->correct($this->pay(450), 300);

        $this->cancelPaymentOf($receipt, $first);

        $this->assertPurchases([$first => [200, false], $second => [150, true]]);
    }

    // ── Where it is sent ──

    public function test_a_correction_marks_only_that_suppliers_purchases(): void
    {
        $other         = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $purchase      = $this->purchase(200);
        $otherPurchase = $this->purchase(200, $other);
        $this->pay(150, $other);

        $this->correct($this->pay(200), 150);

        $this->assertPurchases([$purchase => [50, true]]);
        $this->assertPurchases([$otherPurchase => [50, false]], $other);
        $this->assertSame([], app(LedgerService::class)->purchasesLostToCorrections(Tenant::factory()->create()->id, $this->supplier->id));
    }

    public function test_the_other_purchase_pages_do_not_send_the_mark(): void
    {
        $purchase = $this->purchase(200);
        $this->correct($this->pay(200), 150);

        $list = $this->getJson('/api/purchase-orders')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $one  = $this->getJson("/api/purchase-orders/{$purchase}")->assertOk()->assertJsonPath('data.id', $purchase)->json('data');

        $this->assertArrayNotHasKey('unpaid_after_correction', $list);
        $this->assertArrayNotHasKey('unpaid_after_correction', $one);
    }

    // ── Speed ──

    public function test_more_purchases_do_not_need_more_queries(): void
    {
        $add = function (): void {
            $this->purchase(50);
            $this->correct($this->pay(50), 40);
            $this->pay(10);
        };

        $add();
        $one = $this->queries();

        for ($i = 0; $i < 4; $i++) {
            $add();
        }

        $this->assertSame($one, $this->queries());
    }

    private function queries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin)->getJson("/api/suppliers/{$this->supplier->id}/summary")->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
