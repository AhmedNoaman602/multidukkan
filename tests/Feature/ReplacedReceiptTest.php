<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use App\Support\LocalDateRange;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// A replaced receipt stays in the database, but nothing counts or lists its money any more.
// Clock frozen at 2026-12-19 12:00 shop time.
class ReplacedReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Store $store;
    private Customer $customer;
    private Order $order;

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
        $this->order    = $this->unpaidOrder(250);
    }

    private function unpaidOrder(float $total): Order
    {
        $order = Order::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'invoice_number' => 'INV-900',
            'order_date'  => '2026-12-17',
            'total'       => $total,
        ]);

        app(LedgerService::class)->chargeOrder([
            'tenant_id'      => $this->tenant->id,
            'customer_id'    => $this->customer->id,
            'store_id'       => $this->store->id,
            'order_id'       => $order->id,
            'amount'         => $total,
            'invoice_number' => $order->invoice_number,
            'user_id'        => $this->admin->id,
        ]);

        return $order;
    }

    private function pay(array $data, ?string $key = null): TestResponse
    {
        return $this->actingAs($this->admin)
            ->withHeaders($key === null ? [] : ['Idempotency-Key' => $key])
            ->postJson('/api/payments/auto', $data + ['customer_id' => $this->customer->id, 'method' => 'cash']);
    }

    private function payInvoice(array $data, ?string $key = null): TestResponse
    {
        return $this->actingAs($this->admin)
            ->withHeaders($key === null ? [] : ['Idempotency-Key' => $key])
            ->postJson('/api/payments', $data + [
                'order_id'    => $this->order->id,
                'customer_id' => $this->customer->id,
                'method'      => 'cash',
            ]);
    }

    /** What a correction does to the old receipt: one opposite ledger row on its own day, then the marks. */
    private function replace(CustomerReceipt $receipt): void
    {
        $entry = new LedgerEntry([
            'tenant_id'      => $receipt->tenant_id,
            'customer_id'    => $receipt->customer_id,
            'store_id'       => $receipt->store_id,
            'user_id'        => $this->admin->id,
            'type'           => 'RECEIPT_REVERSAL',
            'amount'         => $receipt->amount,
            'description'    => 'Payment corrected',
            'reference_type' => 'customer_receipt',
            'reference_id'   => $receipt->id,
            'receipt_id'     => $receipt->id,
        ]);
        $entry->created_at = $receipt->paid_at;
        $entry->save();

        $receipt->payments()->get()->each->delete();
        $receipt->delete();
    }

    private function get200(string $url): array
    {
        return $this->actingAs($this->admin)->getJson($url)->assertOk()->json();
    }

    private function balance(): float
    {
        return app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id);
    }

    // ── The invoice owes its money again ──

    public function test_the_invoice_is_unpaid_everywhere(): void
    {
        $this->pay(['amount' => 250])->assertCreated();
        $this->assertSame(0, Order::whereUnpaid()->count());

        $this->replace(CustomerReceipt::sole());

        $this->assertSame([$this->order->id], Order::whereUnpaid()->pluck('id')->all());
        $this->assertEquals(250, $this->balance());

        $invoice = $this->get200("/api/orders/{$this->order->id}");
        $invoice = $invoice['data'] ?? $invoice;
        $this->assertEquals(250, $invoice['amount_remaining']);
        $this->assertSame([], $invoice['payments']);

        $page = $this->get200("/api/customers/{$this->customer->id}/summary");
        $this->assertEquals(250, $page['balance']);
        $this->assertSame(1, $page['stats']['unpaid_orders']);
        $this->assertEquals(250, $page['orders'][0]['amount_remaining']);
        $this->assertSame([], $page['payments']);
    }

    public function test_the_next_payment_goes_to_that_invoice(): void
    {
        $this->pay(['amount' => 250])->assertCreated();
        $this->replace(CustomerReceipt::sole());

        $this->pay(['amount' => 100])->assertCreated();

        $receipt = CustomerReceipt::sole();
        $this->assertSame('0.00', $receipt->credit_amount);
        $this->assertSame([$this->order->id], $receipt->payments->pluck('order_id')->all());
        $this->assertEquals(150, $this->balance());
    }

    public function test_the_day_no_longer_counts_the_money(): void
    {
        $this->pay(['amount' => 250])->assertCreated();
        $this->assertEquals(250, $this->get200('/api/reports/daily?from=2026-12-19&to=2026-12-19')['summary']['net_cash']);

        $this->replace(CustomerReceipt::sole());

        $summary = $this->get200('/api/reports/daily?from=2026-12-19&to=2026-12-19')['summary'];
        $this->assertEquals(0, $summary['total_collected']);
        $this->assertEquals(0, $summary['net_cash']);
        $this->assertSame(0, $this->get200('/api/payments?date=2026-12-19')['count']);
    }

    public function test_credit_from_a_replaced_receipt_is_gone(): void
    {
        $this->pay(['amount' => 300])->assertCreated();
        $ledger = app(LedgerService::class);
        $this->assertEquals(50, $ledger->getCreditBalance($this->tenant->id, $this->customer->id));

        $this->replace(CustomerReceipt::sole());

        $this->assertEquals(0, $ledger->getCreditBalance($this->tenant->id, $this->customer->id));
        $this->assertEquals(0, $ledger->availableCredit($this->tenant->id, $this->customer->id));
    }

    // ── Its rows are not listed ──

    public function test_the_statement_leaves_it_out_and_still_adds_up(): void
    {
        $this->pay(['amount' => 300, 'paid_on' => '2026-12-18'])->assertCreated();
        $this->replace(CustomerReceipt::sole());
        $this->pay(['amount' => 100])->assertCreated();

        foreach ([['2026-12-17', '2026-12-19'], ['2026-12-18', '2026-12-18'], ['2026-12-19', '2026-12-19']] as [$from, $to]) {
            $statement = $this->get200("/api/customers/{$this->customer->id}/statement?from={$from}&to={$to}");
            $statement = $statement['data'] ?? $statement;
            $payments  = collect($statement['rows'])->where('kind', 'payment')->pluck('credit')->all();

            $this->assertEquals($to === '2026-12-19' ? [100] : [], $payments, "payments {$from} to {$to}");
            $this->assertEmpty(collect($statement['rows'])->where('kind', 'payout'));
            $this->assertEquals(
                app(LedgerService::class)->balanceBefore(
                    $this->tenant->id, $this->customer->id, Carbon::parse($to)->addDay()->toDateString()
                ),
                $statement['closing'],
                "closing {$from} to {$to}"
            );
        }
    }

    public function test_the_balance_page_history_and_the_activity_page_leave_it_out(): void
    {
        $this->pay(['amount' => 300])->assertCreated();
        $this->replace(CustomerReceipt::sole());
        $this->pay(['amount' => 100])->assertCreated();

        $page = $this->get200("/api/customers/{$this->customer->id}/ledger");
        $this->assertSame(['ORDER_CHARGE', 'PAYMENT'], collect($page['history'])->pluck('type')->sort()->values()->all());
        $this->assertSame(2, $page['meta']['total']);

        foreach (['/api/audit-log?source=ledger', '/api/audit-log'] as $url) {
            $rows = collect($this->get200($url)['data'])->where('source', 'ledger');
            $this->assertSame(['ORDER_CHARGE', 'PAYMENT'], $rows->pluck('type')->sort()->values()->all(), $url);
            $this->assertEquals(100, $rows->firstWhere('type', 'PAYMENT')['amount']);
        }
    }

    public function test_an_older_change_of_its_payment_keeps_the_invoice_number(): void
    {
        $this->pay(['amount' => 250])->assertCreated();
        $payment = Payment::sole();
        AuditLog::create([
            'tenant_id'      => $this->tenant->id,
            'user_id'        => $this->admin->id,
            'auditable_type' => Payment::class,
            'auditable_id'   => $payment->id,
            'action'         => 'updated',
            'changes'        => ['amount' => ['200.00', '250.00']],
        ]);

        $this->replace(CustomerReceipt::sole());

        $row = collect($this->get200('/api/audit-log?source=audit')['data'])->where('auditable_type', 'Payment')->sole();
        $this->assertSame($this->order->invoice_number, $row['entity_name']);
    }

    // ── The first request arrives again after the correction ──

    public function test_a_late_retry_of_a_balance_payment_pays_nothing_again(): void
    {
        $first = $this->pay(['amount' => 250], 'same-key')->assertCreated()->json('payments.0.id');
        $this->replace(CustomerReceipt::sole());

        $this->assertSame($first, $this->pay(['amount' => 250], 'same-key')->assertCreated()->json('payments.0.id'));
        $this->assertSame(0, Payment::count());
        $this->assertEquals(250, $this->balance());
    }

    public function test_a_late_retry_of_an_invoice_payment_pays_nothing_again(): void
    {
        $first = $this->payInvoice(['amount' => 100], 'same-key')->assertCreated()->json('payment.id');
        $this->replace(CustomerReceipt::sole());

        $this->assertSame($first, $this->payInvoice(['amount' => 100], 'same-key')->assertCreated()->json('payment.id'));
        $this->assertSame(0, Payment::count());
        $this->assertEquals(250, $this->balance());
    }

    // ── The database allows one replacement ──

    public function test_a_receipt_can_only_be_replaced_once(): void
    {
        $this->pay(['amount' => 250])->assertCreated();
        $old = CustomerReceipt::sole();
        $new = fn () => CustomerReceipt::create([
            'tenant_id'           => $this->tenant->id,
            'customer_id'         => $this->customer->id,
            'user_id'             => $this->admin->id,
            'amount'              => 100,
            'method'              => 'cash',
            'paid_at'             => $old->paid_at,
            'source'              => $old->source,
            'replaces_receipt_id' => $old->id,
        ]);

        $new();

        try {
            $new();
            $this->fail('The receipt was replaced twice.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->assertSame(1, CustomerReceipt::where('replaces_receipt_id', $old->id)->count());
    }
}
