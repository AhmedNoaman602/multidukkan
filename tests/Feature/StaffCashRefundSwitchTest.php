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
use App\Services\OrderService;
use App\Support\LocalDateRange;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StaffCashRefundSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected User $admin;
    protected User $manager;
    protected User $staff;
    protected Customer $customer;
    protected Product $hammer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $shelf          = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->manager  = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_manager']);
        $this->staff    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'role' => 'store_staff']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'price_tier' => 'default']);
        $this->hammer   = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 50, 'cost_price' => 20, 'unit' => 'piece']);

        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $shelf->id, 'product_id' => $this->hammer->id, 'quantity' => 100,
        ]);
    }

    private function switchTo(bool $enabled, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->patchJson('/api/tenant/settings', ['staff_cash_refunds_enabled' => $enabled]);
    }

    private function storedFlag(?Tenant $tenant = null): bool
    {
        return (bool) DB::table('tenants')->where('id', ($tenant ?? $this->tenant)->id)->value('staff_cash_refunds_enabled');
    }

    private function paidInvoice(): Order
    {
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items'       => [['product_id' => $this->hammer->id, 'quantity' => 2]],
        ])->assertStatus(201)->json('id');

        $this->actingAs($this->admin)->postJson('/api/payments', [
            'order_id' => $id, 'customer_id' => $this->customer->id, 'amount' => 100, 'method' => 'cash',
        ])->assertStatus(201);

        return Order::findOrFail($id);
    }

    private function refund(Order $order, User $as)
    {
        return $this->actingAs($as)->postJson("/api/customers/{$this->customer->id}/refund", [
            'amount' => 30, 'method' => 'cash', 'order_id' => $order->id,
        ]);
    }

    private function moneyRows(): array
    {
        return [
            'payments' => DB::table('payments')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'ledger'   => DB::table('ledger_entries')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    // ─── The setting ────────────────────────────────────────────────────────

    public function test_the_switch_is_on_for_a_new_shop_and_shown_in_me(): void
    {
        $this->assertTrue($this->storedFlag());

        $this->actingAs($this->staff)->getJson('/api/me')->assertOk()->assertJsonPath('staff_cash_refunds_enabled', true);
    }

    public function test_the_owner_turns_it_off_and_on(): void
    {
        $this->switchTo(false)->assertOk()->assertJsonPath('data.staff_cash_refunds_enabled', false);
        $this->assertFalse($this->storedFlag());
        $this->actingAs($this->staff)->getJson('/api/me')->assertJsonPath('staff_cash_refunds_enabled', false);

        $this->switchTo(true)->assertOk()->assertJsonPath('data.staff_cash_refunds_enabled', true);
        $this->assertTrue($this->storedFlag());
    }

    public function test_only_the_owner_can_change_it(): void
    {
        $this->switchTo(false, $this->manager)->assertStatus(403);
        $this->switchTo(false, $this->staff)->assertStatus(403);

        $this->assertTrue($this->storedFlag());
    }

    public function test_the_setting_must_be_a_yes_or_no(): void
    {
        $this->actingAs($this->admin)->patchJson('/api/tenant/settings', [])->assertStatus(422)
            ->assertJsonValidationErrors('staff_cash_refunds_enabled');
        $this->actingAs($this->admin)->patchJson('/api/tenant/settings', ['staff_cash_refunds_enabled' => 'maybe'])->assertStatus(422);

        $this->assertTrue($this->storedFlag());
    }

    public function test_an_owner_changes_only_their_own_shop(): void
    {
        $otherTenant = Tenant::factory()->create();

        $this->switchTo(false)->assertOk();

        $this->assertFalse($this->storedFlag());
        $this->assertTrue($this->storedFlag($otherTenant));
    }

    // ─── Payment refunds ────────────────────────────────────────────────────

    public function test_staff_refund_payments_while_the_switch_is_on(): void
    {
        $order = $this->paidInvoice();

        $this->refund($order, $this->staff)->assertOk();
    }

    public function test_with_the_switch_off_staff_cannot_refund_and_nothing_is_written(): void
    {
        $order = $this->paidInvoice();
        $this->switchTo(false)->assertOk();
        $before = $this->moneyRows();

        $this->refund($order, $this->staff)->assertStatus(403)
            ->assertJsonPath('message', __('messages.staff_cash_refunds_disabled'));

        $this->assertEquals($before, $this->moneyRows());
    }

    public function test_with_the_switch_off_managers_and_the_owner_still_refund(): void
    {
        $order = $this->paidInvoice();
        $this->switchTo(false)->assertOk();

        $this->refund($order, $this->manager)->assertOk();
        $this->refund($order, $this->admin)->assertOk();
    }

    // ─── Cancel (defensive: the route already refuses staff) ────────────────

    public function test_a_cash_cancel_by_staff_is_refused_by_the_service_when_the_switch_is_off(): void
    {
        $order = $this->paidInvoice();
        $this->switchTo(false)->assertOk();
        $before = $this->moneyRows();

        try {
            app(OrderService::class)->cancelOrder($order, $this->staff, 'cash');
            $this->fail('A staff cash cancel went through with the switch off.');
        } catch (AuthorizationException $e) {
            $this->assertSame(__('messages.staff_cash_refunds_disabled'), $e->getMessage());
        }

        $this->assertEquals($before, $this->moneyRows());
        $this->assertNotSoftDeleted('orders', ['id' => $order->id]);
    }

    public function test_a_credit_cancel_by_staff_is_not_blocked_by_the_switch(): void
    {
        $order = $this->paidInvoice();
        $this->switchTo(false)->assertOk();

        app(OrderService::class)->cancelOrder($order, $this->staff, 'credit');

        $this->assertSoftDeleted('orders', ['id' => $order->id]);
    }

    public function test_with_the_switch_off_staff_still_take_payments(): void
    {
        $this->switchTo(false)->assertOk();
        $id = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString(),
            'items'       => [['product_id' => $this->hammer->id, 'quantity' => 1]],
        ])->assertStatus(201)->json('id');

        $this->actingAs($this->staff)->postJson('/api/payments', [
            'order_id' => $id, 'customer_id' => $this->customer->id, 'amount' => 50, 'method' => 'cash',
        ])->assertStatus(201);
    }
}
