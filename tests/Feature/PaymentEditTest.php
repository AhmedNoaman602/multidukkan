<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Support\LocalDateRange;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Editing a payment can't raise it above what its invoice still owes, and every real edit
 * leaves one audit row with the old and new values.
 */
class PaymentEditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected User $admin;
    protected User $manager;
    protected Customer $customer;
    protected Product $product;
    protected Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $shelf          = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->manager  = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_manager']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 50, 'cost_price' => 10]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $shelf->id,
            'product_id' => $this->product->id, 'quantity' => 100,
        ]);

        $orderId = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items'       => [['product_id' => $this->product->id, 'quantity' => 2]],
        ])->assertStatus(201)->json('id');

        $this->order = Order::findOrFail($orderId);
    }

    /** A cash payment against the invoice of 100. */
    private function pay(float $amount): Payment
    {
        $id = $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $this->order->id, 'customer_id' => $this->customer->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201)->json('payment.id');

        return Payment::findOrFail($id);
    }

    private function edit(Payment $payment, float $amount, string $method = 'cash', ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)
            ->patchJson("/api/payments/{$payment->id}", ['amount' => $amount, 'method' => $method]);
    }

    private function assertPaymentIs(Payment $payment, float $amount, string $method = 'cash'): void
    {
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'amount' => $amount, 'method' => $method]);
        $this->assertDatabaseHas('ledger_entries', [
            'type' => 'PAYMENT', 'reference_type' => 'payment', 'reference_id' => $payment->id, 'amount' => $amount,
        ]);
    }

    private function history(): Collection
    {
        return AuditLog::where('auditable_type', Payment::class)->orderBy('id')->get();
    }

    private function balance(): float
    {
        return app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id);
    }

    public function test_an_edit_cannot_raise_a_payment_above_what_the_invoice_owes(): void
    {
        $first  = $this->pay(60);
        $second = $this->pay(30);

        $this->edit($first, 70.01)
            ->assertStatus(422)
            ->assertJsonPath('errors.amount.0', __('messages.payment_edit_exceeds_invoice', ['max' => '70.00']));

        $this->assertPaymentIs($first, 60);
        $this->assertPaymentIs($second, 30);
        $this->assertEquals(10, $this->balance());
        $this->assertCount(0, $this->history());
    }

    public function test_an_edit_can_fill_the_invoice_exactly(): void
    {
        $first = $this->pay(60);
        $this->pay(30);

        $this->edit($first, 70)->assertOk();

        $this->assertPaymentIs($first, 70);
        $this->assertEquals(0, $this->balance());
    }

    public function test_the_cap_counts_only_what_is_left_of_a_refunded_payment(): void
    {
        $first  = $this->pay(60);
        $second = $this->pay(30);
        $this->actingAs($this->admin)->postJson("/api/customers/{$this->customer->id}/refund", [
            'amount' => 10, 'method' => 'cash', 'payment_id_target' => $second->id,
        ])->assertOk();

        $this->edit($first, 80.01)->assertStatus(422);
        $this->edit($first, 80)->assertOk();

        $this->assertPaymentIs($first, 80);
        $this->assertEquals(0, $this->balance());
    }

    public function test_a_payment_already_above_the_cap_can_be_lowered_but_not_raised(): void
    {
        $payment = $this->pay(60);
        Payment::whereKey($payment->id)->update(['amount' => 130]);

        $this->edit($payment, 131)->assertStatus(422);
        $this->edit($payment, 130, 'instapay')->assertOk();
        $this->edit($payment, 110, 'instapay')->assertOk();

        $this->assertPaymentIs($payment, 110, 'instapay');
    }

    public function test_an_edit_records_the_old_and_new_values_and_who_did_it(): void
    {
        $payment = $this->pay(60);

        $this->edit($payment, 50, 'instapay')->assertOk();

        $log = $this->history()->sole();
        $this->assertSame(Payment::class, $log->auditable_type);
        $this->assertEquals($payment->id, $log->auditable_id);
        $this->assertEquals($this->tenant->id, $log->tenant_id);
        $this->assertEquals($this->admin->id, $log->user_id);
        $this->assertSame('updated', $log->action);
        $this->assertEquals(['amount' => ['60.00', '50.00'], 'method' => ['cash', 'instapay']], $log->changes);
    }

    public function test_the_history_holds_only_the_fields_that_changed(): void
    {
        $payment = $this->pay(60);

        $this->edit($payment, 50)->assertOk();
        $this->edit($payment, 50, 'check')->assertOk();

        $this->assertEquals([
            ['amount' => ['60.00', '50.00']],
            ['method' => ['cash', 'check']],
        ], $this->history()->pluck('changes')->all());
    }

    public function test_saving_without_a_change_records_nothing(): void
    {
        $payment = $this->pay(60);

        $this->edit($payment, 60)->assertOk();

        $this->assertPaymentIs($payment, 60);
        $this->assertCount(0, $this->history());
    }

    public function test_a_refused_edit_records_nothing(): void
    {
        $payment = $this->pay(60);

        $this->edit($payment, 50, 'cash', $this->manager)->assertStatus(403);
        $this->edit($payment, 101)->assertStatus(422);

        $this->assertPaymentIs($payment, 60);
        $this->assertCount(0, $this->history());
    }

    public function test_the_activity_page_shows_the_edit_with_its_invoice_number(): void
    {
        $payment = $this->pay(60);
        $this->edit($payment, 50)->assertOk();

        $rows = $this->actingAs($this->admin)->getJson('/api/audit-log?source=audit')->assertOk()->json('data');
        $row  = collect($rows)->where('auditable_type', 'Payment')->sole();

        $this->assertSame($this->order->invoice_number, $row['entity_name']);
        $this->assertSame($this->admin->name, $row['user_name']);
        $this->assertSame(['60.00', '50.00'], $row['changes']['amount']);
    }
}
