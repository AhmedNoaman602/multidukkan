<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\Expense;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Returns in the daily report: a return lowers revenue and takes back the sale's profit at the
 * ORIGINAL sale cost, on its own return date. A reversal is its own event on its reversal date;
 * the period the return was posted in keeps showing it. Today's-cost differences are reported
 * apart and never move profit.
 */
class ReturnReportTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected User $admin;
    protected Customer $customer;
    protected Product $hammer;
    protected Product $nails;
    protected Carbon $saleDay;
    protected Carbon $returnDay;
    protected Carbon $reversalDay;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->tenant, $this->store, $this->admin] = $this->shop();
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'price_tier' => 'default']);
        $this->hammer   = $this->stocked($this->tenant, $this->store, ['price' => 120, 'cost_price' => 80]);
        $this->nails    = $this->stocked($this->tenant, $this->store, ['price' => 10, 'cost_price' => 4]);

        $tz = LocalDateRange::businessTimezone();
        $this->saleDay     = Carbon::parse('2026-11-20 12:00', $tz);
        $this->returnDay   = Carbon::parse('2026-11-29 12:00', $tz);
        $this->reversalDay = Carbon::parse('2026-12-02 12:00', $tz);
    }

    private function shop(): array
    {
        $tenant = Tenant::factory()->create();
        $store  = Store::factory()->create(['tenant_id' => $tenant->id]);
        Warehouse::factory()->shelf()->create(['tenant_id' => $tenant->id, 'store_id' => $store->id]);
        $admin  = User::factory()->create(['tenant_id' => $tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);

        return [$tenant, $store, $admin];
    }

    private function stocked(Tenant $tenant, Store $store, array $attributes): Product
    {
        $product = Product::factory()->create(['tenant_id' => $tenant->id, 'unit' => 'piece'] + $attributes);
        Inventory::factory()->create([
            'tenant_id'    => $tenant->id,
            'warehouse_id' => Warehouse::where('store_id', $store->id)->value('id'),
            'product_id'   => $product->id,
            'quantity'     => 500,
        ]);

        return $product;
    }

    private function at(Carbon $moment, callable $action): mixed
    {
        $this->travelTo($moment->copy()->utc());
        try {
            return $action();
        } finally {
            $this->travelBack();
        }
    }

    private function sell(array $lines, ?User $as = null, ?Customer $customer = null, ?Store $store = null): Order
    {
        $id = $this->actingAs($as ?? $this->admin)->postJson('/api/orders', [
            'store_id'    => ($store ?? $this->store)->id,
            'customer_id' => ($customer ?? $this->customer)->id,
            'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items'       => array_map(fn ($l) => ['product_id' => $l[0]->id, 'quantity' => $l[1]], $lines),
        ])->assertStatus(201)->json('id');

        return Order::with('items')->findOrFail($id);
    }

    private function pay(Order $order, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $order->id, 'customer_id' => $order->customer_id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201);
    }

    private function giveBack(Order $order, array $lines, string $settlement = 'credit', ?User $as = null): CustomerReturn
    {
        $id = $this->actingAs($as ?? $this->admin)->postJson("/api/orders/{$order->id}/returns", [
            'items'      => array_map(fn ($l) => [
                'order_item_id' => $order->items->firstWhere('product_id', $l[0]->id)->id,
                'quantity'      => $l[1],
            ], $lines),
            'settlement' => $settlement,
        ])->assertStatus(201)->json('data.id');

        return CustomerReturn::withoutGlobalScopes()->findOrFail($id);
    }

    // No reversal flow exists yet; this writes what it will write: the status and the moment.
    private function reverse(CustomerReturn $return, Carbon $moment): void
    {
        DB::table('customer_returns')->where('id', $return->id)->update([
            'status'      => CustomerReturn::STATUS_REVERSED,
            'reversed_at' => $moment->copy()->utc(),
            'reversed_by' => $this->admin->id,
        ]);
    }

    private function summary(Carbon $from, ?Carbon $to = null, ?User $as = null): array
    {
        $f = $from->toDateString();
        $t = ($to ?? $from)->toDateString();

        return $this->actingAs($as ?? $this->admin)
            ->getJson("/api/reports/daily?from={$f}&to={$t}")
            ->assertOk()
            ->json('summary');
    }

    private function assertReconciles(array $s): void
    {
        $this->assertEqualsWithDelta($s['total_revenue'] - $s['returns_value'] + $s['returns_reversed_value'], $s['net_revenue'], 0.001, 'net revenue');
        $this->assertEqualsWithDelta($s['sales_gross_profit'] - $s['returns_profit_reversed'], $s['gross_profit'], 0.001, 'gross profit');
        $this->assertEqualsWithDelta($s['gross_profit'] - $s['total_expenses'], $s['net_profit'], 0.001, 'net profit');
    }

    // ─── Scenarios ──────────────────────────────────────────────────────────

    public function test_a_sale_and_its_return_in_the_same_period_net_to_nothing(): void
    {
        $this->at($this->returnDay, function () {
            $order = $this->sell([[$this->hammer, 1]]);
            $this->pay($order, 120);
            $this->giveBack($order, [[$this->hammer, 1]]);
        });

        $s = $this->at($this->returnDay, fn () => $this->summary($this->returnDay));

        $this->assertEquals(120, $s['total_revenue']);
        $this->assertEquals(120, $s['returns_value']);
        $this->assertEquals(1, $s['returns_count']);
        $this->assertEquals(0, $s['net_revenue']);
        $this->assertEquals(40, $s['sales_gross_profit']);
        $this->assertEquals(80, $s['returns_original_cost']);
        $this->assertEquals(40, $s['returns_profit_reversed']);
        $this->assertEquals(0, $s['gross_profit']);
        $this->assertReconciles($s);
    }

    public function test_a_return_of_an_older_sale_lands_on_the_return_date_and_leaves_the_sale_day_alone(): void
    {
        $order = $this->at($this->saleDay, function () {
            $order = $this->sell([[$this->hammer, 1]]);
            $this->pay($order, 120);

            return $order;
        });
        $this->at($this->returnDay, fn () => $this->giveBack($order, [[$this->hammer, 1]]));

        $sale = $this->at($this->returnDay, fn () => $this->summary($this->saleDay));
        $this->assertEquals(120, $sale['total_revenue']);
        $this->assertEquals(0, $sale['returns_value']);
        $this->assertEquals(120, $sale['net_revenue']);
        $this->assertEquals(40, $sale['gross_profit']);

        $ret = $this->at($this->returnDay, fn () => $this->summary($this->returnDay));
        $this->assertEquals(0, $ret['total_revenue']);
        $this->assertEquals(120, $ret['returns_value']);
        $this->assertEquals(-120, $ret['net_revenue']);
        $this->assertEquals(80, $ret['returns_original_cost']);
        $this->assertEquals(-40, $ret['gross_profit']);
        $this->assertEquals(-40, $ret['net_profit']);
        $this->assertReconciles($ret);
    }

    public function test_a_return_from_an_order_with_unknown_cost_lowers_revenue_but_not_profit(): void
    {
        $order = $this->at($this->saleDay, function () {
            $order = $this->sell([[$this->hammer, 1], [$this->nails, 5]]);
            $this->pay($order, 170);

            return $order;
        });
        // An old invoice from before sale costs were kept: one line's cost is unknown.
        DB::table('order_items')->where('order_id', $order->id)->where('product_id', $this->nails->id)
            ->update(['unit_cost_at_sale' => null]);

        $this->at($this->returnDay, fn () => $this->giveBack($order, [[$this->hammer, 1]]));
        $s = $this->at($this->returnDay, fn () => $this->summary($this->returnDay));

        $this->assertEquals(120, $s['returns_value']);
        $this->assertEquals(-120, $s['net_revenue']);
        $this->assertEquals(0, $s['returns_original_cost'], 'No cost is invented for it.');
        $this->assertEquals(0, $s['returns_profit_reversed']);
        $this->assertEquals(0, $s['returns_cost_difference']);
        $this->assertEquals(0, $s['gross_profit']);
        $this->assertEquals(120, $s['returns_excluded_from_profit']);
        $this->assertEquals(1, $s['returns_excluded_count']);
        $this->assertReconciles($s);
    }

    public function test_a_reversal_is_its_own_event_and_the_posting_period_keeps_the_return(): void
    {
        $return = $this->at($this->saleDay, function () {
            $order = $this->sell([[$this->hammer, 1]]);
            $this->pay($order, 120);

            return $order;
        });
        $return = $this->at($this->returnDay, fn () => $this->giveBack($return, [[$this->hammer, 1]]));
        $this->reverse($return, $this->reversalDay);

        $november = $this->at($this->reversalDay, fn () => $this->summary(
            Carbon::parse('2026-11-01', LocalDateRange::businessTimezone()),
            Carbon::parse('2026-11-30', LocalDateRange::businessTimezone()),
        ));
        $this->assertEquals(120, $november['total_revenue']);
        $this->assertEquals(120, $november['returns_value'], 'November still shows the return after its reversal.');
        $this->assertEquals(0, $november['returns_reversed_value']);
        $this->assertEquals(0, $november['net_revenue']);
        $this->assertEquals(0, $november['gross_profit']);
        $this->assertReconciles($november);

        $returnDay = $this->at($this->reversalDay, fn () => $this->summary($this->returnDay));
        $this->assertEquals(-120, $returnDay['net_revenue']);
        $this->assertEquals(-40, $returnDay['gross_profit']);

        $december = $this->at($this->reversalDay, fn () => $this->summary($this->reversalDay));
        $this->assertEquals(0, $december['returns_value']);
        $this->assertEquals(120, $december['returns_reversed_value']);
        $this->assertEquals(1, $december['returns_reversed_count']);
        $this->assertEquals(120, $december['net_revenue']);
        $this->assertEquals(-80, $december['returns_original_cost']);
        $this->assertEquals(-40, $december['returns_profit_reversed']);
        $this->assertEquals(40, $december['gross_profit']);
        $this->assertReconciles($december);
    }

    public function test_a_return_and_its_reversal_in_one_period_cancel_out(): void
    {
        $order = $this->at($this->saleDay, function () {
            $order = $this->sell([[$this->hammer, 1]]);
            $this->pay($order, 120);

            return $order;
        });
        $return = $this->at($this->returnDay, fn () => $this->giveBack($order, [[$this->hammer, 1]]));
        $this->reverse($return, $this->reversalDay);

        $s = $this->at($this->reversalDay, fn () => $this->summary($this->returnDay, $this->reversalDay));

        $this->assertEquals(120, $s['returns_value']);
        $this->assertEquals(120, $s['returns_reversed_value']);
        $this->assertEquals(0, $s['net_revenue']);
        $this->assertEquals(0, $s['returns_original_cost']);
        $this->assertEquals(0, $s['returns_profit_reversed']);
        $this->assertEquals(0, $s['gross_profit']);
        $this->assertReconciles($s);
    }

    public function test_a_reversal_just_after_midnight_belongs_to_the_shops_new_day(): void
    {
        $order = $this->at($this->saleDay, fn () => $this->sell([[$this->hammer, 1]]));
        $return = $this->at($this->returnDay, fn () => $this->giveBack($order, [[$this->hammer, 1]]));
        // 00:30 on 3 December in Cairo is still 2 December in UTC.
        $this->reverse($return, Carbon::parse('2026-12-03 00:30', LocalDateRange::businessTimezone()));

        $dec2 = $this->at($this->reversalDay, fn () => $this->summary($this->reversalDay));
        $dec3 = $this->at($this->reversalDay, fn () => $this->summary($this->reversalDay->copy()->addDay()));

        $this->assertEquals(0, $dec2['returns_reversed_value']);
        $this->assertEquals(120, $dec3['returns_reversed_value']);
    }

    public function test_a_cost_change_since_the_sale_is_reported_apart_and_never_moves_profit(): void
    {
        $order = $this->at($this->saleDay, function () {
            $order = $this->sell([[$this->hammer, 2]]);
            $this->pay($order, 240);

            return $order;
        });
        // The average cost rose from 80 to 90 before the return: stock goes back at 90.
        DB::table('products')->where('id', $this->hammer->id)->update(['cost_price' => 90]);

        $this->at($this->returnDay, fn () => $this->giveBack($order, [[$this->hammer, 2]]));
        $s = $this->at($this->returnDay, fn () => $this->summary($this->returnDay));

        $this->assertEquals(160, $s['returns_original_cost'], 'The original sale cost, not today\'s.');
        $this->assertEquals(80, $s['returns_profit_reversed'], '240 − 160: exactly the profit the sale made.');
        $this->assertEquals(20, $s['returns_cost_difference'], '2 × (90 − 80), shown on its own.');
        $this->assertEquals(-80, $s['gross_profit'], 'The 20 is not profit.');
        $this->assertReconciles($s);
    }

    public function test_several_items_with_different_original_costs(): void
    {
        $order = $this->at($this->saleDay, function () {
            $order = $this->sell([[$this->hammer, 2], [$this->nails, 10]]);
            $this->pay($order, 340);

            return $order;
        });

        $this->at($this->returnDay, fn () => $this->giveBack($order, [[$this->hammer, 1], [$this->nails, 4]]));
        $s = $this->at($this->returnDay, fn () => $this->summary($this->returnDay));

        $this->assertEquals(160, $s['returns_value'], '120 + 4 × 10');
        $this->assertEquals(96, $s['returns_original_cost'], '80 + 4 × 4');
        $this->assertEquals(64, $s['returns_profit_reversed']);
        $this->assertEquals(-64, $s['gross_profit']);
        $this->assertReconciles($s);
    }

    public function test_the_summary_reconciles_with_sales_returns_and_expenses_together(): void
    {
        $old = $this->at($this->saleDay, function () {
            $order = $this->sell([[$this->hammer, 1]]);
            $this->pay($order, 120);

            return $order;
        });

        $this->at($this->returnDay, function () use ($old) {
            $fresh = $this->sell([[$this->hammer, 2], [$this->nails, 10]]);   // 340, cost 200
            $this->pay($fresh, 340);
            $this->giveBack($old, [[$this->hammer, 1]]);                       // −120, cost 80
            $this->giveBack($fresh, [[$this->nails, 3]]);                      // −30, cost 12
            Expense::factory()->create([
                'tenant_id' => $this->tenant->id, 'store_id' => $this->store->id,
                'amount' => 50, 'expense_date' => $this->returnDay->toDateString(),
            ]);
        });

        $s = $this->at($this->returnDay, fn () => $this->summary($this->returnDay));

        $this->assertEquals(340, $s['total_revenue']);
        $this->assertEquals(150, $s['returns_value']);
        $this->assertEquals(190, $s['net_revenue']);
        $this->assertEquals(140, $s['sales_gross_profit']);
        $this->assertEquals(92, $s['returns_original_cost']);
        $this->assertEquals(58, $s['returns_profit_reversed']);
        $this->assertEquals(82, $s['gross_profit']);
        $this->assertEquals(50, $s['total_expenses']);
        $this->assertEquals(32, $s['net_profit']);
        $this->assertEquals(2, $s['returns_count']);
        $this->assertReconciles($s);
    }

    public function test_the_settlement_method_does_not_change_revenue_or_profit(): void
    {
        $results = [];
        foreach (['credit', 'cash', 'offset'] as $i => $how) {
            $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'price_tier' => 'default']);
            $day = $this->returnDay->copy()->addDays($i);

            $this->at($day, function () use ($customer, $how) {
                $order = $this->sell([[$this->hammer, 1]], customer: $customer);
                if ($how !== 'offset') {
                    $this->pay($order, 120);   // paid → the value goes back as credit or cash
                }                              // unpaid → it is taken off the debt
                $this->giveBack($order, [[$this->hammer, 1]], $how === 'offset' ? 'credit' : $how);
            });

            $s = $this->at($day, fn () => $this->summary($day));
            $results[$how] = [$s['returns_value'], $s['returns_original_cost'], $s['returns_profit_reversed'], $s['net_revenue'], $s['gross_profit']];
        }

        $this->assertEquals([120, 80, 40, 0, 0], $results['credit']);
        $this->assertEquals($results['credit'], $results['cash']);
        $this->assertEquals($results['credit'], $results['offset']);
    }

    public function test_another_tenants_returns_never_appear(): void
    {
        [$otherTenant, $otherStore, $otherAdmin] = $this->shop();
        $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id, 'price_tier' => 'default']);
        $otherHammer   = $this->stocked($otherTenant, $otherStore, ['price' => 500, 'cost_price' => 100]);

        $this->at($this->returnDay, function () use ($otherAdmin, $otherCustomer, $otherStore, $otherHammer) {
            $order = $this->sell([[$otherHammer, 1]], $otherAdmin, $otherCustomer, $otherStore);
            $this->giveBack($order, [[$otherHammer, 1]], 'credit', $otherAdmin);
        });

        $mine = $this->at($this->returnDay, fn () => $this->summary($this->returnDay));
        $this->assertEquals(0, $mine['returns_value']);
        $this->assertEquals(0, $mine['returns_count']);

        $theirs = $this->at($this->returnDay, fn () => $this->summary($this->returnDay, as: $otherAdmin));
        $this->assertEquals(500, $theirs['returns_value']);
    }

    public function test_a_period_without_returns_keeps_its_old_figures(): void
    {
        $this->at($this->saleDay, function () {
            $order = $this->sell([[$this->hammer, 1]]);
            $this->pay($order, 120);
        });

        $s = $this->at($this->saleDay, fn () => $this->summary($this->saleDay));

        $this->assertEquals(120, $s['total_revenue']);
        $this->assertEquals(120, $s['net_revenue']);
        $this->assertEquals(40, $s['sales_gross_profit']);
        $this->assertEquals(40, $s['gross_profit']);
        $this->assertEquals(0, $s['returns_value']);
        $this->assertEquals(0, $s['returns_reversed_value']);
        $this->assertEquals(0, $s['returns_excluded_count']);
    }
}
