<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Customer;
use App\Models\Store;
use App\Models\Warehouse;
use App\Models\Product;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\LedgerEntry;
use App\Services\LedgerService;
use App\Support\LocalDateRange;

// A payment can be recorded for a past day (paid_on). Its payments.paid_at and every ledger row it
// writes carry the same moment: 23:59:59 local of that day. Clock frozen at 2026-12-19 12:00 local.
class PaymentDateTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Store $store;
    private Warehouse $warehouse;
    private Customer $customer;
    private Product $product;
    private string $tz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tz = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $this->tz));

        $this->tenant    = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $this->tz)]);
        $this->admin     = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'tenant_admin',
            'store_id'  => null,
        ]);
        $this->store     = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->warehouse = Warehouse::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
        ]);
        $this->customer  = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product   = Product::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    private function unpaidOrder(float $total): Order
    {
        $order = Order::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'total'       => $total,
        ]);
        OrderItem::factory()->create([
            'order_id'     => $order->id,
            'product_id'   => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'quantity'     => 1,
            'unit_price'   => $total,
            'unit_type'    => 'base',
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

    private function payAuto(float $amount, ?string $paidOn, ?User $user = null, ?string $key = null): TestResponse
    {
        $body = ['customer_id' => $this->customer->id, 'amount' => $amount, 'method' => 'cash'];
        if ($paidOn !== null) {
            $body['paid_on'] = $paidOn;
        }

        return $this->actingAs($user ?? $this->admin)
            ->withHeaders($key === null ? [] : ['Idempotency-Key' => $key])
            ->postJson('/api/payments/auto', $body);
    }

    private function payDirect(Order $order, float $amount, ?string $paidOn): TestResponse
    {
        return $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id'    => $order->id,
            'customer_id' => $this->customer->id,
            'amount'      => $amount,
            'method'      => 'cash',
            'paid_on'     => $paidOn,
        ]);
    }

    /** 23:59:59 local of the day, as the UTC text the database holds (whole seconds). */
    private function endOfDayUtc(string $date): string
    {
        return Carbon::parse("$date 23:59:59", $this->tz)->utc()->format('Y-m-d H:i:s');
    }

    private function ledgerTimes(): array
    {
        return LedgerEntry::where('customer_id', $this->customer->id)
            ->whereIn('type', ['PAYMENT', 'CREDIT_APPLY'])
            ->pluck('created_at')
            ->map(fn ($at) => Carbon::parse($at)->format('Y-m-d H:i:s'))
            ->unique()->values()->all();
    }

    private function staff(string $role): User
    {
        return User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => $role,
            'store_id'  => $this->store->id,
        ]);
    }

    // ── The dated rows ──

    public function test_an_auto_payment_for_yesterday_dates_the_payment_and_every_ledger_row_at_its_end(): void
    {
        $this->unpaidOrder(300);

        $this->payAuto(500, '2026-12-18')->assertStatus(201);

        $payment = Payment::where('customer_id', $this->customer->id)->sole();
        $this->assertSame($this->endOfDayUtc('2026-12-18'), Carbon::parse($payment->paid_at)->format('Y-m-d H:i:s'));
        $this->assertSame([$this->endOfDayUtc('2026-12-18')], $this->ledgerTimes());
        $this->assertSame(2, LedgerEntry::where('customer_id', $this->customer->id)->whereIn('type', ['PAYMENT', 'CREDIT_APPLY'])->count());
        $this->assertEquals(-200, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    public function test_a_direct_payment_for_yesterday_dates_its_overflow_and_leftover_credit_too(): void
    {
        $first  = $this->unpaidOrder(100);
        $second = $this->unpaidOrder(100);

        $this->payDirect($first, 250, '2026-12-18')->assertStatus(201);

        $this->assertSame(2, Payment::where('customer_id', $this->customer->id)->count());
        $this->assertSame(
            [$this->endOfDayUtc('2026-12-18')],
            Payment::where('customer_id', $this->customer->id)->pluck('paid_at')
                ->map(fn ($at) => Carbon::parse($at)->format('Y-m-d H:i:s'))->unique()->values()->all(),
        );
        $this->assertSame([$this->endOfDayUtc('2026-12-18')], $this->ledgerTimes());
        $this->assertDatabaseHas('payments', ['order_id' => $second->id, 'amount' => 100]);
        $this->assertEquals(-50, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    public function test_without_a_date_or_with_today_the_payment_is_dated_now(): void
    {
        $this->unpaidOrder(300);

        $this->payAuto(100, null)->assertStatus(201);
        $this->payAuto(100, '2026-12-19')->assertStatus(201);

        $now = now()->utc()->format('Y-m-d H:i:s');
        $this->assertSame(
            [$now],
            Payment::where('customer_id', $this->customer->id)->pluck('paid_at')
                ->map(fn ($at) => Carbon::parse($at)->format('Y-m-d H:i:s'))->unique()->values()->all(),
        );
        $this->assertSame([$now], $this->ledgerTimes());
    }

    public function test_back_dated_money_still_pays_an_invoice_dated_after_it(): void
    {
        $order = $this->unpaidOrder(300);

        $this->payAuto(300, '2026-12-10')->assertStatus(201)->assertJsonPath('payments.0.order_id', $order->id);

        $this->assertEquals(0, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    // ── Who reads the day ──

    public function test_the_days_readers_put_it_on_the_chosen_day(): void
    {
        $this->unpaidOrder(300);
        $this->payAuto(300, '2026-12-18')->assertStatus(201);

        $this->actingAs($this->admin)->getJson('/api/reports/daily?from=2026-12-18&to=2026-12-18')
            ->assertOk()->assertJsonPath('summary.total_collected', 300);
        $this->actingAs($this->admin)->getJson('/api/reports/daily?from=2026-12-19&to=2026-12-19')
            ->assertOk()->assertJsonPath('summary.total_collected', 0);
        $this->actingAs($this->admin)->getJson('/api/dashboard?period=today')
            ->assertOk()->assertJsonPath('stats.today_revenue', 0);

        $this->actingAs($this->admin)->getJson('/api/payments?date=2026-12-18')
            ->assertOk()->assertJsonPath('count', 1)->assertJsonPath('total', 300);
        $this->actingAs($this->admin)->getJson('/api/payments?date=2026-12-19')
            ->assertOk()->assertJsonPath('count', 0);

        $this->actingAs($this->admin)
            ->getJson("/api/customers/{$this->customer->id}/statement?from=2026-12-18&to=2026-12-18")
            ->assertOk()->assertJsonPath('data.opening', '0.00')->assertJsonPath('data.rows.0.kind', 'payment');
        $this->actingAs($this->admin)
            ->getJson("/api/customers/{$this->customer->id}/statement?from=2026-12-19&to=2026-12-19")
            ->assertOk()->assertJsonPath('data.opening', '-300.00');
    }

    // ── The rules ──

    public function test_a_future_date_is_refused_and_nothing_is_written(): void
    {
        $this->unpaidOrder(300);

        $this->payAuto(100, '2026-12-20')->assertStatus(422)->assertJsonValidationErrors('paid_on');

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, LedgerEntry::where('type', 'PAYMENT')->count());
    }

    public function test_staff_record_today_only_and_a_manager_may_pick_a_past_day(): void
    {
        $this->unpaidOrder(300);

        $this->payAuto(100, '2026-12-18', $this->staff('store_staff'))->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->assertSame(0, Payment::count());

        $this->payAuto(100, '2026-12-19', $this->staff('store_staff'))->assertStatus(201);
        $this->payAuto(100, '2026-12-18', $this->staff('store_manager'))->assertStatus(201);
        $this->assertSame(2, Payment::count());
    }

    public function test_no_date_before_the_shop_started(): void
    {
        $this->unpaidOrder(300);

        $this->payAuto(100, '2026-09-30')->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->payAuto(100, '2026-10-01')->assertStatus(201);
    }

    public function test_opening_balances_set_the_start_when_the_shop_has_them(): void
    {
        $this->unpaidOrder(300);
        Order::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'kind'        => Order::KIND_OPENING,
            'order_date'  => '2026-12-14',
            'total'       => 50,
        ]);

        $this->payAuto(100, '2026-12-13')->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->payAuto(100, '2026-12-14')->assertStatus(201);
    }

    public function test_me_tells_the_screen_the_same_limits_the_rule_checks(): void
    {
        $this->actingAs($this->admin)->getJson('/api/me')->assertOk()
            ->assertJsonPath('payment_dates', ['can_pick_past' => true, 'earliest' => '2026-10-01']);
        $this->actingAs($this->staff('store_manager'))->getJson('/api/me')->assertOk()
            ->assertJsonPath('payment_dates', ['can_pick_past' => true, 'earliest' => '2026-10-01']);
        $this->actingAs($this->staff('store_staff'))->getJson('/api/me')->assertOk()
            ->assertJsonPath('payment_dates', ['can_pick_past' => false, 'earliest' => null]);
    }

    public function test_a_badly_written_date_is_refused(): void
    {
        $this->payAuto(100, '18/12/2026')->assertStatus(422)->assertJsonValidationErrors('paid_on');
    }

    // ── Retry key ──

    public function test_a_retry_must_repeat_the_same_day(): void
    {
        $this->unpaidOrder(300);

        $this->payAuto(100, '2026-12-18', key: 'sheet-retry-1')->assertStatus(201);
        $this->payAuto(100, '2026-12-18', key: 'sheet-retry-1')->assertStatus(201);
        $this->payAuto(100, '2026-12-17', key: 'sheet-retry-1')->assertStatus(409);

        $this->assertSame(1, Payment::count());
    }
}
