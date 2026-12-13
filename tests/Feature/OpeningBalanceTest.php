<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Services\OpeningBalanceService;
use App\Support\LocalDateRange;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private User $admin;
    private Customer $customer;
    private Product $product;
    private OpeningBalanceService $openings;
    private LedgerService $ledger;

    private const EVE = '2026-12-31';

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

        $this->openings = app(OpeningBalanceService::class);
        $this->ledger   = app(LedgerService::class);
    }

    private function open(float $amount, ?Customer $customer = null): Order
    {
        return $this->openings->openCustomer($customer ?? $this->customer, $this->store->id, $amount, self::EVE, $this->admin);
    }

    private function sell(int $pieces): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id' => $this->store->id, 'customer_id' => $this->customer->id,
            'order_date' => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items' => [['product_id' => $this->product->id, 'quantity' => $pieces]],
        ])->assertStatus(201)->json('id');

        return Order::findOrFail($id);
    }

    private function balance(): float
    {
        return $this->ledger->getBalance($this->tenant->id, $this->customer->id);
    }

    private function assertRefused(callable $action, string $field): void
    {
        $orders = Order::withTrashed()->count();
        $entries = LedgerEntry::count();

        try {
            $action();
            $this->fail('Expected the opening balance to be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }

        $this->assertSame($orders, Order::withTrashed()->count(), 'A refused opening writes no order.');
        $this->assertSame($entries, LedgerEntry::count(), 'A refused opening writes no ledger entry.');
    }

    public function test_an_opening_balance_is_an_item_less_invoice_with_one_charge(): void
    {
        $order = $this->open(1000);

        $this->assertSame(Order::KIND_OPENING, $order->kind);
        $this->assertTrue($order->isOpening());
        $this->assertSame('OB-001', $order->invoice_number);
        $this->assertEquals(1000, $order->total);
        $this->assertSame(self::EVE, (string) $order->fresh()->order_date);
        $this->assertSame($this->store->id, $order->store_id);
        $this->assertSame(0, $order->items()->count());

        $entries = LedgerEntry::where('customer_id', $this->customer->id)->get();
        $this->assertCount(1, $entries);
        $this->assertSame('ORDER_CHARGE', $entries->first()->type);
        $this->assertEquals(1000, $entries->first()->amount);
        $this->assertSame($order->id, (int) $entries->first()->reference_id);
        $this->assertEquals(1000, $this->balance());
    }

    public function test_a_second_active_opening_for_the_same_customer_is_refused(): void
    {
        $this->open(1000);

        $this->assertRefused(fn () => $this->open(500), 'customer');
        $this->assertSame(1, Order::opening()->count());
    }

    public function test_a_cancelled_opening_can_be_replaced_and_stays_in_history(): void
    {
        $first = $this->open(1000);
        $this->actingAs($this->admin)->postJson("/api/orders/{$first->id}/cancel")->assertOk();

        $replacement = $this->open(1500);

        $this->assertSoftDeleted('orders', ['id' => $first->id]);
        $this->assertSame('OB-002', $replacement->invoice_number);
        $this->assertEquals(1500, $this->balance());
    }

    public function test_the_database_refuses_a_second_active_opening_written_around_the_service(): void
    {
        $this->open(1000);

        $this->expectException(QueryException::class);

        Order::create([
            'tenant_id' => $this->tenant->id, 'store_id' => $this->store->id,
            'customer_id' => $this->customer->id, 'invoice_number' => 'OB-999',
            'kind' => Order::KIND_OPENING, 'total' => 500, 'order_date' => self::EVE,
        ]);
    }

    public function test_a_customer_who_already_has_an_invoice_is_refused(): void
    {
        $this->sell(1);

        $this->assertRefused(fn () => $this->open(1000), 'customer');
    }

    public function test_a_customer_with_only_a_cancelled_invoice_is_refused(): void
    {
        $sale = $this->sell(1);
        $this->actingAs($this->admin)->postJson("/api/orders/{$sale->id}/cancel")->assertOk();

        $this->assertRefused(fn () => $this->open(1000), 'customer');
    }

    public function test_a_customer_with_credit_but_no_invoice_is_refused(): void
    {
        $this->actingAs($this->admin)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id, 'amount' => 200, 'method' => 'cash',
        ])->assertStatus(201);

        $this->assertRefused(fn () => $this->open(1000), 'customer');
    }

    public function test_the_walk_in_customer_is_refused(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);

        $this->assertRefused(fn () => $this->open(1000, $walkIn), 'customer');
    }

    public function test_a_zero_or_negative_amount_is_refused(): void
    {
        $this->assertRefused(fn () => $this->open(0), 'amount');
        $this->assertRefused(fn () => $this->open(-50), 'amount');
    }

    public function test_a_store_of_another_shop_is_refused(): void
    {
        $otherStore = Store::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);

        $this->assertRefused(
            fn () => $this->openings->openCustomer($this->customer, $otherStore->id, 1000, self::EVE, $this->admin),
            'store_id',
        );
    }

    public function test_opening_numbers_count_up_and_leave_normal_invoice_numbers_alone(): void
    {
        $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->assertSame('OB-001', $this->open(100, $other)->invoice_number);
        $this->assertSame('OB-002', $this->open(200)->invoice_number);

        $year = now(LocalDateRange::businessTimezone())->year;
        $this->assertSame("{$year}-001", $this->sell(1)->invoice_number);
    }

    public function test_a_payment_pays_the_opening_balance_without_creating_credit(): void
    {
        $order = $this->open(1000);

        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $order->id, 'customer_id' => $this->customer->id, 'amount' => 400, 'method' => 'cash',
        ])->assertStatus(201);

        $this->assertEquals(600, $this->balance());
        $this->assertSame(0, LedgerEntry::where('customer_id', $this->customer->id)->where('type', 'CREDIT_APPLY')->count());
        $this->actingAs($this->admin)->getJson("/api/orders/{$order->id}")->assertJsonPath('amount_remaining', 600);
    }

    public function test_the_opening_balance_is_paid_before_a_later_invoice(): void
    {
        $opening = $this->open(1000);
        $sale = $this->sell(3);

        $this->actingAs($this->admin)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id, 'amount' => 1100, 'method' => 'cash',
        ])->assertStatus(201);

        $this->actingAs($this->admin)->getJson("/api/orders/{$opening->id}")->assertJsonPath('amount_remaining', 0);
        $this->actingAs($this->admin)->getJson("/api/orders/{$sale->id}")->assertJsonPath('amount_remaining', 200);
    }

    public function test_cancelling_an_unpaid_opening_brings_the_balance_back_to_zero(): void
    {
        $order = $this->open(1000);

        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/cancel")->assertOk();

        $this->assertSoftDeleted('orders', ['id' => $order->id]);
        $this->assertEquals(0, $this->balance());
    }
}
