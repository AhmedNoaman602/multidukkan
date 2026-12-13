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
use App\Services\AI\AIService;
use App\Services\OpeningBalanceService;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An opening invoice is an old debt, not a sale: it never counts in sales, revenue, profit or invoice
 * counts, while it stays an unpaid invoice everywhere money is owed.
 * Data used by most tests: opening 1,000 + one sale of 3 pieces at 100 (cost 40) = 300, both dated today.
 */
class OpeningBalanceReadersTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private User $admin;
    private Customer $customer;
    private Product $product;
    private string $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $shelf          = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 100, 'cost_price' => 40]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $shelf->id,
            'product_id' => $this->product->id, 'quantity' => 100,
        ]);
        $this->today = LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();
    }

    private function open(float $amount = 1000): Order
    {
        return app(OpeningBalanceService::class)
            ->openCustomer($this->customer, $this->store->id, $amount, $this->today, $this->admin);
    }

    private function sell(int $pieces = 3): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id' => $this->store->id, 'customer_id' => $this->customer->id,
            'order_date' => $this->today,
            'items' => [['product_id' => $this->product->id, 'quantity' => $pieces]],
        ])->assertStatus(201)->json('id');

        return Order::findOrFail($id);
    }

    private function pay(Order $order, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $order->id, 'customer_id' => $this->customer->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201);
    }

    private function report()
    {
        return $this->actingAs($this->admin)
            ->getJson("/api/reports/daily?from={$this->today}&to={$this->today}")
            ->assertOk();
    }

    // C5 — daily report

    public function test_report_sales_figures_leave_the_opening_out(): void
    {
        $this->open();
        $this->sell();

        $this->report()
            ->assertJsonPath('summary.total_revenue', 300)
            ->assertJsonPath('summary.order_count', 1)
            ->assertJsonPath('summary.sales_gross_profit', 180)
            ->assertJsonPath('summary.gross_profit', 180)
            ->assertJsonPath('profit_by_order.total', 1)
            ->assertJsonPath('orders_by_customer.data.0.total', 300)
            ->assertJsonPath('daily_breakdown.data.0.revenue', 300);
    }

    public function test_report_outstanding_still_includes_the_opening_debt(): void
    {
        $opening = $this->open();
        $this->sell();

        $this->report()->assertJsonPath('summary.outstanding', 1300);

        $this->pay($opening, 400);

        $this->report()->assertJsonPath('summary.outstanding', 900);
    }

    public function test_paying_an_old_debt_is_cash_collected_but_not_revenue(): void
    {
        $opening = $this->open();
        $this->pay($opening, 400);

        $this->report()
            ->assertJsonPath('summary.total_collected', 400)
            ->assertJsonPath('summary.total_revenue', 0)
            ->assertJsonPath('summary.gross_profit', 0)
            ->assertJsonPath('summary.order_count', 0);
    }

    // C1, C2, C4 — dashboard

    public function test_dashboard_sales_and_recent_invoices_leave_the_opening_out(): void
    {
        $this->open();
        $sale = $this->sell();

        $this->actingAs($this->admin)->getJson('/api/dashboard?period=today')
            ->assertOk()
            ->assertJsonPath('stats.today_sales', 300)
            ->assertJsonPath('stats.today_orders_count', 1)
            ->assertJsonPath('stats.unpaid_orders', 2)
            ->assertJsonPath('stats.total_owed', 1300)
            ->assertJsonCount(1, 'recent_orders')
            ->assertJsonPath('recent_orders.0.id', $sale->id);
    }

    // C7 — AI insights

    public function test_ai_insights_count_sales_only(): void
    {
        $sent = [];
        $this->mock(AIService::class, function ($mock) use (&$sent) {
            $mock->shouldReceive('generateInsights')
                ->andReturnUsing(function (array $salesData) use (&$sent) {
                    $sent = $salesData;

                    return ['opportunity' => [], 'urgent' => [], 'trend' => []];
                });
        });

        $this->open();
        $this->sell();

        $this->actingAs($this->admin)->getJson('/api/ai/insights')->assertOk();

        $this->assertSame(1, $sent['total_orders']);
        $this->assertEquals(300, $sent['total_revenue']);
    }

    public function test_ai_insights_have_no_data_with_only_an_opening(): void
    {
        $this->open();

        $this->actingAs($this->admin)->getJson('/api/ai/insights')
            ->assertOk()
            ->assertJsonPath('no_data', true);
    }

    // C9, C10 — invoices page

    public function test_invoices_page_stats_count_sales_and_show_the_opening_left_separately(): void
    {
        $opening = $this->open();
        $this->sell();
        $this->pay($opening, 400);

        $this->actingAs($this->admin)->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('stats.total_orders', 1)
            ->assertJsonPath('stats.total_revenue', 300)
            ->assertJsonPath('stats.unpaid_amount', 300)
            ->assertJsonPath('stats.paid_amount', 0)
            ->assertJsonPath('stats.opening_unpaid', 600);
    }

    public function test_the_opening_left_ignores_the_search_filter(): void
    {
        $this->open();
        $sale = $this->sell();

        $this->actingAs($this->admin)->getJson('/api/orders?search='.urlencode($sale->invoice_number))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('stats.opening_unpaid', 1000);
    }

    public function test_the_opening_left_is_zero_without_openings(): void
    {
        $this->sell();

        $this->actingAs($this->admin)->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('stats.opening_unpaid', 0);
    }

    // C11, C12 — customer page

    public function test_customer_summary_total_bought_leaves_the_opening_out(): void
    {
        $opening = $this->open();
        $this->sell();

        $response = $this->actingAs($this->admin)->getJson("/api/customers/{$this->customer->id}/summary")
            ->assertOk()
            ->assertJsonPath('balance', 1300)
            ->assertJsonPath('stats.total_orders', 1)
            ->assertJsonPath('stats.total_ordered', 300)
            ->assertJsonPath('stats.unpaid_orders', 2)
            ->assertJsonCount(2, 'orders');

        $kinds = collect($response->json('orders'))->pluck('kind', 'id');
        $this->assertSame(Order::KIND_OPENING, $kinds[$opening->id]);
    }

    // C15 — account statement

    public function test_statement_shows_an_opening_row_outside_total_sales(): void
    {
        $opening = $this->open();
        $this->sell();

        $response = $this->actingAs($this->admin)
            ->getJson("/api/customers/{$this->customer->id}/statement?from={$this->today}&to={$this->today}")
            ->assertOk()
            ->assertJsonPath('data.summary.sales', '300.00')
            ->assertJsonPath('data.summary.opening', '1000.00')
            ->assertJsonPath('data.closing', '1300.00');

        $row = collect($response->json('data.rows'))->firstWhere('document', $opening->invoice_number);
        $this->assertSame('opening', $row['kind']);
        $this->assertSame('1000.00', $row['debit']);
    }

    // C16 — invoice page

    public function test_invoice_page_sends_the_kind_and_no_profit_for_an_opening(): void
    {
        $opening = $this->open();
        $sale = $this->sell();

        $this->actingAs($this->admin)->getJson("/api/orders/{$opening->id}")
            ->assertOk()
            ->assertJsonPath('kind', 'opening')
            ->assertJsonMissingPath('gross_profit')
            ->assertJsonMissingPath('cost');

        $this->actingAs($this->admin)->getJson("/api/orders/{$sale->id}")
            ->assertOk()
            ->assertJsonPath('kind', 'sale')
            ->assertJsonPath('gross_profit', 180);
    }

    // C8 — global search

    public function test_search_returns_the_kind(): void
    {
        $opening = $this->open();

        $this->actingAs($this->admin)->getJson('/api/search?q='.urlencode($opening->invoice_number))
            ->assertOk()
            ->assertJsonPath('orders.0.id', $opening->id)
            ->assertJsonPath('orders.0.kind', 'opening');
    }

    // Q4 — an opening's date is fixed

    public function test_an_openings_date_cannot_be_changed_but_its_notes_can(): void
    {
        $opening = $this->open();
        $yesterday = LocalDateRange::today(LocalDateRange::businessTimezone())->subDay()->toDateString();

        $this->actingAs($this->admin)->patchJson("/api/orders/{$opening->id}", ['order_date' => $yesterday])
            ->assertStatus(422)
            ->assertJsonPath('message', __('messages.opening_date_locked'));
        $this->assertSame($this->today, (string) $opening->fresh()->order_date);

        $this->actingAs($this->admin)->patchJson("/api/orders/{$opening->id}", ['notes' => 'From the old program'])
            ->assertOk();
        $this->assertSame('From the old program', $opening->fresh()->notes);
    }
}
