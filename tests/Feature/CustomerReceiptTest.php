<?php

namespace Tests\Feature;

use App\Models\CashSheet;
use App\Models\CashSheetLine;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Support\LocalDateRange;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// A receipt is the money a customer handed over once: the full amount, whatever it was split into.
// Clock frozen at 2026-12-19 12:00 shop time.
class CustomerReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Store $store;
    private Customer $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $timezone = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $timezone));

        $this->tenant   = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $timezone)]);
        $this->admin    = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'tenant_admin',
            'store_id'  => null,
        ]);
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

    private function receipt(array $overrides = []): CustomerReceipt
    {
        return CustomerReceipt::create($overrides + [
            'tenant_id'     => $this->tenant->id,
            'store_id'      => $this->store->id,
            'customer_id'   => $this->customer->id,
            'user_id'       => $this->admin->id,
            'amount'        => 500,
            'credit_amount' => 50,
            'method'        => 'cash',
            'paid_at'       => '2026-12-19 10:00:00',
            'source'        => CustomerReceipt::SOURCE_BALANCE,
        ]);
    }

    private function payment(CustomerReceipt $receipt, float $amount): Payment
    {
        $order = Order::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'total'       => $amount,
        ]);

        return Payment::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'order_id'    => $order->id,
            'customer_id' => $this->customer->id,
            'amount'      => $amount,
            'receipt_id'  => $receipt->id,
        ]);
    }

    // ── The record and its links ──

    public function test_a_receipt_finds_its_payments_its_credit_row_and_its_sheet_line(): void
    {
        $receipt = $this->receipt();
        $first   = $this->payment($receipt, 200);
        $second  = $this->payment($receipt, 250);

        $credit = app(LedgerService::class)->addCredit([
            'tenant_id'   => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'store_id'    => $this->store->id,
            'amount'      => 50,
        ]);
        $credit->update(['receipt_id' => $receipt->id]);

        $sheet = CashSheet::create([
            'tenant_id'  => $this->tenant->id,
            'user_id'    => $this->admin->id,
            'sheet_date' => '2026-12-19',
            'total'      => 500,
        ]);
        $line = CashSheetLine::create([
            'tenant_id'     => $this->tenant->id,
            'cash_sheet_id' => $sheet->id,
            'position'      => 1,
            'customer_id'   => $this->customer->id,
            'amount'        => 500,
            'credit_amount' => 50,
            'method'        => 'cash',
            'receipt_id'    => $receipt->id,
        ]);

        $receipt = $receipt->fresh();
        $this->assertSame([$first->id, $second->id], $receipt->payments->pluck('id')->all());
        $this->assertSame([$credit->id], $receipt->ledgerEntries->pluck('id')->all());
        $this->assertSame($line->id, $receipt->cashSheetLine->id);
        $this->assertSame($receipt->id, $first->fresh()->receipt->id);
        $this->assertSame($receipt->id, $line->fresh()->receipt->id);
        $this->assertSame($this->customer->id, $receipt->customer->id);
        $this->assertSame($this->admin->id, $receipt->user->id);
    }

    public function test_amounts_and_the_money_date_are_read_back_as_saved(): void
    {
        $receipt = $this->receipt(['amount' => 500.5, 'store_id' => null])->fresh();

        $this->assertSame('500.50', $receipt->amount);
        $this->assertSame('50.00', $receipt->credit_amount);
        $this->assertSame('2026-12-19 10:00:00', $receipt->paid_at->format('Y-m-d H:i:s'));
        $this->assertNull($receipt->store_id);
    }

    public function test_another_shop_does_not_see_the_receipt(): void
    {
        $receipt  = $this->receipt();
        $stranger = User::factory()->create([
            'tenant_id' => Tenant::factory()->create()->id,
            'role'      => 'tenant_admin',
            'store_id'  => null,
        ]);

        $this->actingAs($stranger);
        $this->assertNull(CustomerReceipt::find($receipt->id));

        $this->actingAs($this->admin);
        $this->assertNotNull(CustomerReceipt::find($receipt->id));
    }

    public function test_a_receipt_with_payments_cannot_be_deleted(): void
    {
        $receipt = $this->receipt();
        $payment = $this->payment($receipt, 450);

        try {
            $receipt->forceDelete();
            $this->fail('The receipt was deleted.');
        } catch (QueryException) {
        }

        $this->assertDatabaseHas('customer_receipts', ['id' => $receipt->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'receipt_id' => $receipt->id]);
    }

    // ── Money taken on the balance page ──

    private function unpaidOrder(Customer $customer, float $total): Order
    {
        $order = Order::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'store_id'    => $this->store->id,
            'customer_id' => $customer->id,
            'total'       => $total,
        ]);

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

    private function payAuto(array $data, ?string $key = null): TestResponse
    {
        return $this->actingAs($this->admin)
            ->withHeaders($key === null ? [] : ['Idempotency-Key' => $key])
            ->postJson('/api/payments/auto', $data + ['customer_id' => $this->customer->id, 'method' => 'cash']);
    }

    /** The rule of a receipt: its payments plus its credit are its amount, on one date, all linked. */
    private function assertAddsUp(CustomerReceipt $receipt): void
    {
        $credit = (float) $receipt->credit_amount;

        $this->assertEqualsWithDelta((float) $receipt->amount, $receipt->payments->sum('amount') + $credit, 0.001);
        $this->assertEqualsWithDelta((float) $receipt->amount, (float) $receipt->ledgerEntries->sum('amount'), 0.001);
        $this->assertEqualsWithDelta($credit, (float) $receipt->ledgerEntries->where('type', 'CREDIT_APPLY')->sum('amount'), 0.001);
        $this->assertCount($receipt->payments->count() + ($credit > 0 ? 1 : 0), $receipt->ledgerEntries);

        $paidAt = $receipt->paid_at->format('Y-m-d H:i:s');
        foreach ($receipt->payments as $payment) {
            $this->assertSame($paidAt, Carbon::parse($payment->paid_at)->format('Y-m-d H:i:s'));
        }
        foreach ($receipt->ledgerEntries as $entry) {
            $this->assertSame($paidAt, $entry->created_at->format('Y-m-d H:i:s'));
        }
    }

    public function test_a_payment_over_two_invoices_with_a_rest_is_one_receipt(): void
    {
        $first  = $this->unpaidOrder($this->customer, 200);
        $second = $this->unpaidOrder($this->customer, 250);

        $this->payAuto(['amount' => 500, 'payment_reference' => 'REF-7'])->assertStatus(201);

        $receipt = CustomerReceipt::sole();
        $this->assertSame('500.00', $receipt->amount);
        $this->assertSame('50.00', $receipt->credit_amount);
        $this->assertSame('cash', $receipt->method);
        $this->assertSame('REF-7', $receipt->payment_reference);
        $this->assertSame('balance', $receipt->source);
        $this->assertSame($this->customer->id, $receipt->customer_id);
        $this->assertSame($this->admin->id, $receipt->user_id);
        $this->assertSame($this->store->id, $receipt->store_id);
        $this->assertSame([$first->id, $second->id], $receipt->payments->pluck('order_id')->all());
        $this->assertAddsUp($receipt);
    }

    public function test_money_from_a_customer_who_owes_nothing_keeps_its_method(): void
    {
        $this->payAuto(['amount' => 80, 'method' => 'instapay'])->assertStatus(201);

        $receipt = CustomerReceipt::sole();
        $this->assertSame('80.00', $receipt->amount);
        $this->assertSame('80.00', $receipt->credit_amount);
        $this->assertSame('instapay', $receipt->method);
        $this->assertNull($receipt->store_id);
        $this->assertCount(0, $receipt->payments);
        $this->assertAddsUp($receipt);
    }

    public function test_money_taken_yesterday_dates_the_receipt_like_its_payments(): void
    {
        $this->unpaidOrder($this->customer, 300);

        $this->payAuto(['amount' => 500, 'paid_on' => '2026-12-18'])->assertStatus(201);

        $receipt = CustomerReceipt::sole();
        $expected = Carbon::parse('2026-12-18 23:59:59', LocalDateRange::businessTimezone())->utc();
        $this->assertSame($expected->format('Y-m-d H:i:s'), $receipt->paid_at->format('Y-m-d H:i:s'));
        $this->assertAddsUp($receipt);
    }

    public function test_the_same_request_sent_twice_makes_one_receipt(): void
    {
        $this->unpaidOrder($this->customer, 300);

        $this->payAuto(['amount' => 500], 'same-key')->assertStatus(201);
        $this->payAuto(['amount' => 500], 'same-key')->assertStatus(201);

        $this->assertSame(1, CustomerReceipt::count());
        $this->assertAddsUp(CustomerReceipt::sole());
    }

    public function test_a_refused_walk_in_overpayment_leaves_no_receipt(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
        $this->unpaidOrder($walkIn, 100);

        $this->payAuto(['customer_id' => $walkIn->id, 'amount' => 150])->assertStatus(422);

        $this->assertDatabaseCount('customer_receipts', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseMissing('ledger_entries', ['customer_id' => $walkIn->id, 'type' => 'PAYMENT']);
    }

    // ── Money taken on a cash sheet ──

    private function saveSheet(array $lines, ?User $user = null, ?string $key = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)
            ->withHeaders($key === null ? [] : ['Idempotency-Key' => $key])
            ->postJson('/api/cash-sheets', ['lines' => $lines]);
    }

    public function test_each_sheet_line_is_its_own_receipt(): void
    {
        $this->unpaidOrder($this->customer, 300);

        $this->saveSheet([
            ['customer_id' => $this->customer->id, 'amount' => 200, 'method' => 'cash'],
            ['customer_id' => $this->customer->id, 'amount' => 150, 'method' => 'instapay'],
        ])->assertStatus(201);

        $lines = CashSheetLine::orderBy('position')->get();
        $this->assertSame(2, CustomerReceipt::count());
        $this->assertNotSame($lines[0]->receipt_id, $lines[1]->receipt_id);

        foreach ($lines as $line) {
            $receipt = $line->receipt;
            $this->assertSame('sheet', $receipt->source);
            $this->assertSame($line->customer_id, $receipt->customer_id);
            $this->assertSame($line->amount, $receipt->amount);
            $this->assertSame($line->credit_amount, $receipt->credit_amount);
            $this->assertSame($line->method, $receipt->method);
            $this->assertSame([$line->id], $receipt->payments->pluck('cash_sheet_line_id')->unique()->values()->all());
            $this->assertAddsUp($receipt);
        }
        $this->assertSame('50.00', $lines[1]->credit_amount);
    }

    public function test_a_managers_sheet_receipt_belongs_to_their_store(): void
    {
        $manager = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'store_manager',
            'store_id'  => $this->store->id,
        ]);

        $this->saveSheet([['customer_id' => $this->customer->id, 'amount' => 50, 'method' => 'cash']], $manager)
            ->assertStatus(201);

        $receipt = CustomerReceipt::sole();
        $this->assertSame($this->store->id, $receipt->store_id);
        $this->assertSame($manager->id, $receipt->user_id);
    }

    public function test_a_sheet_sent_twice_makes_its_receipts_once(): void
    {
        $lines = [['customer_id' => $this->customer->id, 'amount' => 50, 'method' => 'cash']];

        $this->saveSheet($lines, key: 'sheet-key')->assertStatus(201);
        $this->saveSheet($lines, key: 'sheet-key')->assertStatus(201);

        $this->assertSame(1, CustomerReceipt::count());
    }

    public function test_a_sheet_with_one_refused_line_leaves_no_receipt(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);

        $this->saveSheet([
            ['customer_id' => $this->customer->id, 'amount' => 50, 'method' => 'cash'],
            ['customer_id' => $walkIn->id, 'amount' => 50, 'method' => 'cash'],
        ])->assertStatus(422);

        $this->assertDatabaseCount('customer_receipts', 0);
        $this->assertDatabaseCount('cash_sheet_lines', 0);
    }

    // ── Money taken for a chosen invoice ──

    private function payInvoice(Order $order, array $data, ?string $key = null): TestResponse
    {
        return $this->actingAs($this->admin)
            ->withHeaders($key === null ? [] : ['Idempotency-Key' => $key])
            ->postJson('/api/payments', $data + [
                'order_id'    => $order->id,
                'customer_id' => $order->customer_id,
                'method'      => 'cash',
            ]);
    }

    public function test_a_part_payment_of_a_chosen_invoice_is_one_receipt(): void
    {
        $order = $this->unpaidOrder($this->customer, 300);

        $this->payInvoice($order, ['amount' => 120, 'method' => 'instapay', 'payment_reference' => 'REF-9'])->assertStatus(201);

        $receipt = CustomerReceipt::sole();
        $this->assertSame('120.00', $receipt->amount);
        $this->assertSame('0.00', $receipt->credit_amount);
        $this->assertSame('instapay', $receipt->method);
        $this->assertSame('REF-9', $receipt->payment_reference);
        $this->assertSame('invoice', $receipt->source);
        $this->assertSame($this->store->id, $receipt->store_id);
        $this->assertSame($this->admin->id, $receipt->user_id);
        $this->assertSame([$order->id], $receipt->payments->pluck('order_id')->all());
        $this->assertAddsUp($receipt);
    }

    public function test_paying_too_much_on_an_invoice_is_still_one_receipt(): void
    {
        $older  = $this->unpaidOrder($this->customer, 200);
        $chosen = $this->unpaidOrder($this->customer, 250);

        $this->payInvoice($chosen, ['amount' => 500, 'paid_on' => '2026-12-18'])->assertStatus(201);

        $receipt = CustomerReceipt::sole();
        $this->assertSame('500.00', $receipt->amount);
        $this->assertSame('50.00', $receipt->credit_amount);
        $this->assertSame([$chosen->id, $older->id], $receipt->payments->pluck('order_id')->all());
        $this->assertAddsUp($receipt);
    }

    public function test_an_invoice_payment_sent_twice_makes_one_receipt(): void
    {
        $order = $this->unpaidOrder($this->customer, 100);

        $this->payInvoice($order, ['amount' => 130], 'invoice-key')->assertStatus(201);
        $this->payInvoice($order, ['amount' => 130], 'invoice-key')->assertStatus(201);

        $this->assertSame(1, CustomerReceipt::count());
        $this->assertAddsUp(CustomerReceipt::sole());
    }

    public function test_a_refused_invoice_payment_leaves_no_receipt(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);

        $this->payInvoice($this->unpaidOrder($walkIn, 100), ['amount' => 150])->assertStatus(422);

        $this->assertDatabaseCount('customer_receipts', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    // ── Money taken at the sale ──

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

    public function test_a_sale_paid_at_once_makes_a_receipt(): void
    {
        $order = $this->sell(3, ['pay_immediately' => true, 'payment_method' => 'vodafone_cash']);

        $receipt = CustomerReceipt::sole();
        $this->assertSame('300.00', $receipt->amount);
        $this->assertSame('0.00', $receipt->credit_amount);
        $this->assertSame('vodafone_cash', $receipt->method);
        $this->assertSame('sale', $receipt->source);
        $this->assertSame($this->store->id, $receipt->store_id);
        $this->assertSame($this->admin->id, $receipt->user_id);
        $this->assertSame([$order->id], $receipt->payments->pluck('order_id')->all());
        $this->assertAddsUp($receipt);
    }

    public function test_an_unpaid_sale_makes_no_receipt(): void
    {
        $this->sell(3);

        $this->assertDatabaseCount('customer_receipts', 0);
    }

    public function test_a_sale_paid_partly_from_credit_has_a_receipt_for_the_cash_only(): void
    {
        $this->payAuto(['amount' => 100])->assertStatus(201);

        $order = $this->sell(3, ['pay_immediately' => true]);

        $receipt = CustomerReceipt::where('source', 'sale')->sole();
        $this->assertSame('200.00', $receipt->amount);
        $this->assertAddsUp($receipt);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id, 'method' => 'credit', 'amount' => 100, 'receipt_id' => null,
        ]);
        $this->assertSame(2, CustomerReceipt::count());
    }

    public function test_a_return_that_settles_an_invoice_makes_no_receipt(): void
    {
        $order = $this->sell(3);

        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/returns", [
            'items'      => [['order_item_id' => $order->items->first()->id, 'quantity' => 1]],
            'settlement' => 'credit',
        ])->assertCreated();

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id, 'method' => 'return_offset', 'amount' => 100, 'receipt_id' => null,
        ]);
        $this->assertDatabaseCount('customer_receipts', 0);
    }
}
