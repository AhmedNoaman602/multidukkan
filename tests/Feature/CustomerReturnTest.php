<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerReturnTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Warehouse $shelf;
    protected User $admin;
    protected User $manager;
    protected User $staff;
    protected Customer $customer;
    protected Product $hammer;
    protected Product $nails;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->manager  = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_manager']);
        $this->staff    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_staff']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'price_tier' => 'default']);

        $this->hammer = $this->stocked(['price' => 50, 'cost_price' => 20, 'unit' => 'piece']);
        $this->nails  = $this->stocked(['price' => 5, 'cost_price' => 2, 'unit' => 'piece', 'secondary_unit' => 'box', 'conversion_factor' => 10]);
    }

    private function stocked(array $attributes): Product
    {
        $product = Product::factory()->create(['tenant_id' => $this->tenant->id] + $attributes);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $product->id, 'quantity' => 500,
        ]);

        return $product;
    }

    private function today(): string
    {
        return LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();
    }

    private function sell(array $lines, array $extra = [], ?Customer $customer = null): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => ($customer ?? $this->customer)->id,
            'order_date'  => $this->today(),
            'items'       => $lines,
        ] + $extra)->assertStatus(201)->json('id');

        return Order::with('items')->findOrFail($id);
    }

    private function pay(Order $order, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $order->id, 'customer_id' => $order->customer_id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201);
    }

    private function giveBack(Order $order, array $lines, ?User $as = null, array $extra = []): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->postJson("/api/orders/{$order->id}/returns", [
            'items' => array_map(fn ($line) => ['order_item_id' => $line[0]->id, 'quantity' => $line[1]], $lines),
        ] + $extra + ['settlement' => 'credit']);
    }

    private function walkIn(): Customer
    {
        return Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
    }

    private function staffCashRefunds(bool $enabled): void
    {
        DB::table('tenants')->where('id', $this->tenant->id)->update(['staff_cash_refunds_enabled' => $enabled]);
    }

    private function ledgerFor(int $returnId, string $type): float
    {
        return (float) DB::table('ledger_entries')->where('type', $type)
            ->where('reference_type', 'customer_return')->where('reference_id', $returnId)->sum('amount');
    }

    private function line(Order $order, Product $product)
    {
        return $order->items->firstWhere('product_id', $product->id);
    }

    private function balance(?Customer $customer = null): float
    {
        return app(LedgerService::class)->getBalance($this->tenant->id, ($customer ?? $this->customer)->id);
    }

    private function snapshot(): array
    {
        $rows = fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        return [
            'customer_returns' => $rows('customer_returns'), 'customer_return_items' => $rows('customer_return_items'),
            'payments' => $rows('payments'), 'ledger' => $rows('ledger_entries'),
            'inventory' => $rows('inventory'), 'inventory_transactions' => $rows('inventory_transactions'),
            'products' => $rows('products'), 'orders' => $rows('orders'),
        ];
    }

    private function assertRefused(TestResponse $response, array $before, int $status = 422): TestResponse
    {
        $response->assertStatus($status);
        $this->assertEquals($before, $this->snapshot(), 'A refused return wrote something.');

        return $response;
    }

    // ─── A return and its money ─────────────────────────────────────────────

    public function test_returning_part_of_a_paid_invoice_becomes_credit(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);

        $response = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201);

        $response->assertJsonPath('data.return_number', 'R'.now(LocalDateRange::businessTimezone())->year.'-001')
            ->assertJsonPath('data.return_date', $this->today())
            ->assertJsonPath('data.total_value', '50.00')
            ->assertJsonPath('data.offset_amount', '0.00')
            ->assertJsonPath('data.cash_amount', '0.00')
            ->assertJsonPath('data.credit_amount', '50.00')
            ->assertJsonPath('data.status', 'posted');

        $this->assertDatabaseHas('customer_returns', [
            'order_id' => $order->id, 'customer_id' => $this->customer->id, 'store_id' => $this->store->id,
            'created_by' => $this->admin->id, 'total_value' => 50, 'credit_amount' => 50,
        ]);
        $this->assertDatabaseHas('customer_return_items', [
            'order_item_id' => $this->line($order, $this->hammer)->id, 'warehouse_id' => $this->shelf->id,
            'quantity' => 1, 'conversion_factor' => 1, 'base_quantity' => 1, 'line_value' => 50, 'unit_cost' => 20,
        ]);
        $this->assertEquals(-50, $this->balance());
    }

    public function test_the_value_first_pays_what_is_still_owed_on_the_returned_invoice(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);

        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id, 'method' => 'return_offset', 'amount' => 50,
            'counts_as_cash' => false, 'is_auto_reversible' => false, 'customer_return_id' => $returnId,
        ]);
        $this->assertDatabaseHas('customer_returns', ['id' => $returnId, 'offset_amount' => 50, 'credit_amount' => 0]);
        $this->assertEquals(50, $this->balance());
    }

    public function test_older_unpaid_invoices_are_paid_oldest_first_and_the_rest_becomes_credit(): void
    {
        $older = $this->sell([['product_id' => $this->nails->id, 'quantity' => 6]]);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);

        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('payments', ['order_id' => $older->id, 'method' => 'return_offset', 'amount' => 30, 'customer_return_id' => $returnId]);
        $this->assertDatabaseHas('customer_returns', ['id' => $returnId, 'total_value' => 50, 'offset_amount' => 30, 'credit_amount' => 20]);
        $this->assertEquals(-20, $this->balance());
    }

    public function test_the_return_pays_its_own_invoice_before_older_debts(): void
    {
        $older = $this->sell([['product_id' => $this->nails->id, 'quantity' => 6]]);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);

        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'method' => 'return_offset', 'amount' => 50, 'customer_return_id' => $returnId]);
        $this->assertDatabaseMissing('payments', ['order_id' => $older->id, 'method' => 'return_offset']);
        $this->assertDatabaseHas('customer_returns', ['id' => $returnId, 'total_value' => 50, 'offset_amount' => 50, 'credit_amount' => 0]);
        $this->assertEquals(80, $this->balance());
    }

    public function test_after_its_own_invoice_the_rest_pays_older_debts_oldest_first(): void
    {
        $older = $this->sell([['product_id' => $this->nails->id, 'quantity' => 6]]);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 60);

        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'method' => 'return_offset', 'amount' => 40, 'customer_return_id' => $returnId]);
        $this->assertDatabaseHas('payments', ['order_id' => $older->id, 'method' => 'return_offset', 'amount' => 10, 'customer_return_id' => $returnId]);
        $this->assertDatabaseHas('customer_returns', ['id' => $returnId, 'offset_amount' => 50, 'credit_amount' => 0]);
        $this->assertEquals(20, $this->balance());
    }

    public function test_the_return_is_worth_its_share_of_what_the_invoice_charged_after_discount(): void
    {
        $order = $this->sell(
            [['product_id' => $this->hammer->id, 'quantity' => 2], ['product_id' => $this->nails->id, 'quantity' => 10]],
            ['discount' => 15, 'discount_type' => 'amount']
        );

        $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201)
            ->assertJsonPath('data.total_value', '45.00');
    }

    public function test_partial_returns_of_one_line_add_up_to_its_share(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 3]], ['discount' => 50, 'discount_type' => 'amount']);
        $line  = $this->line($order, $this->hammer);

        $values = [];
        foreach ([1, 1, 1] as $quantity) {
            $values[] = $this->giveBack($order, [[$line, $quantity]])->assertStatus(201)->json('data.total_value');
        }

        $this->assertSame(['33.33', '33.34', '33.33'], $values);
    }

    // ─── Stock ──────────────────────────────────────────────────────────────

    public function test_stock_goes_back_to_the_line_location_at_todays_average(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $stockAfterSale = (int) Inventory::where('product_id', $this->hammer->id)->value('quantity');

        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201)->json('data.id');

        $this->assertSame($stockAfterSale + 1, (int) Inventory::where('product_id', $this->hammer->id)->value('quantity'));
        $this->assertEquals(20, $this->hammer->fresh()->cost_price);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_id' => $this->hammer->id, 'warehouse_id' => $this->shelf->id, 'quantity' => 1,
            'type' => 'CUSTOMER_RETURN', 'reference_type' => CustomerReturn::class, 'reference_id' => $returnId,
        ]);
    }

    public function test_a_box_comes_back_as_a_whole_box(): void
    {
        $order = $this->sell([['product_id' => $this->nails->id, 'quantity' => 2, 'unit_type' => 'secondary']]);
        $stockAfterSale = (int) Inventory::where('product_id', $this->nails->id)->value('quantity');

        $this->giveBack($order, [[$this->line($order, $this->nails), 1]])->assertStatus(201);

        $this->assertDatabaseHas('customer_return_items', ['quantity' => 1, 'conversion_factor' => 10, 'base_quantity' => 10, 'line_value' => 50]);
        $this->assertSame($stockAfterSale + 10, (int) Inventory::where('product_id', $this->nails->id)->value('quantity'));
    }

    // ─── Refusals (nothing written) ─────────────────────────────────────────

    public function test_more_than_was_sold_cannot_be_returned(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $line  = $this->line($order, $this->hammer);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$line, 3]]), $before);
    }

    public function test_earlier_returns_count_against_what_is_left(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $line  = $this->line($order, $this->hammer);
        $this->giveBack($order, [[$line, 2]])->assertStatus(201);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$line, 1]]), $before);
    }

    public function test_a_line_from_another_invoice_is_refused(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $other = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$this->line($other, $this->hammer), 1]]), $before);
    }

    public function test_the_same_line_twice_in_one_request_is_refused(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $line  = $this->line($order, $this->hammer);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$line, 1], [$line, 1]]), $before);
    }

    public function test_a_cancelled_invoice_cannot_take_a_return(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/cancel")->assertOk();
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$this->line($order, $this->hammer), 1]]), $before);
    }

    public function test_a_product_without_a_current_cost_is_refused(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        DB::table('products')->where('id', $this->hammer->id)->update(['cost_price' => null]);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$this->line($order, $this->hammer), 1]]), $before);
    }

    public function test_an_invoice_with_only_free_lines_but_a_charged_total_is_refused(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2, 'unit_price' => 0]], ['manual_total' => 50]);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$this->line($order, $this->hammer), 1]]), $before)
            ->assertJsonPath('errors.order.0', __('messages.return_free_lines_cancel_instead'));
    }

    // ─── Settlement: what happens to the leftover ───────────────────────────

    public function test_a_leftover_needs_a_settlement(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$this->line($order, $this->hammer), 1]], null, ['settlement' => null]), $before)
            ->assertJsonPath('errors.settlement.0', __('messages.return_settlement_required', ['amount' => '50.00']));
    }

    public function test_no_leftover_needs_no_settlement(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);

        $this->giveBack($order, [[$this->line($order, $this->hammer), 1]], null, ['settlement' => null])->assertStatus(201)
            ->assertJsonPath('data.offset_amount', '50.00')
            ->assertJsonPath('data.cash_amount', '0.00')
            ->assertJsonPath('data.credit_amount', '0.00');
    }

    public function test_an_unknown_settlement_is_refused(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$this->line($order, $this->hammer), 1]], null, ['settlement' => 'voucher']), $before)
            ->assertJsonValidationErrors('settlement');
    }

    public function test_cash_pays_the_whole_leftover_after_the_offsets(): void
    {
        $older = $this->sell([['product_id' => $this->nails->id, 'quantity' => 6]]);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);

        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]], null, ['settlement' => 'cash'])->assertStatus(201)
            ->assertJsonPath('data.total_value', '50.00')
            ->assertJsonPath('data.offset_amount', '30.00')
            ->assertJsonPath('data.cash_amount', '20.00')
            ->assertJsonPath('data.credit_amount', '0.00')
            ->json('data.id');

        $this->assertDatabaseHas('payments', ['order_id' => $older->id, 'method' => 'return_offset', 'amount' => 30, 'customer_return_id' => $returnId]);
        $this->assertEquals(20, $this->ledgerFor($returnId, 'CREDIT_APPLY'));
        $this->assertEquals(20, $this->ledgerFor($returnId, 'CREDIT_PAYOUT'));
        $this->assertEquals(0, $this->balance());
    }

    public function test_cash_never_pays_out_credit_the_customer_already_had(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);
        $line = $this->line($order, $this->hammer);
        $this->giveBack($order, [[$line, 1]], null, ['settlement' => 'credit'])->assertStatus(201);
        $this->assertEquals(-50, $this->balance());

        $returnId = $this->giveBack($order, [[$line, 1]], null, ['settlement' => 'cash'])->assertStatus(201)->json('data.id');

        $this->assertEquals(50, $this->ledgerFor($returnId, 'CREDIT_PAYOUT'));
        $this->assertEquals(-50, $this->balance());
    }

    // ─── Walk-in returns (D36) ──────────────────────────────────────────────

    public function test_a_walk_in_return_is_paid_in_cash_whatever_the_settlement_says(): void
    {
        $walkIn = $this->walkIn();
        $order  = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]], ['pay_immediately' => true, 'payment_method' => 'cash'], $walkIn);

        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]], $this->staff, ['settlement' => 'credit'])->assertStatus(201)
            ->assertJsonPath('data.offset_amount', '0.00')
            ->assertJsonPath('data.cash_amount', '50.00')
            ->assertJsonPath('data.credit_amount', '0.00')
            ->json('data.id');

        $this->assertEquals(50, $this->ledgerFor($returnId, 'CREDIT_APPLY'));
        $this->assertEquals(50, $this->ledgerFor($returnId, 'CREDIT_PAYOUT'));
        $this->assertEquals(0, $this->balance($walkIn));
    }

    public function test_a_walk_in_return_first_pays_its_own_invoice_and_never_another_walk_ins(): void
    {
        $walkIn   = $this->walkIn();
        $stranger = $this->sell([['product_id' => $this->nails->id, 'quantity' => 6]], [], $walkIn);
        $order    = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]], [], $walkIn);
        $this->pay($order, 60);
        $balanceBefore = $this->balance($walkIn);

        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]], null, ['settlement' => null])->assertStatus(201)
            ->assertJsonPath('data.offset_amount', '40.00')
            ->assertJsonPath('data.cash_amount', '10.00')
            ->assertJsonPath('data.credit_amount', '0.00')
            ->json('data.id');

        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'method' => 'return_offset', 'amount' => 40, 'customer_return_id' => $returnId]);
        $this->assertDatabaseMissing('payments', ['order_id' => $stranger->id, 'method' => 'return_offset']);
        $this->assertEquals(10, $this->ledgerFor($returnId, 'CREDIT_PAYOUT'));
        $this->assertEquals($balanceBefore - 40, $this->balance($walkIn));
    }

    // ─── The staff cash switch ──────────────────────────────────────────────

    public function test_staff_give_cash_while_the_switch_is_on(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);

        $this->giveBack($order, [[$this->line($order, $this->hammer), 1]], $this->staff, ['settlement' => 'cash'])->assertStatus(201)
            ->assertJsonPath('data.cash_amount', '50.00');
    }

    public function test_with_the_switch_off_staff_cannot_give_cash_but_can_give_credit(): void
    {
        $this->staffCashRefunds(false);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 4]]);
        $this->pay($order, 200);
        $line   = $this->line($order, $this->hammer);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$line, 1]], $this->staff, ['settlement' => 'cash']), $before, 403)
            ->assertJsonPath('message', __('messages.staff_cash_refunds_disabled'));

        $this->giveBack($order, [[$line, 1]], $this->staff, ['settlement' => 'credit'])->assertStatus(201);
        $this->giveBack($order, [[$line, 1]], $this->manager, ['settlement' => 'cash'])->assertStatus(201);
        $this->giveBack($order, [[$line, 1]], $this->admin, ['settlement' => 'cash'])->assertStatus(201);
    }

    public function test_with_the_switch_off_staff_can_still_take_a_return_that_only_pays_invoices(): void
    {
        $this->staffCashRefunds(false);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);

        $this->giveBack($order, [[$this->line($order, $this->hammer), 1]], $this->staff, ['settlement' => 'cash'])->assertStatus(201)
            ->assertJsonPath('data.offset_amount', '50.00')
            ->assertJsonPath('data.cash_amount', '0.00');
    }

    public function test_with_the_switch_off_staff_cannot_take_a_walk_in_return_that_pays_cash(): void
    {
        $this->staffCashRefunds(false);
        $order  = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]], ['pay_immediately' => true, 'payment_method' => 'cash'], $this->walkIn());
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$this->line($order, $this->hammer), 1]], $this->staff), $before, 403);
        $this->giveBack($order, [[$this->line($order, $this->hammer), 1]], $this->manager)->assertStatus(201);
    }

    // ─── Who ────────────────────────────────────────────────────────────────

    public function test_staff_and_managers_return_on_their_own_store_only(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 4]]);
        $line  = $this->line($order, $this->hammer);

        $this->giveBack($order, [[$line, 1]], $this->staff)->assertStatus(201);
        $this->giveBack($order, [[$line, 1]], $this->manager)->assertStatus(201);

        $otherStore   = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $otherManager = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $otherStore->id, 'role' => 'store_manager']);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$line, 1]], $otherManager), $before, 403);
    }

    public function test_another_shops_invoice_is_not_found(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $before = $this->snapshot();

        $this->assertRefused($this->giveBack($order, [[$this->line($order, $this->hammer), 1]], $outsider), $before, 404);
    }

    // ─── Numbers and records ────────────────────────────────────────────────

    public function test_return_numbers_count_per_shop(): void
    {
        $year  = now(LocalDateRange::businessTimezone())->year;
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 4]]);
        $line  = $this->line($order, $this->hammer);

        $this->giveBack($order, [[$line, 1]])->assertJsonPath('data.return_number', "R{$year}-001");
        $this->giveBack($order, [[$line, 1]])->assertJsonPath('data.return_number', "R{$year}-002");
    }

    public function test_the_money_summary_matches_the_payments_and_ledger(): void
    {
        $older = $this->sell([['product_id' => $this->nails->id, 'quantity' => 6]]);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);

        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 2]])->assertStatus(201)->json('data.id');
        $return   = CustomerReturn::findOrFail($returnId);

        $offsets = (float) DB::table('payments')->where('customer_return_id', $returnId)->sum('amount');
        $credit  = (float) DB::table('ledger_entries')->where('type', 'CREDIT_APPLY')
            ->where('reference_type', 'customer_return')->where('reference_id', $returnId)->sum('amount');
        $payout  = (float) DB::table('ledger_entries')->where('type', 'CREDIT_PAYOUT')
            ->where('reference_type', 'customer_return')->where('reference_id', $returnId)->sum('amount');
        $offsetEntries = (float) DB::table('ledger_entries')->where('type', 'PAYMENT')->where('reference_type', 'payment')
            ->whereIn('reference_id', DB::table('payments')->where('customer_return_id', $returnId)->pluck('id'))->sum('amount');

        $this->assertEquals([100.0, 30.0, 0.0, 70.0], [(float) $return->total_value, (float) $return->offset_amount, (float) $return->cash_amount, (float) $return->credit_amount]);
        $this->assertEquals((float) $return->offset_amount, $offsets);
        $this->assertEquals((float) $return->offset_amount, $offsetEntries);
        $this->assertEquals((float) $return->credit_amount + (float) $return->cash_amount, $credit);
        $this->assertEquals((float) $return->cash_amount, $payout);
        $this->assertEquals(-70, $this->balance());
    }

    // ─── The freeze (D2, D5, D38) ───────────────────────────────────────────

    public function test_an_invoice_with_an_active_return_cannot_be_cancelled(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);
        $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201);
        $before = $this->snapshot();

        $this->actingAs($this->admin)->getJson("/api/orders/{$order->id}/cancellation")->assertOk()
            ->assertJsonPath('data.blocked_reason', 'has_returns');
        $this->assertRefused($this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/cancel", ['settlement' => 'credit']), $before)
            ->assertJsonPath('errors.order.0', __('messages.order_has_returns_locked'));
    }

    public function test_an_invoice_that_received_an_offset_cannot_be_cancelled(): void
    {
        $older = $this->sell([['product_id' => $this->nails->id, 'quantity' => 6]]);
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->pay($order, 100);
        $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201);
        $before = $this->snapshot();

        $this->assertRefused($this->actingAs($this->admin)->postJson("/api/orders/{$older->id}/cancel"), $before)
            ->assertJsonPath('errors.order.0', __('messages.cancel_has_return_offset'));
    }

    public function test_an_invoice_with_an_active_return_keeps_its_date_but_notes_can_change(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201);
        $yesterday = LocalDateRange::today(LocalDateRange::businessTimezone())->subDay()->toDateString();

        $this->actingAs($this->admin)->patchJson("/api/orders/{$order->id}", ['order_date' => $yesterday])
            ->assertStatus(422)->assertJsonPath('message', __('messages.order_has_returns_locked'));
        $this->actingAs($this->admin)->patchJson("/api/orders/{$order->id}", ['notes' => 'returned one'])->assertOk();

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'order_date' => $this->today(), 'notes' => 'returned one']);
    }

    public function test_a_reversed_return_no_longer_freezes_the_invoice(): void
    {
        $order = $this->sell([['product_id' => $this->hammer->id, 'quantity' => 2]]);
        $returnId = $this->giveBack($order, [[$this->line($order, $this->hammer), 1]])->assertStatus(201)->json('data.id');
        DB::table('customer_returns')->where('id', $returnId)->update(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by' => $this->admin->id]);
        $yesterday = LocalDateRange::today(LocalDateRange::businessTimezone())->subDay()->toDateString();

        $this->actingAs($this->admin)->patchJson("/api/orders/{$order->id}", ['order_date' => $yesterday])->assertOk();
        $this->actingAs($this->admin)->getJson("/api/orders/{$order->id}/cancellation")->assertOk()
            ->assertJsonPath('data.blocked_reason', null);
    }
}
