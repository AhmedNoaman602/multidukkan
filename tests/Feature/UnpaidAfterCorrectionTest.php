<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\Order;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The balance page marks an invoice that would be fully paid if no payment had been corrected.
class UnpaidAfterCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Store $store;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();

        $this->tenant   = Tenant::factory()->create();
        $this->admin    = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'tenant_admin',
            'store_id'  => null,
        ]);
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    private function invoice(float $total, ?Customer $customer = null): Order
    {
        $customer ??= $this->customer;

        $order = Order::factory()->create([
            'tenant_id'      => $this->tenant->id,
            'store_id'       => $this->store->id,
            'customer_id'    => $customer->id,
            'invoice_number' => 'INV-U'.(Order::count() + 1),
            'total'          => $total,
        ]);

        app(LedgerService::class)->chargeOrder([
            'tenant_id'      => $this->tenant->id,
            'customer_id'    => $customer->id,
            'store_id'       => $this->store->id,
            'order_id'       => $order->id,
            'amount'         => $total,
            'invoice_number' => $order->invoice_number,
            'user_id'        => $this->admin->id,
        ]);

        return $order;
    }

    private function pay(float $amount, ?Customer $customer = null): CustomerReceipt
    {
        $this->actingAs($this->admin)->postJson('/api/payments/auto', [
            'customer_id' => ($customer ?? $this->customer)->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertCreated();

        return CustomerReceipt::latest('id')->first();
    }

    private function correct(CustomerReceipt $receipt, float $amount, string $method = 'cash'): CustomerReceipt
    {
        $this->actingAs($this->admin)
            ->patchJson("/api/receipts/{$receipt->id}", ['amount' => $amount, 'method' => $method])
            ->assertOk();

        return CustomerReceipt::where('replaces_receipt_id', $receipt->id)->sole();
    }

    /** @param array<int, array{0: float, 1: bool}> $expected order id => what it still owes, marked or not */
    private function assertInvoices(array $expected, ?Customer $customer = null): void
    {
        $orders = $this->actingAs($this->admin)
            ->getJson('/api/customers/'.($customer ?? $this->customer)->id.'/summary')
            ->assertOk()
            ->json('orders');

        $this->assertEquals($expected, collect($orders)
            ->mapWithKeys(fn (array $order) => [$order['id'] => [$order['amount_remaining'], $order['unpaid_after_correction']]])
            ->sortKeys()
            ->all());
    }

    public function test_only_the_invoice_that_was_fully_paid_is_marked(): void
    {
        [$first, $second, $third] = [$this->invoice(200), $this->invoice(250), $this->invoice(300)];
        $receipt = $this->pay(500);
        $this->pay(40);
        $this->assertInvoices([$first->id => [0, false], $second->id => [0, false], $third->id => [210, false]]);

        $this->correct($receipt, 300);

        $this->assertInvoices([$first->id => [0, false], $second->id => [150, true], $third->id => [260, false]]);
    }

    public function test_every_invoice_a_correction_reopened_is_marked(): void
    {
        [$first, $second] = [$this->invoice(200), $this->invoice(250)];

        $this->correct($this->pay(450), 100);

        $this->assertInvoices([$first->id => [100, true], $second->id => [250, true]]);
    }

    public function test_a_second_correction_still_counts_from_the_original_payment(): void
    {
        [$first, $second] = [$this->invoice(200), $this->invoice(250)];

        $this->correct($this->correct($this->pay(450), 300), 250);

        $this->assertInvoices([$first->id => [0, false], $second->id => [200, true]]);
    }

    public function test_a_payment_corrected_twice_is_not_counted_twice(): void
    {
        $order = $this->invoice(300);

        $this->correct($this->correct($this->pay(150), 150, 'instapay'), 100);

        $this->assertInvoices([$order->id => [200, false]]);
    }

    public function test_correcting_it_back_removes_the_mark(): void
    {
        [$first, $second] = [$this->invoice(200), $this->invoice(250)];
        $lowered = $this->correct($this->pay(450), 300);
        $this->assertInvoices([$first->id => [0, false], $second->id => [150, true]]);

        $this->correct($lowered, 450);

        $this->assertInvoices([$first->id => [0, false], $second->id => [0, false]]);
    }

    public function test_changing_only_the_method_marks_nothing(): void
    {
        [$first, $second] = [$this->invoice(200), $this->invoice(250)];

        $this->correct($this->pay(300), 300, 'instapay');

        $this->assertInvoices([$first->id => [0, false], $second->id => [150, false]]);
    }

    public function test_the_mark_stays_until_the_invoice_is_paid(): void
    {
        [$first, $second] = [$this->invoice(200), $this->invoice(250)];
        $this->correct($this->pay(450), 300);

        $this->pay(50);
        $this->assertInvoices([$first->id => [0, false], $second->id => [100, true]]);

        $this->pay(100);
        $this->assertInvoices([$first->id => [0, false], $second->id => [0, false]]);
    }

    public function test_a_payment_that_also_left_credit(): void
    {
        $order = $this->invoice(200);

        $this->correct($this->pay(300), 150);

        $this->assertInvoices([$order->id => [50, true]]);
    }

    public function test_an_invoice_opened_by_a_refund_is_not_marked(): void
    {
        [$first, $second] = [$this->invoice(200), $this->invoice(250)];
        $receipt = $this->correct($this->pay(450), 300);

        $this->actingAs($this->admin)->postJson("/api/customers/{$this->customer->id}/refund", [
            'amount' => 50, 'method' => 'cash', 'payment_id_target' => $receipt->payments->first()->id,
        ])->assertOk();

        $this->assertInvoices([$first->id => [50, false], $second->id => [150, true]]);
    }

    public function test_a_correction_marks_only_that_customers_invoices(): void
    {
        $other      = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $order      = $this->invoice(200);
        $otherOrder = $this->invoice(200, $other);
        $this->pay(150, $other);

        $this->correct($this->pay(200), 150);

        $this->assertInvoices([$order->id => [50, true]]);
        $this->assertInvoices([$otherOrder->id => [50, false]], $other);
        $this->assertSame([], app(LedgerService::class)->lostToCorrections(Tenant::factory()->create()->id, $this->customer->id));
    }

    public function test_more_corrections_need_no_more_queries(): void
    {
        $add = function (): void {
            $this->invoice(50);
            $this->correct($this->pay(50), 40);
            $this->pay(10);
        };

        $add();
        $one = $this->queries();

        for ($i = 0; $i < 5; $i++) {
            $add();
        }

        $this->assertSame($one, $this->queries());
    }

    private function queries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin)->getJson("/api/customers/{$this->customer->id}/summary")->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
