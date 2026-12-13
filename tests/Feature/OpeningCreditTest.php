<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Services\OpeningBalanceService;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Credit a customer had in the old program (paid in advance) comes in as one CREDIT_APPLY marked
 * opening, dated the eve of go-live. The next sale spends it like any other credit.
 */
class OpeningCreditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private User $admin;
    private Customer $customer;
    private Product $product;
    private OpeningBalanceService $openings;
    private LedgerService $ledger;
    private string $today;
    private string $eve;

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
        $this->today    = LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();
        $this->eve      = LocalDateRange::today(LocalDateRange::businessTimezone())->subDay()->toDateString();
    }

    private function credit(float $amount = 200, ?Customer $customer = null): LedgerEntry
    {
        return $this->openings->openCustomerCredit($customer ?? $this->customer, $this->store->id, $amount, $this->eve, $this->admin);
    }

    private function debt(float $amount = 1000): Order
    {
        return $this->openings->openCustomer($this->customer, $this->store->id, $amount, $this->eve, $this->admin);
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

    private function balance(): float
    {
        return $this->ledger->getBalance($this->tenant->id, $this->customer->id);
    }

    private function statement(string $from, string $to)
    {
        return $this->actingAs($this->admin)
            ->getJson("/api/customers/{$this->customer->id}/statement?from={$from}&to={$to}")
            ->assertOk();
    }

    private function assertRefused(callable $action, string $field): void
    {
        $orders  = Order::withTrashed()->count();
        $entries = LedgerEntry::count();

        try {
            $action();
            $this->fail('Expected the opening credit to be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }

        $this->assertSame($orders, Order::withTrashed()->count(), 'A refused opening writes no order.');
        $this->assertSame($entries, LedgerEntry::count(), 'A refused opening writes no ledger entry.');
    }

    public function test_an_opening_credit_is_one_credit_entry_dated_the_eve(): void
    {
        $entry = $this->credit(200);

        $this->assertSame('CREDIT_APPLY', $entry->type);
        $this->assertSame('opening', $entry->reference_type);
        $this->assertEquals(200, $entry->amount);
        $this->assertSame($this->store->id, $entry->store_id);
        $this->assertSame(1, LedgerEntry::where('customer_id', $this->customer->id)->count());
        $this->assertSame(0, Order::withTrashed()->count());
        $this->assertEquals(-200, $this->balance());

        $day = $entry->fresh()->created_at->setTimezone(LocalDateRange::businessTimezone())->toDateString();
        $this->assertSame($this->eve, $day);
    }

    public function test_the_next_sale_spends_the_opening_credit(): void
    {
        $this->credit(200);

        $sale = $this->sell(3);

        $this->assertEquals(100, $this->balance());
        $this->assertSame(1, Payment::where('order_id', $sale->id)->where('method', 'credit')->count());
        $this->actingAs($this->admin)->getJson("/api/orders/{$sale->id}")->assertJsonPath('amount_remaining', 100);
    }

    public function test_a_second_opening_credit_is_refused(): void
    {
        $this->credit(200);

        $this->assertRefused(fn () => $this->credit(50), 'customer');
    }

    public function test_an_opening_credit_after_an_opening_debt_is_refused(): void
    {
        $this->debt();

        $this->assertRefused(fn () => $this->credit(), 'customer');
    }

    public function test_an_opening_debt_after_an_opening_credit_is_refused(): void
    {
        $this->credit();

        $this->assertRefused(fn () => $this->debt(), 'customer');
    }

    public function test_a_customer_with_an_invoice_is_refused(): void
    {
        $this->sell(1);

        $this->assertRefused(fn () => $this->credit(), 'customer');
    }

    public function test_a_customer_with_a_payment_credit_is_refused(): void
    {
        $this->actingAs($this->admin)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id, 'amount' => 200, 'method' => 'cash',
        ])->assertStatus(201);

        $this->assertRefused(fn () => $this->credit(), 'customer');
    }

    public function test_the_walk_in_customer_is_refused(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);

        $this->assertRefused(fn () => $this->credit(200, $walkIn), 'customer');
    }

    public function test_a_zero_or_negative_amount_is_refused(): void
    {
        $this->assertRefused(fn () => $this->credit(0), 'amount');
        $this->assertRefused(fn () => $this->credit(-10), 'amount');
    }

    public function test_a_store_of_another_shop_is_refused(): void
    {
        $otherStore = Store::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);

        $this->assertRefused(
            fn () => $this->openings->openCustomerCredit($this->customer, $otherStore->id, 200, $this->eve, $this->admin),
            'store_id',
        );
    }

    public function test_the_statement_shows_an_opening_credit_row_on_the_eve(): void
    {
        $this->credit(200);

        $response = $this->statement($this->eve, $this->eve)
            ->assertJsonPath('data.summary.opening_credit', '200.00')
            ->assertJsonPath('data.summary.opening', '0.00')
            ->assertJsonPath('data.summary.received', '0.00')
            ->assertJsonPath('data.closing', '-200.00');

        $rows = $response->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertSame('opening', $rows[0]['kind']);
        $this->assertSame($this->eve, $rows[0]['date']);
        $this->assertSame('200.00', $rows[0]['credit']);
    }

    public function test_a_statement_from_go_live_day_starts_with_the_credit(): void
    {
        $this->credit(200);

        $this->statement($this->today, $this->today)
            ->assertJsonPath('data.opening', '-200.00')
            ->assertJsonCount(0, 'data.rows');
    }

    public function test_dashboard_total_owed_leaves_the_credit_out(): void
    {
        $this->credit(200);

        $this->actingAs($this->admin)->getJson('/api/dashboard?period=today')
            ->assertOk()
            ->assertJsonPath('stats.total_owed', 0);
    }
}
