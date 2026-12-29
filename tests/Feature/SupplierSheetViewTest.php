<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierReceipt;
use App\Models\SupplierSheet;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

// Listing and opening saved supplier sheets, and what a correction does to them. Clock
// frozen at 2026-12-19 12:00 shop time.
class SupplierSheetViewTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Supplier $delta;
    private Supplier $nile;
    private Product $product;
    private User $admin;
    private Warehouse $shelf;

    protected function setUp(): void
    {
        parent::setUp();

        $tz = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $tz));

        $this->tenant  = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $tz)]);
        $this->store   = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->delta   = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->nile    = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product = Product::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin   = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'tenant_admin', 'store_id' => null]);
        $this->shelf   = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
    }

    private function purchase(Supplier $supplier, float $total): int
    {
        return $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'items'       => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'warehouse_id' => $this->shelf->id, 'unit_price' => $total],
            ],
        ])->assertCreated()->json('data.id');
    }

    private function line(Supplier $supplier, float $amount, string $method = 'cash'): array
    {
        return ['supplier_id' => $supplier->id, 'amount' => $amount, 'method' => $method];
    }

    private function saveSheet(array $lines, ?string $date = null): int
    {
        return $this->actingAs($this->admin)
            ->postJson('/api/supplier-sheets', ['lines' => $lines] + ($date === null ? [] : ['sheet_date' => $date]))
            ->assertCreated()
            ->json('data.id');
    }

    private function bareSheet(string $date, ?Tenant $tenant = null): SupplierSheet
    {
        return SupplierSheet::create([
            'tenant_id'  => ($tenant ?? $this->tenant)->id,
            'user_id'    => $tenant === null
                ? $this->admin->id
                : User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'store_id' => null])->id,
            'sheet_date' => $date,
            'total'      => 0,
        ]);
    }

    private function list(array $query = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson('/api/supplier-sheets?'.http_build_query($query));
    }

    private function show(int $id, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson("/api/supplier-sheets/{$id}");
    }

    private function receiptOn(int $sheetId, int $position): int
    {
        return DB::table('supplier_sheet_lines')
            ->where(['supplier_sheet_id' => $sheetId, 'position' => $position])
            ->value('supplier_receipt_id');
    }

    private function correct(int $receiptId, float $amount, string $method = 'cash'): TestResponse
    {
        return $this->actingAs($this->admin)
            ->patchJson("/api/supplier-receipts/{$receiptId}", ['amount' => $amount, 'method' => $method]);
    }

    private function cancel(int $receiptId): TestResponse
    {
        return $this->actingAs($this->admin)->deleteJson("/api/supplier-receipts/{$receiptId}");
    }

    private function balance(Supplier $supplier): float
    {
        return app(LedgerService::class)->getSupplierBalance($this->tenant->id, $supplier->id);
    }

    // ── List ──

    public function test_the_list_shows_the_newest_day_first_without_lines(): void
    {
        $older = $this->saveSheet([$this->line($this->delta, 100)], '2026-12-17');
        $newer = $this->saveSheet([$this->line($this->delta, 50), $this->line($this->nile, 30)], '2026-12-18');

        $this->list()
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $newer)
            ->assertJsonPath('data.0.sheet_date', '2026-12-18')
            ->assertJsonPath('data.0.total', '80.00')
            ->assertJsonPath('data.0.lines_count', 2)
            ->assertJsonPath('data.0.user.name', $this->admin->name)
            ->assertJsonMissingPath('data.0.lines')
            ->assertJsonPath('data.1.id', $older);
    }

    public function test_the_list_filters_by_date(): void
    {
        $this->bareSheet('2026-12-15');
        $mid = $this->bareSheet('2026-12-17');
        $this->bareSheet('2026-12-19');

        $this->list(['date_exact' => '2026-12-17'])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mid->id);
        $this->list(['date_from' => '2026-12-16', 'date_to' => '2026-12-19'])
            ->assertOk()->assertJsonCount(2, 'data');
        $this->list(['date_exact' => '17-12-2026'])
            ->assertStatus(422)->assertJsonValidationErrors('date_exact');
    }

    public function test_the_list_shows_ten_sheets_per_page(): void
    {
        foreach (range(1, 11) as $day) {
            $this->bareSheet(sprintf('2026-12-%02d', $day));
        }

        $this->list()->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 11);
        $this->list(['page' => 2])->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sheet_date', '2026-12-01');
    }

    // ── Who sees what ──

    public function test_only_the_owner_sees_supplier_sheets(): void
    {
        $id = $this->saveSheet([$this->line($this->delta, 100)]);

        foreach (['store_manager', 'store_staff'] as $role) {
            $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => $role, 'store_id' => $this->store->id]);

            $this->list(user: $user)->assertForbidden();
            $this->show($id, $user)->assertForbidden();
        }
    }

    public function test_another_shops_sheet_is_not_found(): void
    {
        $foreign = $this->bareSheet('2026-12-18', Tenant::factory()->create());

        $this->show($foreign->id)->assertNotFound();
        $this->list()->assertOk()->assertJsonCount(0, 'data');
    }

    // ── One sheet ──

    public function test_a_sheet_shows_each_line_with_the_purchases_it_paid(): void
    {
        $first  = $this->purchase($this->delta, 200);
        $second = $this->purchase($this->delta, 150);
        $id     = $this->saveSheet([$this->line($this->delta, 500), $this->line($this->nile, 80, 'instapay')], '2026-12-18');

        $this->show($id)
            ->assertOk()
            ->assertJsonPath('data.sheet_date', '2026-12-18')
            ->assertJsonPath('data.total', '580.00')
            ->assertJsonPath('data.user.name', $this->admin->name)
            ->assertJsonPath('data.lines.*.position', [1, 2])
            ->assertJsonPath('data.lines.*.supplier.name', [$this->delta->name, $this->nile->name])
            ->assertJsonPath('data.lines.*.receipt.amount', ['500.00', '80.00'])
            ->assertJsonPath('data.lines.*.receipt.credit_amount', ['150.00', '80.00'])
            ->assertJsonPath('data.lines.*.receipt.method', ['cash', 'instapay'])
            ->assertJsonPath('data.lines.*.receipt.reversed_amount', ['0.00', '0.00'])
            ->assertJsonPath('data.lines.*.receipt.can_edit', [true, true])
            ->assertJsonPath('data.lines.*.receipt.edit_blocked', [null, null])
            ->assertJsonPath('data.lines.*.receipt.edited', [null, null])
            ->assertJsonPath('data.lines.0.receipt.purchases.*.purchase_order_id', [$first, $second])
            ->assertJsonPath('data.lines.0.receipt.purchases.*.amount', ['200.00', '150.00'])
            ->assertJsonCount(0, 'data.lines.1.receipt.purchases');
    }

    public function test_opening_a_long_sheet_takes_no_more_queries_than_a_short_one(): void
    {
        $sheetOf = function (int $lines): int {
            $suppliers = Supplier::factory()->count($lines)->create(['tenant_id' => $this->tenant->id]);
            $suppliers->each(fn (Supplier $supplier) => $this->purchase($supplier, 40));
            $id = $this->saveSheet($suppliers->map(fn (Supplier $supplier) => $this->line($supplier, 50))->all());
            $this->correct($this->receiptOn($id, 1), 45)->assertOk();
            foreach (range(2, $lines) as $position) {
                $this->cancel($this->receiptOn($id, $position))->assertOk();
            }

            return $id;
        };

        $this->assertSame($this->queriesFor($sheetOf(2)), $this->queriesFor($sheetOf(6)));
    }

    private function queriesFor(int $id): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->show($id)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    // ── Corrections ──

    public function test_a_correction_moves_its_line_and_the_total(): void
    {
        $purchase = $this->purchase($this->delta, 300);
        $id       = $this->saveSheet([$this->line($this->delta, 300), $this->line($this->nile, 150)]);
        $old      = $this->receiptOn($id, 1);

        $new = $this->correct($old, 250, 'instapay')->assertOk()->json('data.id');

        $this->assertNotSame($old, $new);
        $this->show($id)
            ->assertOk()
            ->assertJsonPath('data.total', '400.00')
            ->assertJsonCount(2, 'data.lines')
            ->assertJsonPath('data.lines.0.position', 1)
            ->assertJsonPath('data.lines.0.supplier.id', $this->delta->id)
            ->assertJsonPath('data.lines.0.receipt.id', $new)
            ->assertJsonPath('data.lines.0.receipt.amount', '250.00')
            ->assertJsonPath('data.lines.0.receipt.method', 'instapay')
            ->assertJsonPath('data.lines.0.receipt.purchases.*.purchase_order_id', [$purchase])
            ->assertJsonPath('data.lines.0.receipt.purchases.0.amount', '250.00')
            ->assertJsonPath('data.lines.0.receipt.edited.amount', '300.00')
            ->assertJsonPath('data.lines.0.receipt.edited.method', 'cash')
            ->assertJsonPath('data.lines.0.receipt.edited.by', $this->admin->name)
            ->assertJsonPath('data.lines.1.receipt.edited', null);
        $this->list()->assertJsonPath('data.0.total', '400.00');
        $this->assertEquals(50, $this->balance($this->delta));

        $this->correct($new, 320.50)->assertOk();

        $this->show($id)
            ->assertJsonPath('data.total', '470.50')
            ->assertJsonPath('data.lines.0.receipt.credit_amount', '20.50')
            ->assertJsonPath('data.lines.0.receipt.edited.amount', '250.00');
        $this->assertDatabaseCount('supplier_sheet_lines', 2);
    }

    public function test_changing_only_the_method_keeps_the_total(): void
    {
        $id  = $this->saveSheet([$this->line($this->delta, 300)]);
        $new = $this->correct($this->receiptOn($id, 1), 300, 'check')->assertOk()->json('data.id');

        $this->show($id)
            ->assertJsonPath('data.total', '300.00')
            ->assertJsonPath('data.lines.0.receipt.id', $new)
            ->assertJsonPath('data.lines.0.receipt.method', 'check');
    }

    public function test_a_correction_sent_twice_moves_the_total_once(): void
    {
        $id  = $this->saveSheet([$this->line($this->delta, 300)]);
        $old = $this->receiptOn($id, 1);

        $this->correct($old, 250)->assertOk();
        $this->correct($old, 250)->assertOk();

        $this->show($id)->assertJsonPath('data.total', '250.00');
    }

    public function test_correcting_a_single_payment_touches_no_sheet(): void
    {
        $id = $this->saveSheet([$this->line($this->delta, 300)]);
        $this->postJson('/api/supplier-payments', $this->line($this->delta, 100))->assertCreated();

        $this->correct(SupplierReceipt::latest('id')->first()->id, 60)->assertOk();

        $this->show($id)->assertJsonPath('data.total', '300.00')->assertJsonPath('data.lines.0.receipt.amount', '300.00');
    }

    public function test_a_correction_that_fails_leaves_the_sheet_as_it_was(): void
    {
        $id  = $this->saveSheet([$this->line($this->delta, 300)]);
        $old = $this->receiptOn($id, 1);
        AuditLog::creating(fn () => throw new RuntimeException('Failed on purpose'));

        $this->correct($old, 250)->assertStatus(500);

        $this->assertSame($old, $this->receiptOn($id, 1));
        $this->show($id)->assertJsonPath('data.total', '300.00')->assertJsonPath('data.lines.0.receipt.amount', '300.00');
    }

    public function test_a_retry_of_the_sheet_after_a_correction_returns_it_corrected(): void
    {
        $send = fn () => $this->actingAs($this->admin)->withHeaders(['Idempotency-Key' => 'sheet-1'])
            ->postJson('/api/supplier-sheets', ['lines' => [$this->line($this->delta, 300)]])->assertCreated();
        $id = $send()->json('data.id');
        $this->correct($this->receiptOn($id, 1), 250)->assertOk();

        $send()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.total', '250.00')
            ->assertJsonPath('data.lines.0.receipt.amount', '250.00');

        $this->assertEquals(-250, $this->balance($this->delta));
    }

    // ── Cancelled payments ──

    public function test_a_cancelled_payment_stays_on_the_sheet_but_leaves_its_total(): void
    {
        $this->purchase($this->delta, 200);
        $id = $this->saveSheet([$this->line($this->delta, 500), $this->line($this->nile, 80)]);

        $this->cancel($this->receiptOn($id, 1))->assertOk();
        $this->cancel($this->receiptOn($id, 1))->assertOk();

        $this->show($id)
            ->assertOk()
            ->assertJsonPath('data.total', '80.00')
            ->assertJsonPath('data.lines.*.receipt.amount', ['500.00', '80.00'])
            ->assertJsonPath('data.lines.*.receipt.reversed_amount', ['500.00', '0.00'])
            ->assertJsonPath('data.lines.*.receipt.edit_blocked', ['reversed', null]);
        $this->list()->assertJsonPath('data.0.total', '80.00')->assertJsonPath('data.0.lines_count', 1);

        $this->cancel($this->receiptOn($id, 2))->assertOk();
        $this->show($id)->assertJsonPath('data.total', '0.00')->assertJsonCount(2, 'data.lines');
        $this->list()->assertJsonPath('data.0.total', '0.00')->assertJsonPath('data.0.lines_count', 0);
    }

    public function test_a_cancelled_payment_still_says_where_its_money_had_gone(): void
    {
        $first  = $this->purchase($this->delta, 200);
        $second = $this->purchase($this->delta, 150);
        $id     = $this->saveSheet([$this->line($this->delta, 500), $this->line($this->nile, 80)]);
        $number = DB::table('purchase_orders')->where('id', $first)->value('invoice_number');

        $this->cancel($this->receiptOn($id, 1))->assertOk();
        $this->deleteJson("/api/purchase-orders/{$first}")->assertSuccessful();

        $this->show($id)
            ->assertOk()
            ->assertJsonPath('data.lines.0.receipt.purchases.*.purchase_order_id', [$first, $second])
            ->assertJsonPath('data.lines.0.receipt.purchases.0.invoice_number', $number)
            ->assertJsonPath('data.lines.0.receipt.purchases.*.amount', ['200.00', '150.00'])
            ->assertJsonPath('data.lines.0.receipt.purchases.*.cancelled', [true, true])
            ->assertJsonPath('data.lines.0.receipt.credit.amount', '150.00')
            ->assertJsonPath('data.lines.0.receipt.credit.cancelled', true)
            ->assertJsonPath('data.lines.1.receipt.credit.amount', '80.00')
            ->assertJsonPath('data.lines.1.receipt.credit.cancelled', false);
    }

    public function test_a_corrected_payment_leaves_the_total_with_its_new_amount(): void
    {
        $id = $this->saveSheet([$this->line($this->delta, 500), $this->line($this->nile, 80)]);
        $this->correct($this->receiptOn($id, 1), 300)->assertOk();

        $this->cancel($this->receiptOn($id, 1))->assertOk();

        $this->show($id)->assertJsonPath('data.total', '80.00');
    }

    public function test_a_refused_cancel_leaves_the_total(): void
    {
        $id = $this->saveSheet([$this->line($this->delta, 500), $this->line($this->nile, 80)]);
        $this->purchase($this->delta, 100);

        $this->cancel($this->receiptOn($id, 1))->assertStatus(422);

        $this->show($id)->assertJsonPath('data.total', '580.00');
    }

    public function test_cancelling_a_single_payment_touches_no_sheet(): void
    {
        $id = $this->saveSheet([$this->line($this->delta, 300)]);
        $this->postJson('/api/supplier-payments', $this->line($this->delta, 100))->assertCreated();

        $this->cancel(SupplierReceipt::latest('id')->first()->id)->assertOk();

        $this->show($id)->assertJsonPath('data.total', '300.00');
    }
}
