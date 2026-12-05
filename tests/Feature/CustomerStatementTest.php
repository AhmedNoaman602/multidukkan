<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

    private function openingOn(string $date): float
    {
        return $this->ledger->balanceBefore($this->tenant->id, $this->customer->id, $date);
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
}
