<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerInvoiceOrderTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Store $store;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->admin    = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'tenant_admin',
            'store_id'  => null,
        ]);
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    private function invoice(string $number, string $date): void
    {
        Order::factory()->create([
            'tenant_id'      => $this->tenant->id,
            'store_id'       => $this->store->id,
            'customer_id'    => $this->customer->id,
            'invoice_number' => $number,
            'order_date'     => $date,
            'total'          => 100,
        ]);
    }

    public function test_the_newest_day_comes_first_and_the_newest_invoice_first_within_it(): void
    {
        $this->invoice('2026-001', '2026-12-29');
        $this->invoice('2026-002', '2026-12-30');
        $this->invoice('2026-003', '2026-12-30');
        $this->invoice('2026-004', '2026-12-30');
        $this->invoice('2026-005', '2026-12-29');

        $orders = $this->actingAs($this->admin)
            ->getJson("/api/customers/{$this->customer->id}/summary")
            ->assertOk()
            ->json('orders');

        $this->assertSame(
            ['2026-004', '2026-003', '2026-002', '2026-005', '2026-001'],
            array_column($orders, 'invoice_number'),
        );
    }
}
