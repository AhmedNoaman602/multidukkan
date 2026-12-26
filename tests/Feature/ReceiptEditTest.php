<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CashSheet;
use App\Models\CashSheetLine;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\Inventory;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

// Correcting the money a customer handed over: the old receipt is undone, the new amount is split
// again. Clock frozen at 2026-12-19 12:00 shop time.
class ReceiptEditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private User $editor;
    private Store $store;
    private Customer $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $timezone = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $timezone));

        $this->tenant   = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $timezone)]);
        $this->admin    = $this->user('tenant_admin');
        $this->editor   = $this->user('tenant_admin');
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 100]);

        $shelf = Warehouse::factory()->shelf()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
        ]);
        Inventory::factory()->create([
            'tenant_id'    => $this->tenant->id,
            'warehouse_id' => $shelf->id,
            'product_id'   => $this->product->id,
            'quantity'     => 100,
        ]);
    }

    private function user(string $role, ?int $storeId = null): User
    {
        return User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => $role, 'store_id' => $storeId]);
    }

    private function invoice(float $total, ?Customer $customer = null, ?string $createdAt = null): Order
    {
        $customer ??= $this->customer;

        $order = Order::factory()->create([
            'tenant_id'      => $this->tenant->id,
            'store_id'       => $this->store->id,
            'customer_id'    => $customer->id,
            'invoice_number' => 'INV-T'.(Order::withTrashed()->count() + 1),
            'total'          => $total,
        ] + ($createdAt === null ? [] : ['created_at' => $createdAt]));

        app(LedgerService::class)->chargeOrder([
            'tenant_id'      => $this->tenant->id,
            'customer_id'    => $customer->id,
            'store_id'       => $this->store->id,
            'order_id'       => $order->id,
            'amount'         => $total,
            'invoice_number' => $order->invoice_number,
            'user_id'        => $this->admin->id,
        ]);

        return $order;
    }

    private function sell(int $quantity, array $data = []): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', $data + [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => '2026-12-19',
            'items'       => [['product_id' => $this->product->id, 'quantity' => $quantity]],
        ])->assertCreated()->json('id');

        return Order::findOrFail($id);
    }

    private function pay(float $amount, array $data = [], ?User $as = null): CustomerReceipt
    {
        $this->actingAs($as ?? $this->admin)->postJson('/api/payments/auto', $data + [
            'customer_id' => $this->customer->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertCreated();

        return CustomerReceipt::latest('id')->first();
    }

    private function payInvoice(Order $order, float $amount): CustomerReceipt
    {
        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $order->id, 'customer_id' => $order->customer_id, 'amount' => $amount, 'method' => 'cash',
        ])->assertCreated();

        return CustomerReceipt::latest('id')->first();
    }

    private function edit(CustomerReceipt $receipt, array $data, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->editor)
            ->patchJson("/api/receipts/{$receipt->id}", $data + ['method' => $receipt->method]);
    }

    /** The receipt that took the place of this one. */
    private function newReceipt(CustomerReceipt $old): CustomerReceipt
    {
        return CustomerReceipt::where('replaces_receipt_id', $old->id)->sole();
    }

    private function balance(?Customer $customer = null): float
    {
        return app(LedgerService::class)->getBalance($this->tenant->id, ($customer ?? $this->customer)->id);
    }

    /** @param array<int, float> $pieces order id => amount, in the order they were paid */
    private function assertReceiptIs(CustomerReceipt $receipt, float $amount, array $pieces, float $credit): void
    {
        $receipt  = $receipt->fresh();
        $payments = $receipt->payments;
        $rows     = $receipt->ledgerEntries;

        $this->assertEquals($amount, $receipt->amount);
        $this->assertEquals($credit, $receipt->credit_amount);
        $this->assertSame(array_keys($pieces), $payments->pluck('order_id')->all());
        $this->assertEquals(array_values($pieces), $payments->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->assertEqualsWithDelta($amount, array_sum($pieces) + $credit, 0.001);

        $this->assertEquals(array_values($pieces), $rows->where('type', 'PAYMENT')->pluck('amount')->map(fn ($a) => (float) $a)->values()->all());
        $this->assertEquals($credit > 0 ? [$credit] : [], $rows->where('type', 'CREDIT_APPLY')->pluck('amount')->map(fn ($a) => (float) $a)->values()->all());

        $paidAt = $receipt->paid_at->format('Y-m-d H:i:s');
        foreach ($payments as $payment) {
            $this->assertSame($receipt->method, $payment->method);
            $this->assertSame($receipt->payment_reference, $payment->payment_reference);
            $this->assertTrue($payment->counts_as_cash);
            $this->assertSame($paidAt, Carbon::parse($payment->paid_at)->format('Y-m-d H:i:s'));
        }
        foreach ($rows as $row) {
            $this->assertSame($paidAt, $row->created_at->format('Y-m-d H:i:s'));
        }
    }

    private function moneyTables(): array
    {
        return collect(['customer_receipts', 'payments', 'ledger_entries', 'cash_sheets', 'cash_sheet_lines', 'audit_logs'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])
            ->all();
    }

    private function assertRefused(CustomerReceipt $receipt, array $data, int $status, ?string $message = null, ?User $as = null): void
    {
        $before = $this->moneyTables();

        $response = $this->edit($receipt, $data, $as)->assertStatus($status);
        if ($message !== null) {
            $response->assertJsonPath('message', $message);
        }

        $this->assertSame($before, $this->moneyTables());
    }

    private function statement(Customer $customer, string $from = '2026-12-01', string $to = '2026-12-31'): array
    {
        return $this->actingAs($this->admin)
            ->getJson("/api/customers/{$customer->id}/statement?from={$from}&to={$to}")
            ->assertOk()->json('data');
    }

    /** What the owner sees for a customer, without the names and numbers that differ between two of them. */
    private function accountOf(Customer $customer): array
    {
        $statement = $this->statement($customer);

        return [
            'balance'  => $this->balance($customer),
            'invoices' => Order::where('customer_id', $customer->id)->orderBy('id')->get()
                ->map(fn (Order $order) => round($order->total - $order->payments()->sum('amount'), 2))->all(),
            'rows'     => collect($statement['rows'])->map(fn (array $row) => Arr::except($row, 'document'))->all(),
            'totals'   => $statement['totals'],
            'closing'  => $statement['closing'],
        ];
    }

    // ── The result is what paying the right amount would have given ──

    public static function corrections(): array
    {
        return [
            'balance page, lowered'   => ['balance', 600, 400],
            'balance page, raised'    => ['balance', 150, 600],
            'cash sheet, lowered'     => ['sheet', 600, 400],
            'cash sheet, raised'      => ['sheet', 150, 600],
            'chosen invoice, lowered' => ['invoice', 600, 400],
            'chosen invoice, raised'  => ['invoice', 150, 600],
        ];
    }

    #[DataProvider('corrections')]
    public function test_a_corrected_payment_equals_one_that_was_right_from_the_start(string $source, float $wrong, float $right): void
    {
        $collected = fn () => $this->getJson('/api/reports/daily?from=2026-12-19&to=2026-12-19')->assertOk()->json('summary.net_cash');

        // Two invoices, 200 and 300; the chosen one is the newer.
        $payFrom = function (Customer $customer, float $amount) use ($source): CustomerReceipt {
            $this->sell(2, ['customer_id' => $customer->id]);
            $newer = $this->sell(3, ['customer_id' => $customer->id]);

            if ($source === 'invoice') {
                return $this->payInvoice($newer, $amount);
            }
            if ($source === 'balance') {
                return $this->pay($amount, ['customer_id' => $customer->id]);
            }

            $this->actingAs($this->admin)->postJson('/api/cash-sheets', ['lines' => [
                ['customer_id' => $customer->id, 'amount' => $amount, 'method' => 'cash'],
            ]])->assertCreated();

            return CustomerReceipt::latest('id')->first();
        };

        $corrected = $this->customer;
        $old       = $payFrom($corrected, $wrong);
        $this->assertSame($source, $old->source);
        $this->edit($old, ['amount' => $right])->assertOk();
        $cashAfterCorrection = $collected();

        $rightAway = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $payFrom($rightAway, $right);

        $this->assertEquals($this->accountOf($rightAway), $this->accountOf($corrected));
        $this->assertEquals(500 - $right, $this->balance($corrected));
        $this->assertEquals(500 - $right, $this->accountOf($corrected)['closing']);
        $this->assertEquals($collected(), 2 * $cashAfterCorrection);
        $this->assertCount($source === 'sheet' ? 1 : 0, CashSheet::pluck('total')->unique());
    }

    // ── A new amount ──

    public function test_lowering_a_payment_splits_the_new_amount_and_hides_the_old_one(): void
    {
        $first  = $this->invoice(200);
        $second = $this->invoice(250);
        $old    = $this->pay(500, ['payment_reference' => 'REF-7']);
        $pieces = $old->payments->pluck('id')->all();
        $this->assertEquals(-50, $this->balance());

        $response = $this->edit($old, ['amount' => 300])->assertOk();

        $new = $this->newReceipt($old);
        $this->assertReceiptIs($new, 300, [$first->id => 200, $second->id => 100], 0);
        $this->assertEquals(150, $this->balance());
        $this->assertSame([$second->id], Order::whereUnpaid()->pluck('id')->all());

        $this->assertSame('REF-7', $new->payment_reference);
        $this->assertSame($old->source, $new->source);
        $this->assertSame($old->store_id, $new->store_id);
        $this->assertSame($old->customer_id, $new->customer_id);
        $this->assertSame($this->editor->id, $new->user_id);

        $this->assertSoftDeleted('customer_receipts', ['id' => $old->id, 'amount' => 500, 'credit_amount' => 50]);
        foreach ($pieces as $id) {
            $this->assertSoftDeleted('payments', ['id' => $id]);
        }

        $reversal = LedgerEntry::where('type', 'RECEIPT_REVERSAL')->sole();
        $this->assertEquals(500, $reversal->amount);
        $this->assertSame($old->id, $reversal->receipt_id);
        $this->assertSame($this->editor->id, $reversal->user_id);
        $this->assertSame($old->paid_at->format('Y-m-d H:i:s'), $reversal->created_at->format('Y-m-d H:i:s'));

        $response->assertJsonPath('data.id', $new->id)
            ->assertJsonPath('data.amount', '300.00')
            ->assertJsonPath('data.credit_amount', '0.00')
            ->assertJsonPath('data.replaces_receipt_id', $old->id)
            ->assertJsonPath('data.invoices.0.invoice_number', $first->invoice_number)
            ->assertJsonPath('data.invoices.1.amount', '100.00');
    }

    public function test_raising_a_payment_reaches_the_next_invoice_and_then_becomes_credit(): void
    {
        $first  = $this->invoice(200);
        $second = $this->invoice(250);
        $old    = $this->pay(150);

        $this->edit($old, ['amount' => 500])->assertOk();

        $this->assertReceiptIs($this->newReceipt($old), 500, [$first->id => 200, $second->id => 250], 50);
        $this->assertEquals(-50, $this->balance());
    }

    public function test_money_kept_only_as_credit_can_be_corrected(): void
    {
        $old = $this->pay(80);

        $this->edit($old, ['amount' => 30])->assertOk();

        $this->assertReceiptIs($this->newReceipt($old), 30, [], 30);
        $this->assertEquals(-30, $this->balance());
    }

    public function test_a_correction_stays_on_the_day_the_money_came_in(): void
    {
        $order = $this->invoice(300);
        $old   = $this->pay(300, ['paid_on' => '2026-12-18']);

        $this->edit($old, ['amount' => 120])->assertOk();

        $new = $this->newReceipt($old);
        $this->assertTrue($old->paid_at->equalTo($new->paid_at));
        $this->assertReceiptIs($new, 120, [$order->id => 120], 0);

        $collected = fn (string $day) => $this->getJson("/api/reports/daily?from={$day}&to={$day}")->assertOk()->json('summary.net_cash');
        $this->assertEquals(120, $collected('2026-12-18'));
        $this->assertEquals(0, $collected('2026-12-19'));
    }

    public function test_a_corrected_payment_can_be_corrected_again(): void
    {
        $order  = $this->invoice(300);
        $first  = $this->pay(300);
        $this->edit($first, ['amount' => 200])->assertOk();
        $second = $this->newReceipt($first);

        $this->edit($second, ['amount' => 250])->assertOk();

        $this->assertReceiptIs($this->newReceipt($second), 250, [$order->id => 250], 0);
        $this->assertEquals(50, $this->balance());
        $this->assertSame(1, CustomerReceipt::count());
    }

    // ── Only the method or the reference ──

    public function test_changing_only_the_method_moves_no_money_between_invoices(): void
    {
        $paid = $this->invoice(200);
        $old  = $this->pay(150);
        $this->invoice(100, createdAt: '2026-12-01 10:00:00');

        $this->edit($old, ['amount' => 150, 'method' => 'instapay'])->assertOk();

        $new = $this->newReceipt($old);
        $this->assertSame('instapay', $new->method);
        $this->assertReceiptIs($new, 150, [$paid->id => 150], 0);
        $this->assertEquals(150, $this->balance());
    }

    public function test_changing_only_the_method_keeps_credit_that_was_used(): void
    {
        $order = $this->invoice(100);
        $old   = $this->pay(150);
        $this->sell(1);

        $this->edit($old, ['amount' => 150, 'method' => 'instapay'])->assertOk();

        $this->assertReceiptIs($this->newReceipt($old), 150, [$order->id => 100], 50);
        $this->assertEquals(50, $this->balance());
    }

    public function test_the_reference_changes_only_when_it_is_sent(): void
    {
        $this->invoice(200);
        $first = $this->pay(150, ['payment_reference' => 'REF-1']);

        $this->edit($first, ['amount' => 150, 'payment_reference' => 'REF-2'])->assertOk();
        $second = $this->newReceipt($first);
        $this->assertSame('REF-2', $second->payment_reference);

        $this->edit($second, ['amount' => 100])->assertOk();
        $third = $this->newReceipt($second);
        $this->assertSame('REF-2', $third->payment_reference);

        $this->edit($third, ['amount' => 100, 'payment_reference' => null])->assertOk();
        $this->assertNull($this->newReceipt($third)->payment_reference);
    }

    public function test_saving_without_a_change_writes_nothing(): void
    {
        $this->invoice(200);
        $receipt = $this->pay(150, ['payment_reference' => 'REF-1']);
        $before  = $this->moneyTables();

        $this->edit($receipt, ['amount' => 150])->assertOk()->assertJsonPath('data.id', $receipt->id);

        $this->assertSame($before, $this->moneyTables());
    }

    // ── Each way of taking money keeps its own split ──

    public function test_a_payment_for_a_chosen_invoice_still_pays_that_invoice_first(): void
    {
        $older  = $this->invoice(200);
        $chosen = $this->invoice(250);
        $old    = $this->payInvoice($chosen, 100);

        $this->edit($old, ['amount' => 300])->assertOk();
        $second = $this->newReceipt($old);
        $this->assertReceiptIs($second, 300, [$chosen->id => 250, $older->id => 50], 0);

        $this->edit($second, ['amount' => 500])->assertOk();
        $third = $this->newReceipt($second);
        $this->assertReceiptIs($third, 500, [$chosen->id => 250, $older->id => 200], 50);

        // The rest belongs to the chosen invoice's payment, so the statement shows them as one row.
        $credit = $third->ledgerEntries->firstWhere('type', 'CREDIT_APPLY');
        $this->assertSame('payment', $credit->reference_type);
        $this->assertSame($third->payments->first()->id, (int) $credit->reference_id);

        $this->edit($third, ['amount' => 200])->assertOk();
        $this->assertReceiptIs($this->newReceipt($third), 200, [$chosen->id => 200], 0);
        $this->assertEquals(250, $this->balance());
    }

    public function test_the_money_of_a_paid_sale_can_be_corrected(): void
    {
        $older = $this->invoice(80);
        $sale  = $this->sell(3, ['pay_immediately' => true]);
        $old   = CustomerReceipt::sole();

        $this->edit($old, ['amount' => 250])->assertOk();

        $new = $this->newReceipt($old);
        $this->assertSame('sale', $new->source);
        $this->assertReceiptIs($new, 250, [$sale->id => 250], 0);
        $this->assertSame([$older->id, $sale->id], Order::whereUnpaid()->orderBy('id')->pluck('id')->all());
    }

    public function test_a_corrected_paid_sale_is_still_listed_after_the_sale(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00.654321', LocalDateRange::businessTimezone()));
        $this->sell(3, ['pay_immediately' => true]);

        $this->edit(CustomerReceipt::sole(), ['amount' => 250])->assertOk();

        $history = $this->getJson("/api/customers/{$this->customer->id}/ledger")->assertOk()->json('history');
        $this->assertSame(['PAYMENT', 'ORDER_CHARGE'], array_column($history, 'type'));
        $this->assertCount(1, LedgerEntry::pluck('created_at')->map->format('Y-m-d H:i:s.u')->unique());
    }

    public function test_a_sheet_line_and_the_sheet_total_follow_the_correction(): void
    {
        $order  = $this->invoice(200);
        $other  = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->actingAs($this->admin)->postJson('/api/cash-sheets', ['lines' => [
            ['customer_id' => $this->customer->id, 'amount' => 150, 'method' => 'cash'],
            ['customer_id' => $other->id, 'amount' => 70, 'method' => 'cash'],
        ]])->assertCreated();
        [$line, $untouched] = CashSheetLine::orderBy('position')->get()->all();
        $old = $line->receipt;

        $this->edit($old, ['amount' => 240.5, 'method' => 'instapay'])->assertOk();

        $new = $this->newReceipt($old);
        $this->assertSame('sheet', $new->source);
        $this->assertReceiptIs($new, 240.5, [$order->id => 200], 40.5);
        $this->assertSame([$line->id], $new->payments->pluck('cash_sheet_line_id')->all());

        $line = $line->fresh();
        $this->assertSame($new->id, $line->receipt_id);
        $this->assertSame('240.50', $line->amount);
        $this->assertSame('40.50', $line->credit_amount);
        $this->assertSame('instapay', $line->method);
        $this->assertSame('310.50', CashSheet::sole()->total);
        $this->assertSame($untouched->toArray(), $untouched->fresh()->toArray());

        $this->edit($new, ['amount' => 100])->assertOk();
        $this->assertSame('100.00', $line->fresh()->amount);
        $this->assertSame('0.00', $line->fresh()->credit_amount);
        $this->assertSame('170.00', CashSheet::sole()->total);
    }

    // ── Credit from this payment that was already used ──

    public function test_used_credit_stays_credit_and_the_invoices_get_the_rest(): void
    {
        $first  = $this->invoice(450);
        $old    = $this->pay(500);
        $second = $this->sell(1);
        $this->assertEquals(50, $this->balance());

        $this->edit($old, ['amount' => 460])->assertOk();
        $lower = $this->newReceipt($old);
        $this->assertReceiptIs($lower, 460, [$first->id => 410], 50);
        $this->assertEquals(90, $this->balance());

        $this->edit($lower, ['amount' => 520])->assertOk();
        $this->assertReceiptIs($this->newReceipt($lower), 520, [$first->id => 450, $second->id => 20], 50);
        $this->assertEquals(30, $this->balance());
    }

    public function test_a_payment_cannot_go_below_its_used_credit(): void
    {
        $this->invoice(450);
        $receipt = $this->pay(500);
        $this->sell(1);

        $this->assertRefused($receipt, ['amount' => 49.99], 422, __('messages.receipt_credit_used', ['used' => '50.00']));
    }

    public function test_credit_from_two_payments_protects_only_what_was_spent(): void
    {
        $first  = $this->pay(80);
        $second = $this->pay(50);
        $this->sell(1);

        $this->assertRefused($first, ['amount' => 49.99], 422, __('messages.receipt_credit_used', ['used' => '50.00']));
        $this->assertRefused($second, ['amount' => 19.99], 422, __('messages.receipt_credit_used', ['used' => '20.00']));

        $this->edit($first, ['amount' => 50])->assertOk();
        $this->assertReceiptIs($this->newReceipt($first), 50, [], 50);
        $this->assertEquals(0, $this->balance());

        // The first payment gave up the 30 nobody had spent, so all of the second one is needed now.
        $this->assertRefused($second, ['amount' => 49.99], 422, __('messages.receipt_credit_used', ['used' => '50.00']));
    }

    public function test_credit_from_a_cancelled_invoice_is_not_taken_for_this_payments_credit(): void
    {
        $cancelled = $this->sell(1);
        $this->payInvoice($cancelled, 100);
        $order     = $this->invoice(200);
        $receipt   = $this->pay(250);
        $this->actingAs($this->admin)->postJson("/api/orders/{$cancelled->id}/cancel", ['settlement' => 'credit'])->assertOk();
        $this->sell(1);
        $this->assertEquals(-50, $this->balance());

        $this->edit($receipt, ['amount' => 100])->assertOk();

        $this->assertReceiptIs($this->newReceipt($receipt), 100, [$order->id => 100], 0);
        $this->assertSame([$order->id], Order::whereUnpaid()->pluck('id')->all());
        $this->assertEquals(100, $this->balance());
    }

    public function test_the_chosen_invoice_is_still_paid_first_after_only_credit_was_left(): void
    {
        $older        = $this->invoice(100);
        $olderPayment = $this->payInvoice($older, 100);
        $chosen       = $this->invoice(200);
        $old          = $this->payInvoice($chosen, 250);
        $this->sell(1);

        $this->edit($old, ['amount' => 50])->assertOk();
        $onlyCredit = $this->newReceipt($old);
        $this->assertReceiptIs($onlyCredit, 50, [], 50);

        $this->edit($olderPayment, ['amount' => 10])->assertOk();

        $this->edit($onlyCredit, ['amount' => 250])->assertOk();
        $this->assertReceiptIs($this->newReceipt($onlyCredit), 250, [$chosen->id => 200], 50);
        $this->assertEquals(140, $this->balance());
    }

    public function test_a_chosen_invoice_cancelled_since_is_not_paid_again(): void
    {
        $chosen = $this->sell(2);
        $old    = $this->payInvoice($chosen, 250);
        $later  = $this->sell(1);

        $this->edit($old, ['amount' => 50])->assertOk();
        $onlyCredit = $this->newReceipt($old);
        $this->assertReceiptIs($onlyCredit, 50, [], 50);

        $this->actingAs($this->admin)->postJson("/api/orders/{$chosen->id}/cancel")->assertOk();

        $this->edit($onlyCredit, ['amount' => 250])->assertOk();
        $this->assertReceiptIs($this->newReceipt($onlyCredit), 250, [$later->id => 50], 200);
        $this->assertEquals(-150, $this->balance());
    }

    // ── The statement and returned goods ──

    public function test_the_statement_adds_up_on_both_days_after_a_correction(): void
    {
        $this->sell(3, ['order_date' => '2026-12-18']);
        $receipt = $this->pay(350, ['paid_on' => '2026-12-18']);
        $this->sell(1);

        $check = function (float $received, float $closing) {
            $paidDay = $this->statement($this->customer, '2026-12-18', '2026-12-18');
            $nextDay = $this->statement($this->customer, '2026-12-19', '2026-12-19');
            $both    = $this->statement($this->customer);

            foreach ([$paidDay, $nextDay, $both] as $period) {
                $moved = collect($period['rows'])->sum(fn (array $row) => $row['debit'] - $row['credit']);
                $this->assertEqualsWithDelta($period['closing'], $period['opening'] + $moved, 0.001);
            }

            $this->assertEquals($received, collect($paidDay['rows'])->where('kind', 'payment')->sum('credit'));
            $this->assertEquals($paidDay['closing'], $nextDay['opening']);
            $this->assertEquals($closing, $nextDay['closing']);
            $this->assertEquals($closing, $both['closing']);
            $this->assertEquals($closing, $this->balance());
        };

        $check(350, 50);
        $this->edit($receipt, ['amount' => 250])->assertOk();
        $check(250, 150);
    }

    public static function returnSettlements(): array
    {
        // Kept goods 200, money kept 200 or, after cash was given back, 100.
        return ['kept as credit' => ['credit', 0], 'given back in cash' => ['cash', 100]];
    }

    #[DataProvider('returnSettlements')]
    public function test_the_balance_is_right_when_goods_were_returned_before_the_correction(string $settlement, float $balance): void
    {
        $order   = $this->sell(3);
        $receipt = $this->pay(300);
        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/returns", [
            'items'      => [['order_item_id' => $order->items->first()->id, 'quantity' => 1]],
            'settlement' => $settlement,
        ])->assertCreated();

        $this->edit($receipt, ['amount' => 200])->assertOk();

        $this->assertReceiptIs($this->newReceipt($receipt), 200, [$order->id => 200], 0);
        $this->assertEquals($balance, $this->balance());
        $this->assertEquals($balance, $this->statement($this->customer)['closing']);
    }

    // ── Refused, nothing written ──

    public function test_a_refunded_piece_blocks_the_correction(): void
    {
        $order   = $this->invoice(200);
        $this->invoice(100);
        $receipt = $this->pay(300);
        $this->actingAs($this->admin)->postJson("/api/customers/{$this->customer->id}/refund", [
            'amount' => 10, 'method' => 'cash', 'payment_id_target' => $receipt->payments->first()->id,
        ])->assertOk();

        $this->assertRefused($receipt, ['amount' => 250], 422, __('messages.receipt_refunded', ['invoice' => $order->invoice_number]));
    }

    #[TestWith(['cash'])]
    #[TestWith(['credit'])]
    public function test_a_cancelled_invoice_blocks_the_correction(string $settlement): void
    {
        $sale    = $this->sell(2);
        $receipt = $this->pay(200);
        $this->actingAs($this->admin)->postJson("/api/orders/{$sale->id}/cancel", ['settlement' => $settlement])->assertOk();

        $this->assertRefused($receipt, ['amount' => 150], 422, __('messages.receipt_invoice_cancelled', ['invoice' => $sale->invoice_number]));
    }

    public function test_a_walk_in_payment_stays_within_its_own_invoice(): void
    {
        $walkIn  = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
        $this->invoice(500, $walkIn);
        $own     = $this->invoice(100, $walkIn);
        $receipt = $this->payInvoice($own, 60);

        $this->assertRefused($receipt, ['amount' => 100.01], 422, __('messages.walk_in_overpayment', ['remaining' => '100.00']));

        $this->edit($receipt, ['amount' => 100])->assertOk();
        $this->assertReceiptIs($this->newReceipt($receipt), 100, [$own->id => 100], 0);
    }

    public function test_the_owner_corrects_any_payment_but_never_another_shops(): void
    {
        $order    = $this->invoice(200);
        $receipt  = $this->pay(150, as: $this->user('store_staff', $this->store->id));
        $stranger = User::factory()->create([
            'tenant_id' => Tenant::factory()->create()->id, 'role' => 'tenant_admin', 'store_id' => null,
        ]);
        $this->travel(3)->days();

        $this->assertRefused($receipt, ['amount' => 100], 404, as: $stranger);

        $this->edit($receipt, ['amount' => 100], $this->admin)->assertOk();
        $this->assertReceiptIs($this->newReceipt($receipt), 100, [$order->id => 100], 0);
    }

    public function test_a_manager_corrects_the_payments_of_their_store(): void
    {
        $order      = $this->invoice(200);
        $manager    = $this->user('store_manager', $this->store->id);
        $otherStore = Store::factory()->create(['tenant_id' => $this->tenant->id])->id;
        $receipt    = $this->pay(150, as: $this->user('store_staff', $this->store->id));
        $elsewhere  = $this->pay(20, as: $this->user('store_staff', $otherStore));
        $this->travel(3)->days();

        $this->edit($receipt, ['amount' => 100], $manager)->assertOk();

        $new = $this->newReceipt($receipt);
        $this->assertReceiptIs($new, 100, [$order->id => 100], 0);
        $this->assertSame($manager->id, $new->user_id);
        $this->assertSame($manager->id, AuditLog::where('auditable_type', CustomerReceipt::class)->sole()->user_id);

        $this->assertRefused($elsewhere, ['amount' => 10], 403, as: $manager);
    }

    public function test_only_the_owner_changes_what_the_owner_recorded_or_corrected(): void
    {
        $this->invoice(200);
        $staff   = $this->user('store_staff', $this->store->id);
        $manager = $this->user('store_manager', $this->store->id);

        $recorded = $this->pay(50);
        $this->assertSame($this->store->id, $recorded->store_id);
        $this->assertRefused($recorded, ['amount' => 40], 403, as: $manager);

        $receipt = $this->pay(100, as: $staff);
        $this->edit($receipt, ['amount' => 80], $this->admin)->assertOk();
        $corrected = $this->newReceipt($receipt);
        $this->assertRefused($corrected, ['amount' => 60], 403, as: $manager);
        $this->assertRefused($corrected, ['amount' => 60], 403, as: $staff);
    }

    // 01:00 in the shop on the 20th is still the 19th in UTC.
    public function test_staff_correct_only_their_own_payment_and_only_that_day(): void
    {
        $order  = $this->invoice(200);
        $staff  = $this->user('store_staff', $this->store->id);
        $mine   = $this->pay(150, as: $staff);
        $theirs = $this->pay(20, as: $this->user('store_staff', $this->store->id));

        $this->assertRefused($theirs, ['amount' => 10], 403, as: $staff);

        $this->travelTo(Carbon::parse('2026-12-19 23:59:00', LocalDateRange::businessTimezone()));
        $this->edit($mine, ['amount' => 100], $staff)->assertOk();
        $new = $this->newReceipt($mine);
        $this->assertReceiptIs($new, 100, [$order->id => 100], 0);

        $this->travelTo(Carbon::parse('2026-12-20 01:00:00', LocalDateRange::businessTimezone()));
        $this->assertRefused($new, ['amount' => 90], 403, as: $staff);
    }

    public function test_a_correction_needs_a_real_amount_and_method(): void
    {
        $receipt = $this->pay(150);

        foreach ([['amount' => 0], ['amount' => -5], ['amount' => 10.555], [], ['amount' => 100, 'method' => 'credit']] as $data) {
            $this->assertRefused($receipt, $data, 422);
        }
    }

    // ── Sent twice, or by two people ──

    public function test_the_same_correction_sent_twice_is_made_once(): void
    {
        $this->invoice(200);
        $old = $this->pay(150);

        $first  = $this->edit($old, ['amount' => 100])->assertOk()->json('data');
        $before = $this->moneyTables();
        $second = $this->edit($old, ['amount' => 100])->assertOk()->json('data');

        $this->assertSame($first, $second);
        $this->assertSame($before, $this->moneyTables());
    }

    public function test_a_payment_that_changed_meanwhile_must_be_reloaded(): void
    {
        $this->invoice(200);
        $old = $this->pay(150);
        $this->edit($old, ['amount' => 100])->assertOk();

        $this->assertRefused($old, ['amount' => 120], 409, __('messages.receipt_changed'));

        // The first correction arrives late, after a second one: it no longer describes the payment.
        $this->edit($this->newReceipt($old), ['amount' => 130])->assertOk();
        $this->assertRefused($old, ['amount' => 100], 409, __('messages.receipt_changed'));
    }

    public function test_a_refund_from_a_page_opened_before_the_correction_is_refused(): void
    {
        $this->invoice(200);
        $old     = $this->pay(150);
        $payment = $old->payments->first();
        $this->edit($old, ['amount' => 100])->assertOk();
        $before = $this->moneyTables();

        $this->actingAs($this->admin)->postJson("/api/customers/{$this->customer->id}/refund", [
            'amount' => 150, 'method' => 'cash', 'payment_id_target' => $payment->id,
        ])->assertStatus(422)->assertJsonPath('errors.payment_id_target.0', __('messages.receipt_changed'));

        $this->assertSame($before, $this->moneyTables());
    }

    // ── A failure in the middle ──

    public function test_a_failure_in_the_middle_changes_nothing(): void
    {
        $this->invoice(200);
        $second = $this->invoice(250);
        $this->actingAs($this->admin)->postJson('/api/cash-sheets', ['lines' => [
            ['customer_id' => $this->customer->id, 'amount' => 500, 'method' => 'cash'],
        ]])->assertCreated();
        $old = CustomerReceipt::sole();

        $failAt = null;
        Payment::creating(function (Payment $payment) use (&$failAt, $second) {
            if ($failAt === 'second payment' && $payment->order_id === $second->id) {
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
        $this->assertSame('480.00', CashSheet::sole()->total);
        $this->assertEquals(-30, $this->balance());
    }

    // ── The history ──

    public function test_the_history_says_what_changed_and_who_did_it(): void
    {
        $this->invoice(200);
        $old = $this->pay(150, ['payment_reference' => 'REF-1']);

        $this->edit($old, ['amount' => 100, 'method' => 'instapay', 'payment_reference' => 'REF-2'])->assertOk();

        $new = $this->newReceipt($old);
        $log = AuditLog::where('auditable_type', CustomerReceipt::class)->sole();
        $this->assertSame($new->id, (int) $log->auditable_id);
        $this->assertSame($this->editor->id, $log->user_id);
        $this->assertSame('updated', $log->action);
        $this->assertEquals([
            'amount'            => ['150.00', '100.00'],
            'method'            => ['cash', 'instapay'],
            'payment_reference' => ['REF-1', 'REF-2'],
        ], $log->changes);

        $row = collect($this->getJson('/api/audit-log?source=audit')->assertOk()->json('data'))
            ->where('auditable_type', 'CustomerReceipt')->sole();
        $this->assertSame($this->customer->name, $row['entity_name']);
        $this->assertSame($this->editor->name, $row['user_name']);
        $this->assertSame(['150.00', '100.00'], $row['changes']['amount']);

        // Corrected again, the first line of the history keeps its customer.
        $this->edit($new, ['amount' => 90])->assertOk();
        $names = collect($this->getJson('/api/audit-log?source=audit')->json('data'))
            ->where('auditable_type', 'CustomerReceipt')->pluck('entity_name')->all();
        $this->assertSame([$this->customer->name, $this->customer->name], $names);
    }
}
