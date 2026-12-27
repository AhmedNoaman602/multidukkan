<?php

namespace Tests\Feature;

use App\Models\IdempotencyKey;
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
use App\Services\SupplierStatementService;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// Every payment to a supplier writes one receipt its pieces add up to, on the day it was paid,
// and a retried request is saved once. Clock frozen at 2026-12-19 12:00 local.
class SupplierReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Supplier $supplier;
    private Product $product;
    private User $admin;
    private Warehouse $shelf;
    private string $tz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tz = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $this->tz));

        $this->tenant   = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $this->tz)]);
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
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

    private function pay(float $amount, array $more = [], ?string $key = null, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)
            ->withHeaders(['Idempotency-Key' => $key ?? ''])
            ->postJson('/api/supplier-payments', $more + [
                'supplier_id' => $this->supplier->id,
                'amount'      => $amount,
                'method'      => 'cash',
            ]);
    }

    /** @return array<int, array{?int, float}> each piece as [purchase, amount], in the order saved */
    private function pieces(SupplierReceipt $receipt): array
    {
        return $receipt->payments()->get()->map(fn ($piece) => [$piece->purchase_order_id, (float) $piece->amount])->all();
    }

    private function balance(): float
    {
        return app(LedgerService::class)->getSupplierBalance($this->tenant->id, $this->supplier->id);
    }

    private function assertNothingSaved(): void
    {
        $this->assertSame(0, SupplierReceipt::count());
        $this->assertSame(0, SupplierPayment::withTrashed()->count());
        $this->assertSame(0, LedgerEntry::where('type', 'SUPPLIER_PAYMENT')->count());
        $this->assertSame(0, IdempotencyKey::count());
    }

    private function savedTimes(SupplierReceipt $receipt): array
    {
        return collect([$receipt->paid_at])
            ->concat($receipt->payments()->pluck('paid_at'))
            ->concat($receipt->ledgerEntries()->pluck('created_at'))
            ->map(fn ($at) => Carbon::parse($at)->format('Y-m-d H:i:s'))
            ->unique()->values()->all();
    }

    // ── One receipt per payment ──

    public function test_a_payment_split_over_two_purchases_is_one_receipt_its_pieces_add_up_to(): void
    {
        $first  = $this->purchase(200);
        $second = $this->purchase(250);

        $this->pay(500, ['method' => 'instapay'])->assertCreated();

        $receipt = SupplierReceipt::sole();
        $this->assertSame([[$first, 200.0], [$second, 250.0], [null, 50.0]], $this->pieces($receipt));
        $this->assertSame('500.00', $receipt->amount);
        $this->assertSame('instapay', $receipt->method);
        $this->assertSame(SupplierReceipt::SOURCE_BALANCE, $receipt->source);
        $this->assertSame($this->supplier->id, $receipt->supplier_id);
        $this->assertSame($this->admin->id, $receipt->user_id);
        $this->assertSame(['200.00', '250.00', '50.00'], $receipt->ledgerEntries()->pluck('amount')->all());
        $this->assertEquals(-50, $this->balance());
    }

    public function test_a_chosen_purchase_is_paid_first_and_the_receipt_remembers_it(): void
    {
        $older  = $this->purchase(200);
        $chosen = $this->purchase(250);

        $this->pay(300, ['purchase_order_id' => $chosen])->assertCreated();

        $receipt = SupplierReceipt::sole();
        $this->assertSame([[$chosen, 250.0], [$older, 50.0]], $this->pieces($receipt));
        $this->assertSame(SupplierReceipt::SOURCE_PURCHASE, $receipt->source);
        $this->assertEquals(150, $this->balance());
    }

    public function test_a_purchase_and_its_payment_in_the_same_second_keep_their_order(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 12:00:10.300000', $this->tz));
        $this->purchase(200);
        $this->travelTo(Carbon::parse('2026-12-19 12:00:10.800000', $this->tz));
        $this->pay(200)->assertCreated();

        $entries = LedgerEntry::where('supplier_id', $this->supplier->id)->orderBy('created_at')->get();
        $this->assertSame(['PURCHASE_CHARGE', 'SUPPLIER_PAYMENT'], $entries->pluck('type')->all());
        $this->assertSame(['10.300000', '10.800000'], $entries->map(fn ($entry) => $entry->created_at->format('s.u'))->all());
    }

    public function test_credit_spent_on_a_new_purchase_has_no_receipt(): void
    {
        $this->pay(300)->assertCreated();
        $purchase = $this->purchase(200);

        $this->assertSame(1, SupplierReceipt::count());
        $this->assertDatabaseHas('supplier_payments', [
            'purchase_order_id' => $purchase, 'method' => 'credit', 'amount' => 200, 'supplier_receipt_id' => null,
        ]);
    }

    public function test_reversing_one_piece_keeps_the_receipt_as_it_was_paid(): void
    {
        $this->purchase(200);
        $this->purchase(250);
        $this->pay(450)->assertCreated();
        $receipt = SupplierReceipt::sole();

        $this->actingAs($this->admin)->deleteJson("/api/supplier-payments/{$receipt->payments()->value('id')}")->assertOk();

        $this->assertSame('450.00', $receipt->fresh()->amount);
        $this->assertSame(2, SupplierPayment::withTrashed()->where('supplier_receipt_id', $receipt->id)->count());
        $this->assertEquals(200, $this->balance());
    }

    public function test_a_refused_payment_leaves_no_receipt_and_no_key(): void
    {
        $paid = $this->purchase(200);
        $this->pay(200, ['purchase_order_id' => $paid])->assertCreated();

        $this->pay(100, ['purchase_order_id' => $paid], 'refused-key')->assertStatus(422);

        $this->assertSame(1, SupplierReceipt::count());
        $this->assertSame(0, IdempotencyKey::count());
        $this->assertEquals(0, $this->balance());
    }

    public function test_only_the_owner_can_pay_a_supplier(): void
    {
        foreach (['store_manager', 'store_staff'] as $role) {
            $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => $role]);
            $this->pay(100, user: $user)->assertForbidden();
        }

        $this->assertNothingSaved();
    }

    // ── The day it was paid ──

    public function test_a_payment_for_yesterday_dates_every_row_at_the_end_of_that_day(): void
    {
        $this->purchase(200);

        $this->pay(500, ['paid_on' => '2026-12-18'])->assertCreated();

        $endOfYesterday = Carbon::parse('2026-12-18 23:59:59', $this->tz)->utc()->format('Y-m-d H:i:s');
        $receipt        = SupplierReceipt::sole();
        $this->assertSame(2, $receipt->payments()->count());
        $this->assertSame(2, $receipt->ledgerEntries()->count());
        $this->assertSame([$endOfYesterday], $this->savedTimes($receipt));
        $this->assertEquals(-300, $this->balance());
    }

    public function test_without_a_date_or_with_today_the_payment_is_dated_now(): void
    {
        $this->pay(100)->assertCreated();
        $this->pay(100, ['paid_on' => '2026-12-19'])->assertCreated();

        $this->assertSame(2, SupplierReceipt::count());
        foreach (SupplierReceipt::all() as $receipt) {
            $this->assertSame([now()->utc()->format('Y-m-d H:i:s')], $this->savedTimes($receipt));
        }
    }

    public function test_the_statement_shows_a_past_payment_on_its_day_and_still_adds_up(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 12:00:00', $this->tz));
        $this->purchase(500);
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $this->tz));
        $this->pay(200, ['paid_on' => '2026-12-17'])->assertCreated();

        $statements = app(SupplierStatementService::class);
        $whole      = $statements->forSupplier($this->tenant->id, $this->supplier->id, '2026-12-01', '2026-12-31');
        $today      = $statements->forSupplier($this->tenant->id, $this->supplier->id, '2026-12-19', '2026-12-19');

        $this->assertSame(['purchase', 'payment'], array_column($whole['rows'], 'kind'));
        $this->assertSame(['2026-12-16', '2026-12-17'], array_column($whole['rows'], 'date'));
        $this->assertEquals([0, 300], [$whole['opening'], $whole['closing']]);
        $this->assertSame([], $today['rows']);
        $this->assertEquals([300, 300], [$today['opening'], $today['closing']]);
        $this->assertEquals(300, $this->balance());
    }

    public function test_a_future_day_and_a_day_before_the_shop_started_are_refused(): void
    {
        foreach (['2026-12-20', '2026-09-30', '18/12/2026'] as $day) {
            $this->pay(100, ['paid_on' => $day])->assertStatus(422)->assertJsonValidationErrors('paid_on');
        }

        $this->assertNothingSaved();
    }

    public function test_the_payments_list_finds_a_payment_under_the_day_it_was_paid(): void
    {
        $this->pay(100, ['paid_on' => '2026-12-18'])->assertCreated();
        $this->pay(70)->assertCreated();

        $this->actingAs($this->admin)->getJson('/api/supplier-payments?date=2026-12-18')
            ->assertOk()->assertJsonPath('count', 1)->assertJsonPath('total', 100);
        $this->actingAs($this->admin)->getJson('/api/supplier-payments?date=2026-12-19')
            ->assertOk()->assertJsonPath('count', 1)->assertJsonPath('total', 70);
    }

    // ── A retried request ──

    public function test_a_retried_payment_is_saved_once_and_returns_the_original(): void
    {
        $this->purchase(200);

        $first = $this->pay(500, [], 'same-key')->assertCreated();
        $retry = $this->pay(500, [], 'same-key')->assertCreated();

        $this->assertSame(array_column($first->json('payments'), 'id'), array_column($retry->json('payments'), 'id'));
        $this->assertSame(1, SupplierReceipt::count());
        $this->assertSame(2, SupplierPayment::count());
        $this->assertSame(2, LedgerEntry::where('type', 'SUPPLIER_PAYMENT')->count());
        $this->assertEquals(-300, $this->balance());
    }

    public function test_the_same_key_with_other_details_is_refused(): void
    {
        $other = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->pay(500, [], 'same-key')->assertCreated();

        $this->pay(300, [], 'same-key')->assertStatus(409);
        $this->pay(500, ['method' => 'instapay'], 'same-key')->assertStatus(409);
        $this->pay(500, ['paid_on' => '2026-12-18'], 'same-key')->assertStatus(409);
        $this->pay(500, ['supplier_id' => $other->id], 'same-key')->assertStatus(409);

        $this->assertSame(1, SupplierReceipt::count());
        $this->assertSame(1, LedgerEntry::where('type', 'SUPPLIER_PAYMENT')->count());
        $this->assertEquals(-500, $this->balance());
    }

    public function test_two_payments_without_a_key_are_both_saved(): void
    {
        $this->pay(100)->assertCreated();
        $this->pay(100)->assertCreated();

        $this->assertSame(2, SupplierReceipt::count());
        $this->assertSame(0, IdempotencyKey::count());
        $this->assertEquals(-200, $this->balance());
    }

    public function test_a_malformed_key_is_refused_and_nothing_is_saved(): void
    {
        $this->pay(100, [], 'not a key!')->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        $this->assertNothingSaved();
    }
}
