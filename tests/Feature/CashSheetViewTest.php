<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
use App\Models\CustomerReceipt;
use App\Models\CashSheet;
use App\Models\Inventory;
use App\Services\LedgerService;
use App\Services\OrderService;
use App\Support\LocalDateRange;

// Looking back at saved cash sheets: a list filtered by date like the orders list, and one
// sheet with the invoices each line paid, shown as they are now. Clock frozen at 2026-12-19 12:00 local.
class CashSheetViewTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Store $store;
    private Warehouse $warehouse;
    private Product $product;
    private Customer $ali;
    private Customer $omar;

    protected function setUp(): void
    {
        parent::setUp();

        $tz = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $tz));

        $this->tenant    = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $tz)]);
        $this->admin     = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'tenant_admin',
            'store_id'  => null,
        ]);
        $this->store     = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->warehouse = Warehouse::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
        ]);
        $this->product   = Product::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->ali       = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->omar      = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    private function unpaidOrder(Customer $customer, float $total): Order
    {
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
            'user_id'        => $this->admin->id,
        ]);

        return $order;
    }

    private function line(Customer $customer, float $amount, string $method = 'cash'): array
    {
        return ['customer_id' => $customer->id, 'amount' => $amount, 'method' => $method];
    }

    private function saveSheet(array $lines, ?string $date = null, ?User $user = null): int
    {
        $body = ['lines' => $lines] + ($date === null ? [] : ['sheet_date' => $date]);

        return $this->actingAs($user ?? $this->admin)
            ->postJson('/api/cash-sheets', $body)
            ->assertStatus(201)
            ->json('data.id');
    }

    private function bareSheet(string $date, ?int $storeId = null, ?Tenant $tenant = null): CashSheet
    {
        $tenant ??= $this->tenant;

        return CashSheet::create([
            'tenant_id'  => $tenant->id,
            'store_id'   => $storeId,
            'user_id'    => $tenant->is($this->tenant)
                ? $this->admin->id
                : User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'store_id' => null])->id,
            'sheet_date' => $date,
            'total'      => 0,
        ]);
    }

    private function list(array $query = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson('/api/cash-sheets?'.http_build_query($query));
    }

    private function show(int $id, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson("/api/cash-sheets/{$id}");
    }

    private function storeUser(string $role, Store $store): User
    {
        return User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => $role,
            'store_id'  => $store->id,
        ]);
    }

    // ── List ──

    public function test_the_list_shows_the_newest_day_first_without_lines(): void
    {
        $older = $this->saveSheet([$this->line($this->ali, 100)], '2026-12-17');
        $newer = $this->saveSheet([$this->line($this->ali, 50), $this->line($this->omar, 30)], '2026-12-18');

        $this->list()
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $newer)
            ->assertJsonPath('data.0.sheet_date', '2026-12-18')
            ->assertJsonPath('data.0.total', '80.00')
            ->assertJsonPath('data.0.lines_count', 2)
            ->assertJsonPath('data.0.user.name', $this->admin->name)
            ->assertJsonMissingPath('data.0.lines')
            ->assertJsonPath('data.1.id', $older);
    }

    public function test_the_list_filters_by_date_like_the_orders_list(): void
    {
        $this->bareSheet('2026-12-15');
        $mid = $this->bareSheet('2026-12-17');
        $this->bareSheet('2026-12-19');

        $this->list(['date_exact' => '2026-12-17'])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mid->id);

        $this->list(['date_from' => '2026-12-16', 'date_to' => '2026-12-19'])
            ->assertOk()->assertJsonCount(2, 'data');

        $this->list(['date_exact' => '17-12-2026'])
            ->assertStatus(422)->assertJsonValidationErrors('date_exact');
    }

    public function test_the_list_shows_ten_sheets_per_page(): void
    {
        foreach (range(1, 11) as $day) {
            $this->bareSheet(sprintf('2026-12-%02d', $day));
        }

        $this->list()->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 11);

        $this->list(['page' => 2])->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sheet_date', '2026-12-01');
    }

    // ── Who sees what ──

    public function test_store_users_see_only_their_own_stores_sheets(): void
    {
        $otherStore = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $own        = $this->bareSheet('2026-12-18', $this->store->id);
        $other      = $this->bareSheet('2026-12-18', $otherStore->id);
        $adminOnly  = $this->bareSheet('2026-12-18');

        foreach (['store_manager', 'store_staff'] as $role) {
            $user = $this->storeUser($role, $this->store);

            $this->list(user: $user)->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $own->id);

            $this->show($own->id, $user)->assertOk();
            $this->show($other->id, $user)->assertForbidden();
            $this->show($adminOnly->id, $user)->assertForbidden();
        }

        $this->list()->assertOk()->assertJsonCount(3, 'data');
        $this->show($other->id)->assertOk();
    }

    public function test_another_shops_sheet_is_not_found(): void
    {
        $foreign = $this->bareSheet('2026-12-18', tenant: Tenant::factory()->create());

        $this->show($foreign->id)->assertNotFound();
        $this->list()->assertOk()->assertJsonCount(0, 'data');
    }

    // ── One sheet ──

    public function test_the_detail_shows_each_line_with_the_invoices_it_paid(): void
    {
        $first  = $this->unpaidOrder($this->ali, 200);
        $second = $this->unpaidOrder($this->ali, 150);

        $id = $this->saveSheet([$this->line($this->ali, 500), $this->line($this->omar, 80, 'instapay')], '2026-12-18');

        $this->show($id)
            ->assertOk()
            ->assertJsonPath('data.sheet_date', '2026-12-18')
            ->assertJsonPath('data.total', '580.00')
            ->assertJsonPath('data.user.name', $this->admin->name)
            ->assertJsonPath('data.lines.0.position', 1)
            ->assertJsonPath('data.lines.0.customer.id', $this->ali->id)
            ->assertJsonPath('data.lines.0.amount', '500.00')
            ->assertJsonPath('data.lines.0.credit_amount', '150.00')
            ->assertJsonCount(2, 'data.lines.0.invoices')
            ->assertJsonPath('data.lines.0.invoices.0.order_id', $first->id)
            ->assertJsonPath('data.lines.0.invoices.0.invoice_number', $first->invoice_number)
            ->assertJsonPath('data.lines.0.invoices.0.amount', '200.00')
            ->assertJsonPath('data.lines.0.invoices.0.refunded_amount', '0.00')
            ->assertJsonPath('data.lines.0.invoices.0.invoice_cancelled', false)
            ->assertJsonPath('data.lines.0.invoices.1.order_id', $second->id)
            ->assertJsonPath('data.lines.0.invoices.1.amount', '150.00')
            ->assertJsonPath('data.lines.1.method', 'instapay')
            ->assertJsonPath('data.lines.1.credit_amount', '80.00')
            ->assertJsonCount(0, 'data.lines.1.invoices');
    }

    public function test_the_detail_shows_a_corrected_line_and_only_what_it_pays_now(): void
    {
        $order = $this->unpaidOrder($this->ali, 300);
        $id    = $this->saveSheet([$this->line($this->ali, 500)]);

        $this->patchJson('/api/receipts/'.CustomerReceipt::sole()->id, ['amount' => 250, 'method' => 'instapay'])->assertOk();

        $this->show($id)
            ->assertOk()
            ->assertJsonPath('data.total', '250.00')
            ->assertJsonPath('data.lines.0.amount', '250.00')
            ->assertJsonPath('data.lines.0.method', 'instapay')
            ->assertJsonPath('data.lines.0.credit_amount', '0.00')
            ->assertJsonCount(1, 'data.lines.0.invoices')
            ->assertJsonPath('data.lines.0.invoices.0.order_id', $order->id)
            ->assertJsonPath('data.lines.0.invoices.0.amount', '250.00');
    }

    public function test_the_detail_says_which_line_was_corrected_and_by_whom(): void
    {
        $this->unpaidOrder($this->ali, 300);
        $id = $this->saveSheet([$this->line($this->ali, 500), $this->line($this->omar, 80)]);
        $this->show($id)->assertOk()->assertJsonPath('data.lines.0.receipt.edited', null);

        $this->patchJson('/api/receipts/'.CustomerReceipt::oldest('id')->first()->id, ['amount' => 250, 'method' => 'instapay'])->assertOk();

        $this->show($id)
            ->assertOk()
            ->assertJsonPath('data.lines.0.receipt.id', CustomerReceipt::latest('id')->first()->id)
            ->assertJsonPath('data.lines.0.receipt.amount', '250.00')
            ->assertJsonPath('data.lines.0.receipt.edited.amount', '500.00')
            ->assertJsonPath('data.lines.0.receipt.edited.method', 'cash')
            ->assertJsonPath('data.lines.0.receipt.edited.by', $this->admin->name)
            ->assertJsonPath('data.lines.1.receipt.edited', null);
    }

    public function test_the_detail_says_who_may_correct_each_line(): void
    {
        $staff   = $this->storeUser('store_staff', $this->store);
        $manager = $this->storeUser('store_manager', $this->store);
        $id      = $this->saveSheet([$this->line($this->ali, 50), $this->line($this->omar, 80)], user: $staff);

        foreach ([$this->admin, $manager, $staff] as $user) {
            $this->assertSame([true, true], $this->show($id, $user)->assertOk()->json('data.lines.*.receipt.can_edit'));
        }
        $this->assertSame([false, false], $this->show($id, $this->storeUser('store_staff', $this->store))->json('data.lines.*.receipt.can_edit'));

        $this->travel(1)->days();
        $this->assertSame([false, false], $this->show($id, $staff)->json('data.lines.*.receipt.can_edit'));
        $this->assertSame([true, true], $this->show($id, $manager)->json('data.lines.*.receipt.can_edit'));
    }

    public function test_the_detail_says_why_a_line_cannot_be_corrected(): void
    {
        $this->unpaidOrder($this->ali, 100);
        $id = $this->saveSheet([$this->line($this->ali, 100), $this->line($this->omar, 80)]);
        $this->show($id)->assertOk()->assertJsonPath('data.lines.0.receipt.edit_blocked', null);

        $this->postJson("/api/customers/{$this->ali->id}/refund", [
            'amount'            => 30,
            'method'            => 'cash',
            'payment_id_target' => CustomerReceipt::oldest('id')->first()->payments()->sole()->id,
        ])->assertSuccessful();

        $this->show($id)
            ->assertOk()
            ->assertJsonPath('data.lines.0.receipt.edit_blocked', 'refunded')
            ->assertJsonPath('data.lines.1.receipt.edit_blocked', null);
    }

    public function test_a_line_saved_before_receipts_still_shows_its_invoices(): void
    {
        $order = $this->unpaidOrder($this->ali, 100);
        $id    = $this->saveSheet([$this->line($this->ali, 100)]);
        foreach (['cash_sheet_lines', 'payments', 'ledger_entries'] as $table) {
            DB::table($table)->update(['receipt_id' => null]);
        }

        $this->show($id)
            ->assertOk()
            ->assertJsonPath('data.lines.0.receipt', null)
            ->assertJsonPath('data.lines.0.invoices.0.order_id', $order->id);
    }

    public function test_a_cancelled_invoice_keeps_its_number_and_queries_do_not_grow_with_lines(): void
    {
        $order = $this->unpaidOrder($this->ali, 100);
        $small = $this->saveSheet([$this->line($this->ali, 100)]);
        Inventory::factory()->create([
            'tenant_id'    => $this->tenant->id,
            'product_id'   => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'quantity'     => 0,
        ]);
        app(OrderService::class)->cancelOrder($order->fresh(), $this->admin, 'credit');

        $this->show($small)->assertOk()
            ->assertJsonPath('data.lines.0.invoices.0.invoice_number', $order->invoice_number)
            ->assertJsonPath('data.lines.0.invoices.0.amount', '100.00')
            ->assertJsonPath('data.lines.0.invoices.0.refunded_amount', '0.00')
            ->assertJsonPath('data.lines.0.invoices.0.invoice_cancelled', true)
            ->assertJsonPath('data.lines.0.receipt.edit_blocked', 'cancelled');

        $customers = Customer::factory()->count(5)->create(['tenant_id' => $this->tenant->id]);
        foreach ($customers as $customer) {
            $this->unpaidOrder($customer, 40);
        }
        $big = $this->saveSheet($customers->map(fn ($c) => $this->line($c, 40))->push($this->line($this->ali, 10))->all());

        $this->assertSame($this->queriesFor($small), $this->queriesFor($big));
    }

    private function queriesFor(int $id): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->show($id)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
