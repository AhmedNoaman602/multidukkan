<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierReceipt;
use App\Models\SupplierSheet;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// The payments on a supplier's page. Clock frozen at 2026-12-19 12:00 shop time.
class SupplierReceiptListTest extends TestCase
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

        $timezone = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $timezone));

        $this->tenant   = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $timezone)]);
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin    = $this->user('tenant_admin');
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
    }

    private function user(string $role, ?int $storeId = null): User
    {
        return User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => $role, 'store_id' => $storeId]);
    }

    private function purchase(float $total): PurchaseOrder
    {
        $id = $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'items'       => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'warehouse_id' => $this->shelf->id, 'unit_price' => $total],
            ],
        ])->assertCreated()->json('data.id');

        return PurchaseOrder::findOrFail($id);
    }

    private function pay(float $amount, array $data = []): SupplierReceipt
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', $data + [
            'supplier_id' => $this->supplier->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertCreated();

        return SupplierReceipt::latest('id')->first();
    }

    private function payOnSheet(float $amount): SupplierReceipt
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-sheets', ['lines' => [
            ['supplier_id' => $this->supplier->id, 'amount' => $amount, 'method' => 'cash'],
        ]])->assertCreated();

        return SupplierReceipt::latest('id')->first();
    }

    private function correct(SupplierReceipt $receipt, array $data, ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin)
            ->patchJson("/api/supplier-receipts/{$receipt->id}", $data + ['method' => $receipt->method])
            ->assertOk()->json('data');
    }

    private function cancelPayment(SupplierPayment $payment): void
    {
        $this->actingAs($this->admin)->deleteJson("/api/supplier-payments/{$payment->id}")->assertSuccessful();
    }

    private function list(?User $as = null, int $page = 1, ?string $search = null): TestResponse
    {
        $query = http_build_query(['page' => $page, 'search' => $search]);

        return $this->actingAs($as ?? $this->admin)
            ->getJson("/api/suppliers/{$this->supplier->id}/receipts?{$query}");
    }

    private function found(string $search): array
    {
        return $this->list(search: $search)->assertOk()->json('data.*.id');
    }

    private function queries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->list()->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    // ── What a row says ──

    public function test_money_split_over_two_purchases_is_one_row(): void
    {
        $first   = $this->purchase(200);
        $second  = $this->purchase(250);
        $receipt = $this->pay(500, ['method' => 'instapay']);
        $pieces  = $receipt->payments;

        $this->list()->assertOk()
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 1, 'total' => 1])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', [
                'id'                  => $receipt->id,
                'supplier_id'         => $this->supplier->id,
                'amount'              => '500.00',
                'credit_amount'       => '50.00',
                'reversed_amount'     => '0.00',
                'method'              => 'instapay',
                'paid_at'             => $receipt->paid_at->toJSON(),
                'source'              => 'balance',
                'replaces_receipt_id' => null,
                'purchases'           => [
                    [
                        'payment_id' => $pieces[0]->id, 'purchase_order_id' => $first->id,
                        'invoice_number' => $first->invoice_number, 'amount' => '200.00', 'cancelled' => false,
                    ],
                    [
                        'payment_id' => $pieces[1]->id, 'purchase_order_id' => $second->id,
                        'invoice_number' => $second->invoice_number, 'amount' => '250.00', 'cancelled' => false,
                    ],
                ],
                'credit'              => ['payment_id' => $pieces[2]->id, 'amount' => '50.00', 'cancelled' => false],
                'sheet'               => null,
                'edited'              => null,
                'can_edit'            => true,
                'edit_blocked'        => null,
            ]);
    }

    public function test_money_kept_only_as_credit_is_listed(): void
    {
        $receipt = $this->pay(80);

        $this->list()->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.purchases', [])
            ->assertJsonPath('data.0.credit', [
                'payment_id' => $receipt->payments->sole()->id, 'amount' => '80.00', 'cancelled' => false,
            ]);
    }

    public function test_a_corrected_payment_is_one_row_with_its_last_change(): void
    {
        $this->purchase(200);
        $editor = $this->user('tenant_admin');

        $this->correct($this->pay(150), ['amount' => 120]);
        $middle = SupplierReceipt::sole();
        $this->travel(1)->hours();
        $saved = $this->correct($middle, ['amount' => 100, 'method' => 'instapay'], $editor);

        $row = $this->list()->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame('100.00', $row['amount']);
        $this->assertSame([
            'amount' => '120.00',
            'method' => 'cash',
            'by'     => $editor->name,
            'at'     => now()->toJSON(),
        ], $row['edited']);
        $this->assertCount(1, $row['purchases']);
        $this->assertFalse($row['purchases'][0]['cancelled']);
        $this->assertSame($row, $saved);
    }

    public function test_a_sheet_payment_names_its_sheet_also_after_a_correction(): void
    {
        $receipt = $this->payOnSheet(100);
        $sheet   = ['id' => SupplierSheet::sole()->id, 'sheet_date' => '2026-12-19'];

        $this->list()->assertOk()->assertJsonPath('data.0.sheet', $sheet);

        $this->correct($receipt, ['amount' => 90]);
        $this->list()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.sheet', $sheet);
    }

    // ── Cancelled payments ──

    public function test_a_partly_cancelled_payment_keeps_every_purchase_and_marks_the_cancelled_one(): void
    {
        $first   = $this->purchase(200);
        $second  = $this->purchase(250);
        $receipt = $this->pay(500);
        $pieces  = $receipt->payments;
        $this->cancelPayment($pieces[0]);

        $this->list()->assertOk()
            ->assertJsonPath('data.0.amount', '500.00')
            ->assertJsonPath('data.0.reversed_amount', '200.00')
            ->assertJsonPath('data.0.purchases.*.payment_id', [$pieces[0]->id, $pieces[1]->id])
            ->assertJsonPath('data.0.purchases.*.invoice_number', [$first->invoice_number, $second->invoice_number])
            ->assertJsonPath('data.0.purchases.*.amount', ['200.00', '250.00'])
            ->assertJsonPath('data.0.purchases.*.cancelled', [true, false])
            ->assertJsonPath('data.0.credit.cancelled', false)
            ->assertJsonPath('data.0.edit_blocked', 'reversed');
        $this->patchJson("/api/supplier-receipts/{$receipt->id}", ['amount' => 400, 'method' => 'cash'])->assertStatus(422);
    }

    public function test_a_fully_cancelled_payment_stays_in_the_list(): void
    {
        $this->purchase(200);
        $receipt = $this->pay(150);
        $this->cancelPayment($receipt->payments->sole());

        $this->list()->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount', '150.00')
            ->assertJsonPath('data.0.reversed_amount', '150.00')
            ->assertJsonPath('data.0.purchases.*.cancelled', [true])
            ->assertJsonPath('data.0.credit', null);
    }

    public function test_a_cancelled_credit_is_marked(): void
    {
        $this->purchase(200);
        $credit = $this->pay(250)->payments->last();
        $this->cancelPayment($credit);

        $this->list()->assertOk()
            ->assertJsonPath('data.0.purchases.*.cancelled', [false])
            ->assertJsonPath('data.0.credit_amount', '0.00')
            ->assertJsonPath('data.0.credit', ['payment_id' => $credit->id, 'amount' => '50.00', 'cancelled' => true]);
    }

    public function test_the_number_still_shows_after_the_purchase_itself_is_cancelled(): void
    {
        $purchase = $this->purchase(200);
        $receipt  = $this->pay(200);
        $this->cancelPayment($receipt->payments->sole());
        $this->deleteJson("/api/purchase-orders/{$purchase->id}")->assertSuccessful();
        $this->assertSoftDeleted($purchase);

        $this->list()->assertOk()
            ->assertJsonPath('data.0.purchases.0.invoice_number', $purchase->invoice_number)
            ->assertJsonPath('data.0.purchases.0.cancelled', true);
        $this->assertSame([$receipt->id], $this->found($purchase->invoice_number));
    }

    // ── What is in the list ──

    public function test_newest_first_ten_per_page(): void
    {
        foreach ([3, 1, 2, 4, 5, 6, 7, 8, 9, 10, 10] as $i => $day) {
            $this->pay($i + 1, ['paid_on' => sprintf('2026-12-%02d', $day)]);
        }

        $first = $this->list()->assertOk()->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 2, 'total' => 11]);
        $this->assertEquals([11, 10, 9, 8, 7, 6, 5, 4, 1, 3], $first->json('data.*.amount'));

        $second = $this->list(page: 2)->assertOk();
        $this->assertEquals([2], $second->json('data.*.amount'));
    }

    public function test_credit_spent_on_a_purchase_and_returned_goods_are_not_payments(): void
    {
        $receipt = $this->pay(80);
        $this->purchase(80);
        $unpaid = $this->purchase(60);
        $this->postJson("/api/purchase-orders/{$unpaid->id}/returns", ['items' => [
            ['purchase_order_item_id' => $unpaid->items()->value('id'), 'quantity' => 1],
        ]])->assertCreated();

        $this->assertEqualsCanonicalizing(
            ['credit', 'return_offset'],
            SupplierPayment::whereNull('supplier_receipt_id')->pluck('method')->all()
        );
        $this->assertSame([$receipt->id], $this->list()->assertOk()->json('data.*.id'));
    }

    public function test_only_this_suppliers_payments(): void
    {
        $mine  = $this->pay(80);
        $other = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->pay(80, ['supplier_id' => $other->id]);

        $this->assertSame([$mine->id], $this->list()->assertOk()->json('data.*.id'));
        $this->assertSame([$mine->id], $this->found('80'));
    }

    // ── Who may see it ──

    public function test_only_the_owner_sees_the_payments(): void
    {
        $this->pay(80);

        $this->list($this->user('store_manager', $this->store->id))->assertForbidden();
        $this->list($this->user('store_staff', $this->store->id))->assertForbidden();
    }

    public function test_another_shop_cannot_find_the_supplier(): void
    {
        $this->pay(80);
        $stranger = User::factory()->create([
            'tenant_id' => Tenant::factory()->create()->id, 'role' => 'tenant_admin', 'store_id' => null,
        ]);

        $this->list($stranger)->assertNotFound();
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson("/api/suppliers/{$this->supplier->id}/receipts")->assertUnauthorized();
    }

    // ── Search ──

    public function test_search_finds_a_payment_by_any_purchase_it_paid(): void
    {
        $first  = $this->purchase(200);
        $second = $this->purchase(250);
        $split  = $this->pay(450);
        $credit = $this->pay(70);

        $this->assertSame([$split->id], $this->found($first->invoice_number));
        $this->assertSame([$split->id], $this->found($second->invoice_number));
        $this->assertSame([], $this->found('nothing like this'));
        $this->assertSame([$credit->id, $split->id], $this->found(''));
    }

    public function test_search_finds_a_cancelled_payment_by_its_purchase(): void
    {
        $purchase = $this->purchase(200);
        $receipt  = $this->pay(200);
        $this->cancelPayment($receipt->payments->sole());

        $this->assertSame([$receipt->id], $this->found($purchase->invoice_number));
    }

    public function test_search_matches_the_whole_amount_only(): void
    {
        $fifty    = $this->pay(50);
        $large    = $this->pay(1350);
        $piastres = $this->pay(50.5);
        $this->pay(500);

        $this->assertSame([$fifty->id], $this->found('50'));
        $this->assertSame([$fifty->id], $this->found('50.00'));
        $this->assertSame([$piastres->id], $this->found('50.5'));
        $this->assertSame([$piastres->id], $this->found('50٫5'));
        $this->assertSame([$large->id], $this->found('1,350.00'));
        $this->assertSame([$large->id], $this->found('1٬350٫00'));
        $this->assertSame([], $this->found('150'));
    }

    public function test_search_leaves_out_replaced_payments(): void
    {
        $saved = $this->correct($this->pay(150), ['amount' => 120]);

        $this->assertSame([], $this->found('150'));
        $this->assertSame([$saved['id']], $this->found('120'));
    }

    public function test_search_pages_count_only_the_matches(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->pay(40);
            $this->pay(30);
        }

        $this->list(search: '40')->assertOk()->assertJsonCount(10, 'data')
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 2, 'total' => 11]);
        $this->list(page: 2, search: '40')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount', '40.00');
    }

    public function test_a_search_that_is_too_long_is_refused(): void
    {
        $this->list(search: str_repeat('a', 101))->assertStatus(422)->assertJsonValidationErrors('search');
    }

    // ── Speed ──

    public function test_more_payments_do_not_need_more_queries(): void
    {
        $add = function (): void {
            $this->purchase(50);
            $this->correct($this->payOnSheet(40), ['amount' => 50]);
            $this->purchase(30);
            $this->cancelPayment($this->pay(30)->payments->sole());
            $this->pay(30);
        };

        $add();
        $this->list()->assertJsonCount(3, 'data');
        $few = $this->queries();

        $add();
        $add();
        $this->list()->assertJsonCount(9, 'data');
        $this->assertSame($few, $this->queries());
    }
}
