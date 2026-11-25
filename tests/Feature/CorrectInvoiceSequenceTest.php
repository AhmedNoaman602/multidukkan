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
use App\Services\LedgerService;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Correct invoice is two existing calls in a row, made by the order screen: cancel the old invoice
 * (store credit for a customer, cash for walk-in), then create the corrected one with the old lines'
 * prices. For a customer the balance moves by exactly new total − old total and no cash moves;
 * what was paid carries over to the corrected invoice. For walk-in, cash moves by that difference.
 */
class CorrectInvoiceSequenceTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Warehouse $shelf;
    protected User $admin;
    protected Customer $customer;
    protected Customer $walkIn;
    protected Product $product;
    protected LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->store  = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->shelf  = Warehouse::factory()->shelf()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
        ]);
        $this->admin = User::factory()->create([
            'tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin',
        ]);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->walkIn   = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);

        // List price 50 a piece, cost 10.
        $this->product = Product::factory()->create([
            'tenant_id'  => $this->tenant->id,
            'price'      => 50,
            'cost_price' => 10,
        ]);
        Inventory::factory()->create([
            'tenant_id'    => $this->tenant->id,
            'warehouse_id' => $this->shelf->id,
            'product_id'   => $this->product->id,
            'quantity'     => 100,
        ]);
        $this->ledger = app(LedgerService::class);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function sell(Customer $customer, int $pieces, float $unitPrice, array $extra = []): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', array_merge([
            'store_id'    => $this->store->id,
            'customer_id' => $customer->id,
            'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items'       => [['product_id' => $this->product->id, 'quantity' => $pieces, 'unit_price' => $unitPrice]],
        ], $extra))->assertStatus(201)->json('id');

        return Order::findOrFail($id);
    }

    private function payCash(Order $order, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id'    => $order->id,
            'customer_id' => $order->customer_id,
            'amount'      => $amount,
            'method'      => 'cash',
        ])->assertStatus(201);
    }

    private function giveCredit(float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id,
            'amount'      => $amount,
            'method'      => 'cash',
        ])->assertStatus(201);
    }

    /** What the screen does: read the preview, cancel with the only sensible settlement, create the corrected invoice. */
    private function correct(Order $old, int $pieces, float $unitPrice, array $extra = []): Order
    {
        $summary = $this->actingAs($this->admin)
            ->getJson("/api/orders/{$old->id}/cancellation")
            ->assertOk()
            ->json('data');

        $settlement = $summary['settlement_required']
            ? (in_array('credit', $summary['settlements'], true) ? 'credit' : 'cash')
            : null;

        $this->actingAs($this->admin)
            ->postJson("/api/orders/{$old->id}/cancel", $settlement === null ? [] : ['settlement' => $settlement])
            ->assertOk();

        return $this->sell(Customer::findOrFail($old->customer_id), $pieces, $unitPrice, $extra);
    }

    private function balance(Customer $customer): float
    {
        return $this->ledger->getBalance($this->tenant->id, $customer->id);
    }

    /** Cash in the drawer for this customer: cash received net of refunds, minus credit paid out. */
    private function netCash(Customer $customer): float
    {
        $received = (float) DB::table('payments')->where('customer_id', $customer->id)->where('counts_as_cash', true)
            ->sum(DB::raw('amount - COALESCE(refunded_amount, 0)'));
        $paidOut = (float) DB::table('ledger_entries')->where('customer_id', $customer->id)
            ->where('type', 'CREDIT_PAYOUT')->sum('amount');

        return round($received - $paidOut, 2);
    }

    private function stock(): int
    {
        return (int) Inventory::where('product_id', $this->product->id)->sum('quantity');
    }

    // ─── Scenarios ───────────────────────────────────────────────────────────

    public function test_a_partly_paid_customer_invoice_corrected_to_a_lower_price(): void
    {
        $old = $this->sell($this->customer, 2, 50);
        $this->payCash($old, 60);
        $balanceBefore = $this->balance($this->customer);
        $cashBefore    = $this->netCash($this->customer);
        $stockBefore   = $this->stock();

        $new = $this->correct($old, 2, 45);

        $this->assertEquals(90, (float) $new->total, 'The corrected invoice keeps the price it was given, not the list price.');
        $this->assertEqualsWithDelta($balanceBefore + (90 - 100), $this->balance($this->customer), 0.001);
        $this->assertEquals(30, $this->balance($this->customer), 'Owed 40 on 100; owes 30 on 90.');
        $this->assertEquals($cashBefore, $this->netCash($this->customer), 'No cash moves when a customer invoice is corrected.');
        $this->assertSame($stockBefore, $this->stock(), 'Same quantity: the stock ends where it was.');
        $this->assertSoftDeleted('orders', ['id' => $old->id]);

        $this->actingAs($this->admin)->getJson("/api/orders/{$new->id}")
            ->assertOk()
            ->assertJsonPath('paid', 60)
            ->assertJsonPath('amount_remaining', 30);
    }

    public function test_a_customer_invoice_paid_with_cash_and_store_credit_corrected_to_a_higher_price(): void
    {
        $this->giveCredit(40);
        $old = $this->sell($this->customer, 2, 50);
        $this->payCash($old, 60);
        $this->assertEquals(0, $this->balance($this->customer), 'Setup: 40 credit + 60 cash settle the 100.');
        $cashBefore  = $this->netCash($this->customer);
        $stockBefore = $this->stock();

        $new = $this->correct($old, 3, 40);

        $this->assertEquals(120, (float) $new->total);
        $this->assertEquals(20, $this->balance($this->customer), 'Balance moves by 120 − 100.');
        $this->assertEquals($cashBefore, $this->netCash($this->customer));
        $this->assertSame($stockBefore - 1, $this->stock(), 'One more piece leaves the shelf.');
    }

    public function test_a_walk_in_invoice_paid_in_cash_is_corrected_in_cash(): void
    {
        $old = $this->sell($this->walkIn, 2, 50, ['pay_immediately' => true]);
        $cashBefore  = $this->netCash($this->walkIn);
        $stockBefore = $this->stock();
        $this->assertEquals(100, $cashBefore, 'Setup: paid in full at the counter.');

        $new = $this->correct($old, 2, 45, ['pay_immediately' => true]);

        $this->assertEquals(90, (float) $new->total);
        $this->assertEquals(0, $this->balance($this->walkIn), 'Walk-in never holds a balance.');
        $this->assertEquals($cashBefore + (90 - 100), $this->netCash($this->walkIn), 'Cash moves by 90 − 100.');
        $this->assertSame($stockBefore, $this->stock());
    }

    public function test_an_unpaid_invoice_needs_no_settlement(): void
    {
        $old = $this->sell($this->customer, 2, 50);

        $new = $this->correct($old, 1, 50);

        $this->assertEquals(50, $this->balance($this->customer));
        $this->assertEquals(0, $this->netCash($this->customer));
        $this->assertSoftDeleted('orders', ['id' => $old->id]);
        $this->assertNotSame($old->invoice_number, $new->invoice_number, 'A correction gets a new invoice number.');
    }
}
