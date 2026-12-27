<?php

namespace Tests\Feature;

use App\Models\AuditLog;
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
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

// Correcting the money paid to a supplier: the old receipt is undone, the new amount is split
// again. Clock frozen at 2026-12-19 12:00 shop time.
class SupplierReceiptEditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Supplier $supplier;
    private Product $product;
    private User $admin;
    private User $editor;
    private Warehouse $shelf;
    private LedgerService $ledger;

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
        $this->editor   = $this->user('tenant_admin');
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

    private function purchase(float $total, ?Supplier $supplier = null): int
    {
        return $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'items'       => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'warehouse_id' => $this->shelf->id, 'unit_price' => $total],
            ],
        ])->assertCreated()->json('data.id');
    }

    private function pay(float $amount, array $data = [], string $key = ''): SupplierReceipt
    {
        $this->actingAs($this->admin)->withHeaders(['Idempotency-Key' => $key])->postJson('/api/supplier-payments', $data + [
            'supplier_id' => $this->supplier->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertCreated();

        return SupplierReceipt::latest('id')->first();
    }

    private function edit(SupplierReceipt $receipt, array $data, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->editor)
            ->patchJson("/api/supplier-receipts/{$receipt->id}", $data + ['method' => $receipt->method]);
    }

    private function reverse(int $paymentId): TestResponse
    {
        return $this->actingAs($this->admin)->deleteJson("/api/supplier-payments/{$paymentId}");
    }

    private function returnGoods(int $purchaseId): void
    {
        $this->actingAs($this->admin)->postJson("/api/purchase-orders/{$purchaseId}/returns", ['items' => [
            ['purchase_order_item_id' => DB::table('purchase_order_items')->where('purchase_order_id', $purchaseId)->value('id'), 'quantity' => 1],
        ]])->assertCreated();
    }

    /** The receipt that took the place of this one. */
    private function newReceipt(SupplierReceipt $old): SupplierReceipt
    {
        return SupplierReceipt::where('replaces_receipt_id', $old->id)->sole();
    }

    private function balance(?Supplier $supplier = null): float
    {
        return $this->ledger->getSupplierBalance($this->tenant->id, ($supplier ?? $this->supplier)->id);
    }

    private function unspent(): float
    {
        return $this->ledger->unspentSupplierCredit($this->tenant->id, $this->supplier->id);
    }

    /** @param list<array{?int, float}> $pieces [purchase, amount] in the order they were paid; null = credit */
    private function assertReceiptIs(SupplierReceipt $receipt, float $amount, array $pieces): void
    {
        $receipt  = $receipt->fresh();
        $payments = $receipt->payments;
        $rows     = $receipt->ledgerEntries->where('type', 'SUPPLIER_PAYMENT');

        $this->assertEquals($amount, $receipt->amount);
        $this->assertEquals($pieces, $payments->map(fn ($p) => [$p->purchase_order_id, (float) $p->amount])->all());
        $this->assertEqualsWithDelta($amount, array_sum(array_column($pieces, 1)), 0.001);
        $this->assertEquals(array_column($pieces, 1), $rows->map(fn ($row) => (float) $row->amount)->values()->all());
        $this->assertSame([$receipt->method], $payments->pluck('method')->unique()->values()->all());

        $paidAt = $receipt->paid_at->format('Y-m-d H:i:s');
        foreach ($payments as $payment) {
            $this->assertSame($paidAt, Carbon::parse($payment->paid_at)->format('Y-m-d H:i:s'));
        }
        foreach ($rows as $row) {
            $this->assertSame($paidAt, $row->created_at->format('Y-m-d H:i:s'));
        }
    }

    private function moneyTables(): array
    {
        return collect(['supplier_receipts', 'supplier_payments', 'supplier_refunds', 'ledger_entries', 'audit_logs'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])
            ->all();
    }

    private function assertRefused(SupplierReceipt $receipt, array $data, int $status, ?string $message = null, ?User $as = null): void
    {
        $before   = $this->moneyTables();
        $response = $this->edit($receipt, $data, $as)->assertStatus($status);

        if ($message !== null) {
            $this->assertStringContainsString($message, $response->json('message'));
        }
        $this->assertSame($before, $this->moneyTables());
    }

    // ── A new amount ──

    public static function corrections(): array
    {
        return [
            'credit disappears'      => ['balance', 500, 300],
            'reaches the next one'   => ['balance', 100, 400],
            'becomes credit'         => ['balance', 100, 520],
            'only the first is paid' => ['balance', 450, 50],
            'chosen one, lower'      => ['purchase', 500, 120],
            'chosen one, higher'     => ['purchase', 120, 460],
            'cents'                  => ['balance', 200.01, 199.99],
        ];
    }

    #[DataProvider('corrections')]
    public function test_a_corrected_payment_equals_one_that_was_right_from_the_start(string $source, float $wrong, float $right): void
    {
        $payFrom = function (Supplier $supplier, float $amount) use ($source): array {
            $purchases = [$this->purchase(200, $supplier), $this->purchase(250, $supplier)];
            $receipt   = $this->pay($amount, ['supplier_id' => $supplier->id] + ($source === 'purchase' ? ['purchase_order_id' => $purchases[1]] : []));

            return [$receipt, $purchases];
        };
        $account = fn (SupplierReceipt $receipt, array $purchases) => [
            $receipt->payments()->get()->map(fn ($p) => [array_search($p->purchase_order_id, $purchases, true), (float) $p->amount])->all(),
            $this->balance($receipt->supplier),
        ];

        [$old, $purchases] = $payFrom($this->supplier, $wrong);
        $this->assertSame($source, $old->source);
        $this->edit($old, ['amount' => $right])->assertOk();

        [$rightAway, $others] = $payFrom(Supplier::factory()->create(['tenant_id' => $this->tenant->id]), $right);

        $this->assertEquals($account($rightAway, $others), $account($this->newReceipt($old), $purchases));
        $this->assertEqualsWithDelta(450 - $right, $this->balance(), 0.001);
    }

    public function test_lowering_a_payment_splits_the_new_amount_and_keeps_the_old_one_hidden(): void
    {
        $first  = $this->purchase(200);
        $second = $this->purchase(250);
        $old    = $this->pay(500);

        $response = $this->edit($old, ['amount' => 300])->assertOk();

        $new = $this->newReceipt($old);
        $this->assertReceiptIs($new, 300, [[$first, 200.0], [$second, 100.0]]);
        $this->assertEquals(150, $this->balance());
        $this->assertSame($this->editor->id, $new->user_id);

        $this->assertSoftDeleted($old);
        $this->assertSame(3, SupplierPayment::onlyTrashed()->where('supplier_receipt_id', $old->id)->count());
        $this->assertSame(
            ['SUPPLIER_PAYMENT', 'SUPPLIER_PAYMENT', 'SUPPLIER_PAYMENT', 'SUPPLIER_RECEIPT_REVERSAL'],
            $old->ledgerEntries()->pluck('type')->all()
        );
        $this->assertEquals(500, $old->ledgerEntries()->where('type', 'SUPPLIER_RECEIPT_REVERSAL')->sole()->amount);

        $response->assertJsonPath('data.id', $new->id)
            ->assertJsonPath('data.amount', '300.00')
            ->assertJsonPath('data.credit_amount', '0.00')
            ->assertJsonPath('data.purchases.1.purchase_order_id', $second)
            ->assertJsonPath('data.purchases.1.amount', '100.00')
            ->assertJsonPath('data.edited.amount', '500.00')
            ->assertJsonPath('data.edited.by', $this->editor->name)
            ->assertJsonPath('data.can_edit', true)
            ->assertJsonPath('data.edit_blocked', null);
    }

    public function test_a_correction_stays_at_the_moment_the_money_was_paid(): void
    {
        $purchase = $this->purchase(200);
        $old      = $this->pay(200, ['paid_on' => '2026-12-17']);
        $paidAt   = $old->ledgerEntries()->sole()->getRawOriginal('created_at');

        $this->travel(2)->hours();
        $this->edit($old, ['amount' => 150])->assertOk();

        $new = $this->newReceipt($old);
        $this->assertReceiptIs($new, 150, [[$purchase, 150.0]]);
        $this->assertTrue($old->paid_at->equalTo($new->paid_at));
        $times = $old->ledgerEntries()->get()->concat($new->ledgerEntries()->get())->map->getRawOriginal('created_at');
        $this->assertSame([$paidAt], $times->unique()->values()->all());
    }

    public function test_a_corrected_payment_can_be_corrected_again(): void
    {
        $first  = $this->purchase(200);
        $second = $this->purchase(250);
        $old    = $this->pay(500);

        $this->edit($old, ['amount' => 300])->assertOk();
        $middle = $this->newReceipt($old);
        $this->edit($middle, ['amount' => 420])->assertOk();

        $this->assertReceiptIs($this->newReceipt($middle), 420, [[$first, 200.0], [$second, 220.0]]);
        $this->assertSame(1, SupplierReceipt::count());
        $this->assertEquals(30, $this->balance());
    }

    public function test_changing_only_the_method_moves_no_money(): void
    {
        $first = $this->purchase(200);
        $old   = $this->pay(300);
        $later = $this->purchase(150);
        $this->assertEquals(50, $this->balance());

        $this->edit($old, ['amount' => 300, 'method' => 'instapay'])->assertOk();

        $new = $this->newReceipt($old);
        $this->assertSame('instapay', $new->method);
        $this->assertReceiptIs($new, 300, [[$first, 200.0], [null, 100.0]]);
        $this->assertDatabaseHas('supplier_payments', ['purchase_order_id' => $later, 'method' => 'credit', 'amount' => 100, 'deleted_at' => null]);
        $this->assertEquals(50, $this->balance());
    }

    public function test_saving_without_a_change_writes_nothing(): void
    {
        $this->purchase(200);
        $old    = $this->pay(150);
        $before = $this->moneyTables();

        $this->edit($old, ['amount' => 150])->assertOk()->assertJsonPath('data.id', $old->id);

        $this->assertSame($before, $this->moneyTables());
    }

    // ── A chosen purchase ──

    public function test_the_chosen_purchase_is_still_paid_first_after_only_credit_was_left(): void
    {
        $older  = $this->purchase(80);
        $chosen = $this->purchase(200);
        $old    = $this->pay(380, ['purchase_order_id' => $chosen]);
        $this->assertReceiptIs($old, 380, [[$chosen, 200.0], [$older, 80.0], [null, 100.0]]);
        $this->purchase(150);

        $this->edit($old, ['amount' => 100])->assertOk();
        $middle = $this->newReceipt($old);
        $this->assertReceiptIs($middle, 100, [[null, 100.0]]);

        $this->edit($middle, ['amount' => 250])->assertOk();
        $this->assertReceiptIs($this->newReceipt($middle), 250, [[$chosen, 150.0], [null, 100.0]]);
        $this->assertEquals(180, $this->balance());
    }

    public function test_a_chosen_purchase_cancelled_since_is_not_paid_again(): void
    {
        $chosen = $this->purchase(200);
        $old    = $this->pay(300, ['purchase_order_id' => $chosen]);
        $later  = $this->purchase(150);
        $this->edit($old, ['amount' => 100])->assertOk();
        $middle = $this->newReceipt($old);
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$chosen}")->assertSuccessful();

        $this->edit($middle, ['amount' => 140])->assertOk();

        $this->assertReceiptIs($this->newReceipt($middle), 140, [[$later, 40.0], [null, 100.0]]);
        $this->assertEquals(10, $this->balance());
    }

    // ── Credit ──

    public function test_a_payment_cannot_go_below_the_credit_already_spent(): void
    {
        $first = $this->purchase(200);
        $old   = $this->pay(300);
        $this->purchase(150);

        $this->assertRefused($old, ['amount' => 99.99], 422, '100.00');

        $this->edit($old, ['amount' => 180])->assertOk();
        $this->assertReceiptIs($this->newReceipt($old), 180, [[$first, 80.0], [null, 100.0]]);
        $this->assertEquals(170, $this->balance());
    }

    public function test_credit_hidden_by_an_unpaid_purchase_is_not_taken_for_spent(): void
    {
        $purchase = $this->purchase(200);
        $paid     = $this->pay(200);
        $extra    = $this->pay(100);
        $this->reverse($paid->payments()->sole()->id)->assertOk();
        $this->assertEquals(100, $this->balance());

        $this->edit($extra, ['amount' => 60])->assertOk();

        $this->assertReceiptIs($this->newReceipt($extra), 60, [[$purchase, 60.0]]);
        $this->assertEquals(140, $this->balance());
        $this->assertEquals(0, $this->unspent());
    }

    public function test_credit_from_two_payments_protects_only_what_was_spent(): void
    {
        $this->pay(100);
        $second = $this->pay(50);
        $this->purchase(120);
        $this->assertEquals(30, $this->unspent());

        $this->assertRefused($second, ['amount' => 19.99], 422, '20.00');

        $this->edit($second, ['amount' => 20])->assertOk();
        $this->assertReceiptIs($this->newReceipt($second), 20, [[null, 20.0]]);
        $this->assertEquals(0, $this->balance());
        $this->assertEquals(0, $this->unspent());
    }

    // ── Mixed with a reversal, a refund or a return ──

    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    public function test_one_reversed_piece_blocks_the_correction(int $piece): void
    {
        $this->purchase(200);
        $this->purchase(250);
        $old = $this->pay(500);
        $this->reverse($old->payments()->get()[$piece]->id)->assertOk();

        foreach ([['amount' => 300], ['amount' => 500], ['amount' => 500, 'method' => 'check']] as $data) {
            $this->assertRefused($old, $data, 422, __('messages.supplier_receipt_reversed'));
        }
    }

    public function test_a_piece_of_a_replaced_payment_cannot_be_reversed_but_a_new_one_can(): void
    {
        $purchase = $this->purchase(200);
        $old      = $this->pay(200);
        $oldPiece = $old->payments()->sole()->id;
        $this->edit($old, ['amount' => 150])->assertOk();
        $before = $this->moneyTables();

        $this->reverse($oldPiece)->assertNotFound();
        $this->assertSame($before, $this->moneyTables());

        $new = $this->newReceipt($old);
        $this->assertReceiptIs($new, 150, [[$purchase, 150.0]]);
        $this->reverse($new->payments()->sole()->id)->assertOk();
        $this->assertEquals(200, $this->balance());
    }

    public function test_credit_the_supplier_paid_back_counts_as_spent_until_that_is_reversed(): void
    {
        $first  = $this->purchase(200);
        $second = $this->purchase(250);
        $old    = $this->pay(500);
        $refund = $this->actingAs($this->admin)->postJson("/api/suppliers/{$this->supplier->id}/refunds", [
            'amount' => 50, 'method' => 'cash',
        ])->assertCreated()->json('data.id');

        $this->assertRefused($old, ['amount' => 49.99], 422, '50.00');

        $this->edit($old, ['amount' => 300])->assertOk();
        $middle = $this->newReceipt($old);
        $this->assertReceiptIs($middle, 300, [[$first, 200.0], [$second, 50.0], [null, 50.0]]);
        $this->assertEquals(200, $this->balance());

        $this->actingAs($this->admin)->postJson("/api/supplier-refunds/{$refund}/reverse", ['reason' => 'typo'])->assertOk();
        $this->edit($middle, ['amount' => 250])->assertOk();
        $this->assertReceiptIs($this->newReceipt($middle), 250, [[$first, 200.0], [$second, 50.0]]);
        $this->assertEquals(200, $this->balance());
        $this->assertEquals(0, $this->unspent());
    }

    public function test_goods_returned_after_the_payment_keep_their_own_credit(): void
    {
        $first  = $this->purchase(200);
        $second = $this->purchase(250);
        $old    = $this->pay(450);
        $this->returnGoods($first);
        $this->assertEquals(-200, $this->balance());

        $this->edit($old, ['amount' => 250])->assertOk();

        $this->assertReceiptIs($this->newReceipt($old), 250, [[$first, 200.0], [$second, 50.0]]);
        $this->assertEquals(0, $this->balance());
        $this->assertEquals(200, $this->unspent());
    }

    public function test_a_purchase_settled_by_a_return_takes_nothing_from_the_correction(): void
    {
        $first  = $this->purchase(200);
        $second = $this->purchase(250);
        $this->returnGoods($first);
        $old = $this->pay(100);

        $this->edit($old, ['amount' => 300])->assertOk();

        $this->assertReceiptIs($this->newReceipt($old), 300, [[$second, 250.0], [null, 50.0]]);
        $this->assertEquals(-50, $this->balance());
    }

    // ── Who, and what is accepted ──

    public function test_only_the_owner_of_this_shop_can_correct(): void
    {
        $this->purchase(200);
        $old   = $this->pay(150);
        $other = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => 'tenant_admin', 'store_id' => null]);

        $this->assertRefused($old, ['amount' => 100], 403, null, $this->user('store_manager', $this->store->id));
        $this->assertRefused($old, ['amount' => 100], 403, null, $this->user('store_staff', $this->store->id));
        $this->assertRefused($old, ['amount' => 100], 404, null, $other);
    }

    public function test_a_correction_needs_a_real_amount_and_method(): void
    {
        $this->purchase(200);
        $old = $this->pay(150);

        foreach ([['amount' => 0], ['amount' => -5], ['amount' => 1.234], ['amount' => 'x'], [], ['amount' => 100, 'method' => 'credit']] as $data) {
            $this->assertRefused($old, $data, 422);
        }
    }

    // ── Sent twice, changed meanwhile, or failing halfway ──

    public function test_the_same_correction_sent_twice_is_made_once(): void
    {
        $this->purchase(200);
        $old = $this->pay(150);
        $this->edit($old, ['amount' => 100])->assertOk();
        $before = $this->moneyTables();

        $this->edit($old, ['amount' => 100])->assertOk()->assertJsonPath('data.id', $this->newReceipt($old)->id);

        $this->assertSame($before, $this->moneyTables());
    }

    public function test_a_payment_that_changed_meanwhile_must_be_reloaded(): void
    {
        $this->purchase(200);
        $old = $this->pay(150);
        $this->edit($old, ['amount' => 100])->assertOk();

        $this->assertRefused($old, ['amount' => 120], 409);
    }

    public function test_a_retry_of_the_first_payment_after_a_correction_pays_nothing_again(): void
    {
        $this->purchase(200);
        $old = $this->pay(150, [], 'first-key');
        $this->edit($old, ['amount' => 100])->assertOk();
        $before = $this->moneyTables();

        $this->pay(150, [], 'first-key');

        $this->assertSame($before, $this->moneyTables());
        $this->assertEquals(100, $this->balance());
    }

    public function test_a_failure_in_the_middle_changes_nothing(): void
    {
        $this->purchase(200);
        $second = $this->purchase(250);
        $old    = $this->pay(500);

        $failAt = null;
        SupplierPayment::creating(function (SupplierPayment $payment) use (&$failAt, $second) {
            if ($failAt === 'second payment' && $payment->purchase_order_id === $second) {
                throw new RuntimeException('Failed on purpose');
            }
        });
        AuditLog::creating(function () use (&$failAt) {
            if ($failAt === 'last write') {
                throw new RuntimeException('Failed on purpose');
            }
        });

        foreach (['second payment', 'last write'] as $failAt) {
            $this->assertRefused($old, ['amount' => 480], 500, 'Failed on purpose');
        }

        $failAt = null;
        $this->edit($old, ['amount' => 480])->assertOk();
        $this->assertEquals(-30, $this->balance());
    }

    public function test_the_history_says_what_changed_and_who_did_it(): void
    {
        $this->purchase(200);
        $old = $this->pay(150);

        $this->edit($old, ['amount' => 100, 'method' => 'instapay'])->assertOk();

        $log = AuditLog::where('auditable_type', SupplierReceipt::class)->sole();
        $this->assertSame($this->newReceipt($old)->id, (int) $log->auditable_id);
        $this->assertSame($this->editor->id, $log->user_id);
        $this->assertEquals(['amount' => ['150.00', '100.00'], 'method' => ['cash', 'instapay']], $log->changes);
    }
}
