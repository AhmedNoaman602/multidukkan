<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CustomerStatementService;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomerStatementTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Customer $customer;
    protected Product $product;
    protected User $user;
    protected LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 100]);
        $this->user     = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => null,
            'role'      => 'tenant_admin',
        ]);
        $warehouse = Warehouse::factory()->shelf()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
        ]);
        Inventory::factory()->create([
            'tenant_id'    => $this->tenant->id,
            'warehouse_id' => $warehouse->id,
            'product_id'   => $this->product->id,
            'quantity'     => 100,
        ]);
        $this->ledger = app(LedgerService::class);
    }

    private function enteredAt(string $cairoTime): void
    {
        $this->travelTo(Carbon::parse($cairoTime, 'Africa/Cairo'));
    }

    private function sell(int $quantity, string $orderDate): int
    {
        return $this->actingAs($this->user)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => $orderDate,
            'items'       => [['product_id' => $this->product->id, 'quantity' => $quantity]],
        ])->assertCreated()->json('id');
    }

    private function cancel(int $orderId, ?string $settlement = null): void
    {
        $this->actingAs($this->user)->postJson(
            "/api/orders/{$orderId}/cancel",
            $settlement === null ? [] : ['settlement' => $settlement]
        )->assertOk();
    }

    private function pay(float $amount): void
    {
        $this->actingAs($this->user)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id,
            'amount'      => $amount,
            'method'      => 'cash',
        ])->assertSuccessful();
    }

    private function payInvoice(int $orderId, float $amount, string $method = 'cash'): void
    {
        $this->actingAs($this->user)->postJson('/api/payments', [
            'order_id'    => $orderId,
            'customer_id' => $this->customer->id,
            'amount'      => $amount,
            'method'      => $method,
        ])->assertCreated();
    }

    private function giveBack(int $orderId, int $quantity, string $settlement): void
    {
        $line = Order::with('items')->findOrFail($orderId)->items->first();

        $this->actingAs($this->user)->postJson("/api/orders/{$orderId}/returns", [
            'items'      => [['order_item_id' => $line->id, 'quantity' => $quantity]],
            'settlement' => $settlement,
        ])->assertCreated();
    }

    private function invoice(int $orderId): string
    {
        return Order::withTrashed()->findOrFail($orderId)->invoice_number;
    }

    private function openingOn(string $date): float
    {
        return $this->ledger->balanceBefore($this->tenant->id, $this->customer->id, $date);
    }

    private function statement(string $from, string $to): array
    {
        $statement = app(CustomerStatementService::class)
            ->forCustomer($this->tenant->id, $this->customer->id, $from, $to);

        $this->assertAddsUp($statement, $to);

        return $statement;
    }

    private function assertAddsUp(array $statement, string $to): void
    {
        $sum = collect($statement['rows'])->sum(fn ($row) => $row['debit'] - $row['credit']);

        $this->assertEquals(round($statement['opening'] + $sum, 2), $statement['closing'], 'opening + rows = closing');
        $this->assertEquals($statement['closing'], collect($statement['rows'])->last()['balance'] ?? $statement['opening']);
        $this->assertEquals(
            $this->openingOn(Carbon::parse($to)->addDay()->toDateString()),
            $statement['closing'],
            'closing = balance at the start of the next day',
        );
    }

    private function rows(array $statement): array
    {
        return array_map(
            fn ($row) => [$row['date'], $row['kind'], $row['document'], $row['method'], $row['debit'], $row['credit'], $row['balance']],
            $statement['rows'],
        );
    }

    public function test_a_backdated_invoice_counts_from_its_invoice_date_and_a_payment_from_its_entry_date(): void
    {
        $this->enteredAt('2026-12-05 12:00');
        $this->sell(5, '2026-11-28');
        $this->pay(200);

        $this->assertEquals(0, $this->openingOn('2026-11-28'));
        $this->assertEquals(500, $this->openingOn('2026-12-01'));
        $this->assertEquals(500, $this->openingOn('2026-12-05'));
        $this->assertEquals(300, $this->openingOn('2026-12-06'));
        $this->assertEquals(
            $this->ledger->getBalance($this->tenant->id, $this->customer->id),
            $this->openingOn('2026-12-06'),
        );
    }

    public function test_a_payment_entered_just_after_midnight_belongs_to_the_shops_day_not_the_utc_day(): void
    {
        $this->enteredAt('2026-11-20 12:00');
        $this->sell(5, '2026-11-20');

        $this->enteredAt('2026-12-01 00:30');
        $this->pay(200);

        $this->assertEquals(500, $this->openingOn('2026-12-01'));
        $this->assertEquals(300, $this->openingOn('2026-12-02'));
    }

    public function test_a_backdated_invoice_cancelled_later_is_in_the_opening_balance_until_the_cancel_day(): void
    {
        $this->enteredAt('2026-12-05 12:00');
        $orderId = $this->sell(5, '2026-11-28');
        $this->cancel($orderId);

        $this->assertEquals(500, $this->openingOn('2026-12-01'));
        $this->assertEquals(0, $this->openingOn('2026-12-06'));
        $this->assertEquals(0, $this->ledger->getBalance($this->tenant->id, $this->customer->id));
    }

    public function test_a_paid_invoice_cancelled_with_a_cash_refund_nets_to_zero(): void
    {
        $this->enteredAt('2026-12-03 12:00');
        $orderId = $this->sell(5, '2026-12-03');
        $this->pay(500);

        $this->enteredAt('2026-12-05 12:00');
        $this->cancel($orderId, 'cash');

        $this->assertEquals(0, $this->openingOn('2026-12-04'));
        $this->assertEquals(0, $this->openingOn('2026-12-06'));
    }

    // ─── Statement rows ─────────────────────────────────────────────────────

    public function test_the_statement_lists_sales_and_payments_with_a_running_balance(): void
    {
        $this->enteredAt('2026-11-20 12:00');
        $this->sell(1, '2026-11-20');

        $this->enteredAt('2026-12-03 12:00');
        $sale = $this->sell(5, '2026-12-03');

        $this->enteredAt('2026-12-04 12:00');
        $this->payInvoice($sale, 200, 'vodafone_cash');

        $statement = $this->statement('2026-12-01', '2026-12-31');

        $this->assertEquals(100, $statement['opening']);
        $this->assertEquals([
            ['2026-12-03', 'sale',    $this->invoice($sale), null,            500, 0,   600],
            ['2026-12-04', 'payment', $this->invoice($sale), 'vodafone_cash', 0,   200, 400],
        ], $this->rows($statement));
    }

    public function test_a_payment_above_the_invoice_is_one_row_with_the_full_amount(): void
    {
        $this->enteredAt('2026-12-03 12:00');
        $sale = $this->sell(5, '2026-12-03');
        $this->payInvoice($sale, 700);

        $this->assertEquals([
            ['2026-12-03', 'sale',    $this->invoice($sale), null,   500, 0,   500],
            ['2026-12-03', 'payment', $this->invoice($sale), 'cash', 0,   700, -200],
        ], $this->rows($this->statement('2026-12-01', '2026-12-31')));
    }

    public function test_an_invoice_paid_from_store_credit_shows_a_note_that_moves_no_balance(): void
    {
        $this->enteredAt('2026-12-02 12:00');
        $this->pay(300);

        $this->enteredAt('2026-12-03 12:00');
        $sale = $this->sell(2, '2026-12-03');

        $statement = $this->statement('2026-12-01', '2026-12-31');

        $this->assertEquals([
            ['2026-12-02', 'payment',          null,                  null, 0,   300, -300],
            ['2026-12-03', 'sale',             $this->invoice($sale), null, 200, 0,   -100],
            ['2026-12-03', 'paid_from_credit', $this->invoice($sale), null, 0,   0,   -100],
        ], $this->rows($statement));
        $this->assertEquals(200, $statement['rows'][2]['amount']);
        $this->assertNull($statement['rows'][1]['amount']);
    }

    public function test_a_store_credit_pair_split_by_midnight_shows_each_half_on_its_own_day(): void
    {
        $this->enteredAt('2026-12-02 12:00');
        $this->pay(300);

        $this->enteredAt('2026-12-03 12:00');
        $sale = $this->sell(2, '2026-12-03');

        DB::table('ledger_entries')
            ->where('type', 'PAYMENT')
            ->whereIn('reference_id', DB::table('payments')->where('method', 'credit')->pluck('id'))
            ->update(['created_at' => '2026-12-02 21:59:59.999999']);

        $this->assertEquals([
            ['2026-12-02', 'payment',     null,                  null, 0, 300, -300],
            ['2026-12-02', 'credit_used', $this->invoice($sale), null, 0, 200, -500],
        ], $this->rows($this->statement('2026-12-02', '2026-12-02')));

        $day3 = $this->statement('2026-12-03', '2026-12-31');
        $this->assertEquals(-500, $day3['opening']);
        $this->assertEquals([
            ['2026-12-03', 'sale',        $this->invoice($sale), null, 200, 0, -300],
            ['2026-12-03', 'credit_used', $this->invoice($sale), null, 200, 0, -100],
        ], $this->rows($day3));
    }

    public function test_a_cancel_is_one_row_for_the_invoice_total_and_the_cash_back_is_its_own_row(): void
    {
        $this->enteredAt('2026-12-03 12:00');
        $sale = $this->sell(5, '2026-12-03');
        $this->payInvoice($sale, 200);

        $this->enteredAt('2026-12-05 12:00');
        $this->cancel($sale, 'cash');

        $invoice = $this->invoice($sale);
        $this->assertEquals([
            ['2026-12-03', 'sale',    $invoice, null,   500, 0,   500],
            ['2026-12-03', 'payment', $invoice, 'cash', 0,   200, 300],
            ['2026-12-05', 'cancel',  $invoice, null,   0,   500, -200],
            ['2026-12-05', 'payout',  $invoice, null,   200, 0,   0],
        ], $this->rows($this->statement('2026-12-01', '2026-12-31')));
    }

    public function test_a_return_is_one_row_for_its_value_and_the_cash_paid_out_is_its_own_row(): void
    {
        $this->enteredAt('2026-12-03 12:00');
        $sale = $this->sell(5, '2026-12-03');
        $this->payInvoice($sale, 400);

        $this->enteredAt('2026-12-06 12:00');
        $this->giveBack($sale, 2, 'cash');

        $invoice = $this->invoice($sale);
        $return  = DB::table('customer_returns')->value('return_number');
        $this->assertEquals([
            ['2026-12-03', 'sale',    $invoice, null,   500, 0,   500],
            ['2026-12-03', 'payment', $invoice, 'cash', 0,   400, 100],
            ['2026-12-06', 'return',  $return,  null,   0,   200, -100],
            ['2026-12-06', 'payout',  $return,  null,   100, 0,   0],
        ], $this->rows($this->statement('2026-12-01', '2026-12-31')));
    }

    public function test_an_auto_payment_shows_one_row_per_invoice_and_one_for_the_leftover(): void
    {
        $this->enteredAt('2026-12-03 12:00');
        $first  = $this->sell(3, '2026-12-03');
        $second = $this->sell(2, '2026-12-03');

        $this->enteredAt('2026-12-04 12:00');
        $this->pay(600);

        $this->assertEquals([
            ['2026-12-03', 'sale',    $this->invoice($first),  null,   300, 0,   300],
            ['2026-12-03', 'sale',    $this->invoice($second), null,   200, 0,   500],
            ['2026-12-04', 'payment', $this->invoice($first),  'cash', 0,   300, 200],
            ['2026-12-04', 'payment', $this->invoice($second), 'cash', 0,   200, 0],
            ['2026-12-04', 'payment', null,                    null,   0,   100, -100],
        ], $this->rows($this->statement('2026-12-01', '2026-12-31')));
    }

    public function test_a_backdated_sale_is_listed_on_its_invoice_date_and_rows_outside_the_period_are_left_out(): void
    {
        $this->enteredAt('2026-12-05 12:00');
        $sale = $this->sell(5, '2026-11-28');
        $this->pay(200);

        $this->assertEquals([
            ['2026-11-28', 'sale', $this->invoice($sale), null, 500, 0, 500],
        ], $this->rows($this->statement('2026-11-01', '2026-11-30')));

        $december = $this->statement('2026-12-01', '2026-12-31');
        $this->assertEquals(500, $december['opening']);
        $this->assertEquals([
            ['2026-12-05', 'payment', $this->invoice($sale), 'cash', 0, 200, 300],
        ], $this->rows($december));
    }

    public function test_the_summary_totals_each_kind_of_row(): void
    {
        $this->enteredAt('2026-12-03 12:00');
        $sale = $this->sell(5, '2026-12-03');
        $this->payInvoice($sale, 400);
        $cancelled = $this->sell(1, '2026-12-03');

        $this->enteredAt('2026-12-06 12:00');
        $this->cancel($cancelled);
        $this->giveBack($sale, 2, 'cash');

        $this->assertEquals([
            'opening'        => 0,
            'opening_credit' => 0,
            'sales'     => 600,
            'cancelled' => 100,
            'returns'   => 200,
            'received'  => 400,
            'paid_out'  => 100,
        ], $this->statement('2026-12-01', '2026-12-31')['summary']);
    }
}
