<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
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
use App\Models\IdempotencyKey;
use App\Services\LedgerService;

// A payment request whose response was lost is retried with the same Idempotency-Key.
// Concurrent retries (two processes, real MySQL locks) are in tests/Concurrency/ConcurrencyTest.
class PaymentRetryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private Store $store;
    private Warehouse $warehouse;
    private Customer $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant    = Tenant::factory()->create();
        $this->user      = User::factory()->create([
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

    private function unpaidOrder(float $total, ?Customer $customer = null): Order
    {
        $customer ??= $this->customer;

        $order = Order::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'store_id'    => $this->store->id,
            'customer_id' => $customer->id,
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
            'customer_id'    => $customer->id,
            'store_id'       => $this->store->id,
            'order_id'       => $order->id,
            'amount'         => $total,
            'invoice_number' => $order->invoice_number,
            'user_id'        => $this->user->id,
        ]);

        return $order;
    }

    private function pay(string $uri, array $body, ?string $key, ?User $user = null): TestResponse
    {
        $headers = $key === null ? [] : ['Idempotency-Key' => $key];

        return $this->actingAs($user ?? $this->user)->withHeaders($headers)->postJson($uri, $body);
    }

    private function directBody(Order $order, float $amount): array
    {
        return [
            'order_id'    => $order->id,
            'customer_id' => $order->customer_id,
            'amount'      => $amount,
            'method'      => 'cash',
        ];
    }

    private function autoBody(float $amount, ?Customer $customer = null): array
    {
        return [
            'customer_id' => ($customer ?? $this->customer)->id,
            'amount'      => $amount,
            'method'      => 'cash',
        ];
    }

    private function balance(?Customer $customer = null): float
    {
        return app(LedgerService::class)->getBalance($this->tenant->id, ($customer ?? $this->customer)->id);
    }

    private function ledgerCount(string $type): int
    {
        return LedgerEntry::where('customer_id', $this->customer->id)->where('type', $type)->count();
    }

    public function test_retried_direct_payment_is_saved_once_and_returns_the_original(): void
    {
        $order = $this->unpaidOrder(500);
        $key   = (string) Str::uuid();

        $first = $this->pay('/api/payments', $this->directBody($order, 200), $key)->assertStatus(201);
        $balanceAfterFirst = $this->balance();

        $retry = $this->pay('/api/payments', $this->directBody($order, 200), $key)->assertStatus(201);

        $retry->assertJsonPath('payment.id', $first->json('payment.id'));
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());
        $this->assertSame(1, $this->ledgerCount('PAYMENT'));
        $this->assertEquals(300, $balanceAfterFirst);
        $this->assertEquals($balanceAfterFirst, $this->balance());
        $this->assertSame(1, IdempotencyKey::count());
    }

    public function test_retried_direct_payment_with_excess_does_not_repeat_the_fifo_or_credit(): void
    {
        $older = $this->unpaidOrder(100);
        $order = $this->unpaidOrder(100);
        $key   = (string) Str::uuid();

        // 250 on the newer order: 100 on it, 100 FIFO to the older one, 50 credit.
        $this->pay('/api/payments', $this->directBody($order, 250), $key)->assertStatus(201);
        $this->pay('/api/payments', $this->directBody($order, 250), $key)->assertStatus(201);

        $this->assertSame(2, Payment::where('customer_id', $this->customer->id)->count());
        $this->assertSame(1, Payment::where('order_id', $older->id)->count());
        $this->assertSame(2, $this->ledgerCount('PAYMENT'));
        $this->assertSame(1, $this->ledgerCount('CREDIT_APPLY'));
        $this->assertEquals(-50, $this->balance());
    }

    public function test_retried_auto_payment_does_not_double_the_credit(): void
    {
        $order = $this->unpaidOrder(100);
        $key   = (string) Str::uuid();

        $first = $this->pay('/api/payments/auto', $this->autoBody(150), $key)->assertStatus(201);
        $retry = $this->pay('/api/payments/auto', $this->autoBody(150), $key)->assertStatus(201);

        $this->assertSame($first->json('payments.*.id'), $retry->json('payments.*.id'));
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());
        $this->assertSame(1, $this->ledgerCount('PAYMENT'));
        $this->assertSame(1, $this->ledgerCount('CREDIT_APPLY'));
        $this->assertEquals(50, app(LedgerService::class)->getCreditBalance($this->tenant->id, $this->customer->id));
        $this->assertEquals(-50, $this->balance());
    }

    public function test_retried_auto_payment_that_only_made_credit_replays_without_new_credit(): void
    {
        $key = (string) Str::uuid();

        $this->pay('/api/payments/auto', $this->autoBody(80), $key)->assertStatus(201)->assertJsonCount(0, 'payments');
        $this->pay('/api/payments/auto', $this->autoBody(80), $key)->assertStatus(201)->assertJsonCount(0, 'payments');

        $this->assertSame(1, $this->ledgerCount('CREDIT_APPLY'));
        $this->assertEquals(-80, $this->balance());
    }

    public function test_same_key_with_a_different_amount_is_a_conflict(): void
    {
        $order = $this->unpaidOrder(500);
        $key   = (string) Str::uuid();

        $this->pay('/api/payments', $this->directBody($order, 100), $key)->assertStatus(201);
        $this->pay('/api/payments', $this->directBody($order, 200), $key)
            ->assertStatus(409)
            ->assertJsonPath('message', __('messages.idempotency_key_reused'));

        $this->assertSame(1, Payment::count());
        $this->assertEquals(100, Payment::sum('amount'));
        $this->assertSame(1, $this->ledgerCount('PAYMENT'));
        $this->assertEquals(400, $this->balance());
    }

    public function test_retry_with_a_different_method_after_a_lost_response_is_a_conflict_not_a_second_payment(): void
    {
        $order = $this->unpaidOrder(500);
        $key   = (string) Str::uuid();

        $this->pay('/api/payments', $this->directBody($order, 100), $key)->assertStatus(201);
        $this->pay('/api/payments', ['method' => 'instapay'] + $this->directBody($order, 100), $key)
            ->assertStatus(409);

        $this->assertSame(1, Payment::count());
        $this->assertSame('cash', Payment::first()->method);
        $this->assertSame(1, $this->ledgerCount('PAYMENT'));
        $this->assertEquals(400, $this->balance());
    }

    public function test_same_key_for_another_order_of_the_same_customer_is_a_conflict(): void
    {
        $order = $this->unpaidOrder(500);
        $next  = $this->unpaidOrder(300);
        $key   = (string) Str::uuid();

        $this->pay('/api/payments', $this->directBody($order, 100), $key)->assertStatus(201);
        $this->pay('/api/payments', $this->directBody($next, 100), $key)->assertStatus(409);

        $this->assertSame(0, Payment::where('order_id', $next->id)->count());
        $this->assertEquals(700, $this->balance());
    }

    public function test_same_key_for_another_customer_is_a_conflict(): void
    {
        $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->unpaidOrder(500);
        $otherOrder = $this->unpaidOrder(500, $other);
        $key = (string) Str::uuid();

        $this->pay('/api/payments/auto', $this->autoBody(100), $key)->assertStatus(201);
        $this->pay('/api/payments', $this->directBody($otherOrder, 100), $key)->assertStatus(409);
        $this->pay('/api/payments/auto', $this->autoBody(100, $other), $key)->assertStatus(409);

        $this->assertSame(0, Payment::where('customer_id', $other->id)->count());
        $this->assertEquals(500, $this->balance($other));
    }

    public function test_same_key_on_the_other_payment_endpoint_is_a_conflict(): void
    {
        $order = $this->unpaidOrder(500);
        $key   = (string) Str::uuid();

        $this->pay('/api/payments', $this->directBody($order, 100), $key)->assertStatus(201);
        $this->pay('/api/payments/auto', $this->autoBody(100), $key)->assertStatus(409);

        $this->assertSame(1, Payment::count());
        $this->assertEquals(400, $this->balance());
    }

    public function test_two_separate_payments_with_the_same_amount_are_both_saved(): void
    {
        $order = $this->unpaidOrder(500);

        $this->pay('/api/payments', $this->directBody($order, 100), (string) Str::uuid())->assertStatus(201);
        $this->pay('/api/payments', $this->directBody($order, 100), (string) Str::uuid())->assertStatus(201);

        $this->assertSame(2, Payment::where('order_id', $order->id)->count());
        $this->assertSame(2, $this->ledgerCount('PAYMENT'));
        $this->assertEquals(300, $this->balance());
    }

    public function test_requests_without_a_key_keep_working_as_before(): void
    {
        $order = $this->unpaidOrder(500);

        $this->pay('/api/payments', $this->directBody($order, 100), null)->assertStatus(201);
        $this->pay('/api/payments', $this->directBody($order, 100), null)->assertStatus(201);
        $this->pay('/api/payments/auto', $this->autoBody(100), null)->assertStatus(201);

        $this->assertSame(3, Payment::count());
        $this->assertSame(0, IdempotencyKey::count());
    }

    public function test_the_same_key_in_another_tenant_is_a_separate_payment(): void
    {
        $order = $this->unpaidOrder(500);
        $key   = (string) Str::uuid();

        $otherTenant   = Tenant::factory()->create();
        $otherUser     = User::factory()->create(['tenant_id' => $otherTenant->id, 'role' => 'tenant_admin', 'store_id' => null]);
        $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->pay('/api/payments', $this->directBody($order, 100), $key)->assertStatus(201);
        $this->pay('/api/payments/auto', $this->autoBody(100, $otherCustomer), $key, $otherUser)->assertStatus(201);

        $this->assertSame(1, IdempotencyKey::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(1, IdempotencyKey::withoutGlobalScopes()->where('tenant_id', $otherTenant->id)->count());
    }

    public function test_a_malformed_key_is_rejected_and_nothing_is_saved(): void
    {
        $order = $this->unpaidOrder(500);

        $this->pay('/api/payments', $this->directBody($order, 100), 'not a key!')
            ->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->pay('/api/payments/auto', $this->autoBody(100), str_repeat('a', 101))
            ->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, IdempotencyKey::count());
    }

    public function test_an_empty_key_header_behaves_like_no_key(): void
    {
        $order = $this->unpaidOrder(500);

        $this->pay('/api/payments', $this->directBody($order, 100), '')->assertStatus(201);
        $this->pay('/api/payments/auto', $this->autoBody(100), '')->assertStatus(201);

        $this->assertSame(2, Payment::count());
        $this->assertSame(0, IdempotencyKey::count());
    }

    public function test_a_key_of_exactly_100_characters_is_accepted(): void
    {
        $order = $this->unpaidOrder(500);
        $key   = str_repeat('a', 100);

        $this->pay('/api/payments', $this->directBody($order, 100), $key)->assertStatus(201);
        $this->pay('/api/payments', $this->directBody($order, 100), $key)->assertStatus(201);

        $this->assertSame(1, Payment::count());
        $this->assertSame($key, IdempotencyKey::value('idempotency_key'));
    }

    // The walk-in check throws after the payment and its ledger entry were written: the whole
    // transaction rolls back, the key with it, so the same key works once the request is valid.
    public function test_a_rolled_back_payment_leaves_no_key_and_the_retry_goes_through(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
        $this->unpaidOrder(100, $walkIn);
        $key = (string) Str::uuid();

        $this->pay('/api/payments/auto', $this->autoBody(150, $walkIn), $key)->assertStatus(422);

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, LedgerEntry::where('customer_id', $walkIn->id)->where('type', 'PAYMENT')->count());
        $this->assertSame(0, IdempotencyKey::count());

        $this->unpaidOrder(50, $walkIn);
        $this->pay('/api/payments/auto', $this->autoBody(150, $walkIn), $key)->assertStatus(201);

        $this->assertSame(2, Payment::count());
        $this->assertEquals(0, $this->balance($walkIn));
        $this->assertSame(1, IdempotencyKey::count());
    }
}
