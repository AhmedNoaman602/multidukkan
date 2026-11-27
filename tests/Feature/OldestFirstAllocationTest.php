<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OldestFirstAllocationTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected User $admin;
    protected Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    private function invoice(float $total, int $daysAgo, ?Customer $customer = null, ?\DateTimeInterface $createdAt = null): Order
    {
        $customer ??= $this->customer;

        $order = Order::factory()->create([
            'tenant_id'   => $customer->tenant_id,
            'store_id'    => $customer->tenant_id === $this->tenant->id
                ? $this->store->id
                : Store::factory()->create(['tenant_id' => $customer->tenant_id])->id,
            'customer_id' => $customer->id,
            'total'       => $total,
            'created_at'  => $createdAt ?? now()->subDays($daysAgo),
        ]);

        app(LedgerService::class)->chargeOrder([
            'tenant_id' => $order->tenant_id, 'customer_id' => $order->customer_id, 'store_id' => $order->store_id,
            'amount' => $total, 'invoice_number' => $order->invoice_number, 'order_id' => $order->id,
        ]);

        return $order;
    }

    private function paid(Order $order, float $amount, float $refunded = 0): void
    {
        $payment = Payment::factory()->create([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'customer_id' => $order->customer_id,
            'amount' => $amount, 'refunded_amount' => $refunded, 'paid_at' => now(),
        ]);

        $ledger = app(LedgerService::class);
        $ledger->applyAmount([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'customer_id' => $order->customer_id,
            'store_id' => $order->store_id, 'payment_id' => $payment->id, 'amount' => $amount,
            'invoice_number' => $order->invoice_number,
        ]);

        if ($refunded > 0) {
            LedgerEntry::create([
                'tenant_id' => $order->tenant_id, 'customer_id' => $order->customer_id, 'store_id' => $order->store_id,
                'type' => 'REFUND', 'amount' => $refunded, 'description' => 'Cash refund — test',
                'reference_type' => 'payment', 'reference_id' => $payment->id,
            ]);
        }
    }

    /** @return array{allocations: list<array{order_id: int, amount: float}>, leftover: float} */
    private function allocate(float $amount, ?int $excludeOrderId = null, ?Customer $customer = null): array
    {
        $customer ??= $this->customer;

        $plan = DB::transaction(fn () => app(LedgerService::class)
            ->allocateOldestFirst($customer->tenant_id, $customer->id, $amount, $excludeOrderId));

        return [
            'allocations' => array_map(fn ($a) => ['order_id' => $a['order']->id, 'amount' => (float) $a['amount']], $plan['allocations']),
            'leftover'    => (float) $plan['leftover'],
        ];
    }

    // ─── The allocator ──────────────────────────────────────────────────────

    public function test_it_pays_the_oldest_invoice_first(): void
    {
        $oldest = $this->invoice(100, 3);
        $middle = $this->invoice(100, 2);
        $this->invoice(100, 1);

        $this->assertSame([
            'allocations' => [['order_id' => $oldest->id, 'amount' => 100.0], ['order_id' => $middle->id, 'amount' => 50.0]],
            'leftover'    => 0.0,
        ], $this->allocate(150));
    }

    public function test_it_only_takes_what_is_still_owed_on_a_partly_paid_invoice(): void
    {
        $partly = $this->invoice(100, 2);
        $this->paid($partly, 60);
        $next = $this->invoice(100, 1);

        $this->assertSame([
            'allocations' => [['order_id' => $partly->id, 'amount' => 40.0], ['order_id' => $next->id, 'amount' => 20.0]],
            'leftover'    => 0.0,
        ], $this->allocate(60));
    }

    public function test_a_refunded_payment_makes_that_part_owed_again(): void
    {
        $refunded = $this->invoice(100, 1);
        $this->paid($refunded, 100, 30);

        $this->assertSame([
            'allocations' => [['order_id' => $refunded->id, 'amount' => 30.0]],
            'leftover'    => 70.0,
        ], $this->allocate(100));
    }

    public function test_it_skips_fully_paid_invoices(): void
    {
        $settled = $this->invoice(100, 2);
        $this->paid($settled, 100);
        $open = $this->invoice(80, 1);

        $this->assertSame([
            'allocations' => [['order_id' => $open->id, 'amount' => 80.0]],
            'leftover'    => 20.0,
        ], $this->allocate(100));
    }

    public function test_it_leaves_out_the_excluded_invoice(): void
    {
        $excluded = $this->invoice(100, 3);
        $other    = $this->invoice(100, 1);

        $this->assertSame([
            'allocations' => [['order_id' => $other->id, 'amount' => 50.0]],
            'leftover'    => 0.0,
        ], $this->allocate(50, $excluded->id));
    }

    public function test_everything_paid_leaves_the_whole_amount_over(): void
    {
        $this->paid($this->invoice(100, 1), 100);

        $this->assertSame(['allocations' => [], 'leftover' => 75.0], $this->allocate(75));
    }

    public function test_cancelled_invoices_other_customers_and_other_shops_are_ignored(): void
    {
        $cancelled = $this->invoice(100, 5);
        app(LedgerService::class)->reverseOrder([
            'tenant_id' => $cancelled->tenant_id, 'customer_id' => $cancelled->customer_id, 'store_id' => $cancelled->store_id,
            'amount' => 100, 'invoice_number' => $cancelled->invoice_number, 'order_id' => $cancelled->id,
        ]);
        $cancelled->delete();
        $this->invoice(100, 4, Customer::factory()->create(['tenant_id' => $this->tenant->id]));
        $outsider = Customer::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $this->invoice(100, 3, $outsider);
        $mine = $this->invoice(100, 1);

        $this->assertSame([
            'allocations' => [['order_id' => $mine->id, 'amount' => 100.0]],
            'leftover'    => 0.0,
        ], $this->allocate(100));
    }

    public function test_invoices_created_at_the_same_moment_go_by_id(): void
    {
        $moment = now()->subDay()->startOfSecond();
        $first  = $this->invoice(100, 0, null, $moment);
        $second = $this->invoice(100, 0, null, $moment);

        $this->assertSame([
            'allocations' => [['order_id' => $first->id, 'amount' => 100.0], ['order_id' => $second->id, 'amount' => 20.0]],
            'leftover'    => 0.0,
        ], $this->allocate(120));
    }

    public function test_amounts_are_rounded_to_piasters(): void
    {
        $order = $this->invoice(100, 1);

        $this->assertSame([
            'allocations' => [['order_id' => $order->id, 'amount' => 33.33]],
            'leftover'    => 0.0,
        ], $this->allocate(33.333));
    }

    public function test_nothing_to_allocate_returns_an_empty_plan(): void
    {
        $this->invoice(100, 1);

        $this->assertSame(['allocations' => [], 'leftover' => 0.0], $this->allocate(0));
    }

    public function test_it_only_plans_and_writes_nothing(): void
    {
        $this->invoice(100, 2);
        $this->invoice(100, 1);
        $before = [Payment::count(), LedgerEntry::count()];

        $this->allocate(150);

        $this->assertSame($before, [Payment::count(), LedgerEntry::count()]);
    }

    // ─── Today's payment behaviour, pinned before switching it to the allocator ─

    public function test_auto_payment_pays_oldest_first_and_skips_paid_invoices(): void
    {
        $settled = $this->invoice(100, 4);
        $this->paid($settled, 100);
        $partly = $this->invoice(100, 3);
        $this->paid($partly, 40);
        $open = $this->invoice(100, 2);
        $untouched = $this->invoice(100, 1);

        $this->rememberPayments();
        $this->actingAs($this->admin)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id, 'amount' => 150, 'method' => 'cash',
        ])->assertStatus(201);

        $this->assertSame([[$partly->id, 60.0], [$open->id, 90.0]], $this->newPayments());
        $this->assertSame(0, Payment::where('order_id', $untouched->id)->count());
        $this->assertSame(0.0, $this->newLedgerSum('CREDIT_APPLY'));
        $this->assertSame(150.0, $this->newLedgerSum('PAYMENT'));
    }

    public function test_auto_payment_keeps_the_rest_as_credit(): void
    {
        $order = $this->invoice(60, 1);

        $this->rememberPayments();
        $this->actingAs($this->admin)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id, 'amount' => 100, 'method' => 'cash',
        ])->assertStatus(201);

        $this->assertSame([[$order->id, 60.0]], $this->newPayments());
        $this->assertSame(40.0, $this->newLedgerSum('CREDIT_APPLY'));
        $this->assertEquals(-40, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    public function test_a_direct_overpayment_pays_other_invoices_oldest_first(): void
    {
        $older  = $this->invoice(50, 3);
        $middle = $this->invoice(50, 2);
        $target = $this->invoice(100, 1);

        $this->rememberPayments();
        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $target->id, 'customer_id' => $this->customer->id, 'amount' => 180, 'method' => 'cash',
        ])->assertStatus(201);

        $this->assertSame([[$target->id, 100.0], [$older->id, 50.0], [$middle->id, 30.0]], $this->newPayments());
        $this->assertSame(0.0, $this->newLedgerSum('CREDIT_APPLY'));
        $this->assertEquals(20, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    public function test_a_direct_overpayment_beyond_all_debt_becomes_credit(): void
    {
        $older  = $this->invoice(50, 2);
        $target = $this->invoice(100, 1);

        $this->rememberPayments();
        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $target->id, 'customer_id' => $this->customer->id, 'amount' => 200, 'method' => 'cash',
        ])->assertStatus(201);

        $this->assertSame([[$target->id, 100.0], [$older->id, 50.0]], $this->newPayments());
        $this->assertEquals(-50, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    private int $lastPaymentBefore = 0;
    private int $lastLedgerBefore = 0;

    private function rememberPayments(): void
    {
        $this->lastPaymentBefore = (int) Payment::max('id');
        $this->lastLedgerBefore  = (int) LedgerEntry::max('id');
    }

    private function newLedgerSum(string $type): float
    {
        return (float) LedgerEntry::where('id', '>', $this->lastLedgerBefore)->where('type', $type)->sum('amount');
    }

    /** @return list<array{0: int, 1: float}> [order id, amount] of the payments made since rememberPayments(), in creation order */
    private function newPayments(): array
    {
        return Payment::where('id', '>', $this->lastPaymentBefore)->orderBy('id')->get()
            ->map(fn ($p) => [$p->order_id, (float) $p->amount])
            ->all();
    }
}
