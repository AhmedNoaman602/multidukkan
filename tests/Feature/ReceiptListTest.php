<?php

namespace Tests\Feature;

use App\Models\CashSheet;
use App\Models\Customer;
use App\Models\CustomerReceipt;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// The payments on a customer's balance page. Clock frozen at 2026-12-19 12:00 shop time.
class ReceiptListTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Store $store;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $timezone = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $timezone));

        $this->tenant   = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $timezone)]);
        $this->admin    = $this->user('tenant_admin');
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    private function user(string $role, ?int $storeId = null): User
    {
        return User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => $role, 'store_id' => $storeId]);
    }

    private function invoice(float $total): Order
    {
        $order = Order::factory()->create([
            'tenant_id'      => $this->tenant->id,
            'store_id'       => $this->store->id,
            'customer_id'    => $this->customer->id,
            'invoice_number' => 'INV-T'.(Order::withTrashed()->count() + 1),
            'total'          => $total,
        ]);

        app(LedgerService::class)->chargeOrder([
            'tenant_id'      => $this->tenant->id,
            'customer_id'    => $this->customer->id,
            'store_id'       => $this->store->id,
            'order_id'       => $order->id,
            'amount'         => $total,
            'invoice_number' => $order->invoice_number,
            'user_id'        => $this->admin->id,
        ]);

        return $order;
    }

    private function pay(float $amount, array $data = []): CustomerReceipt
    {
        $this->actingAs($this->admin)->postJson('/api/payments/auto', $data + [
            'customer_id' => $this->customer->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertCreated();

        return CustomerReceipt::latest('id')->first();
    }

    private function payOnSheet(float $amount, User $as): CustomerReceipt
    {
        $this->actingAs($as)->postJson('/api/cash-sheets', ['lines' => [
            ['customer_id' => $this->customer->id, 'amount' => $amount, 'method' => 'cash'],
        ]])->assertCreated();

        return CustomerReceipt::latest('id')->first();
    }

    private function correct(CustomerReceipt $receipt, array $data, ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin)
            ->patchJson("/api/receipts/{$receipt->id}", $data + ['method' => $receipt->method])
            ->assertOk()->json('data');
    }

    private function list(?User $as = null, int $page = 1, ?string $search = null): TestResponse
    {
        $query = http_build_query(['page' => $page, 'search' => $search]);

        return $this->actingAs($as ?? $this->admin)
            ->getJson("/api/customers/{$this->customer->id}/receipts?{$query}");
    }

    private function found(string $search): array
    {
        return $this->list(search: $search)->assertOk()->json('data.*.id');
    }

    public function test_money_split_over_two_invoices_is_one_row(): void
    {
        $first   = $this->invoice(200);
        $second  = $this->invoice(250);
        $receipt = $this->pay(500, ['method' => 'instapay', 'payment_reference' => '8841']);
        $pieces  = $receipt->payments;

        $this->list()->assertOk()
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 1, 'total' => 1])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', [
                'id'                  => $receipt->id,
                'customer_id'         => $this->customer->id,
                'amount'              => '500.00',
                'credit_amount'       => '50.00',
                'method'              => 'instapay',
                'payment_reference'   => '8841',
                'paid_at'             => $receipt->paid_at->toJSON(),
                'source'              => 'balance',
                'replaces_receipt_id' => null,
                'invoices'            => [
                    [
                        'payment_id' => $pieces[0]->id, 'order_id' => $first->id, 'invoice_number' => $first->invoice_number,
                        'invoice_cancelled' => false, 'amount' => '200.00', 'refunded_amount' => '0.00',
                    ],
                    [
                        'payment_id' => $pieces[1]->id, 'order_id' => $second->id, 'invoice_number' => $second->invoice_number,
                        'invoice_cancelled' => false, 'amount' => '250.00', 'refunded_amount' => '0.00',
                    ],
                ],
                'sheet'               => null,
                'edited'              => null,
                'can_edit'            => true,
                'edit_blocked'        => null,
            ]);
    }

    public function test_money_kept_only_as_credit_is_listed(): void
    {
        $this->pay(80);

        $this->list()->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.credit_amount', '80.00')
            ->assertJsonPath('data.0.invoices', [])
            ->assertJsonPath('data.0.edit_blocked', null);
    }

    public function test_newest_first_ten_per_page(): void
    {
        foreach ([3, 1, 2, 4, 5, 6, 7, 8, 9, 10, 10] as $i => $day) {
            $this->pay($i + 1, ['paid_on' => sprintf('2026-12-%02d', $day)]);
        }

        $first = $this->list()->assertOk()->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 2, 'total' => 11]);
        $this->assertEquals([11, 10, 9, 8, 7, 6, 5, 4, 1, 3], $first->json('data.*.amount'));

        $second = $this->list(page: 2)->assertOk();
        $this->assertEquals([2], $second->json('data.*.amount'));
    }

    public function test_a_corrected_payment_is_one_row_with_its_last_change(): void
    {
        $this->invoice(200);
        $old    = $this->pay(150, ['payment_reference' => 'REF-1']);
        $editor = $this->user('tenant_admin');

        $this->correct($old, ['amount' => 120]);
        $middle = CustomerReceipt::sole();
        $this->travel(1)->hours();
        $saved = $this->correct($middle, ['amount' => 100, 'method' => 'instapay', 'payment_reference' => 'REF-2'], $editor);

        $row = $this->list()->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame('100.00', $row['amount']);
        $this->assertSame([
            'amount'            => '120.00',
            'method'            => 'cash',
            'payment_reference' => 'REF-1',
            'by'                => $editor->name,
            'at'                => now()->toJSON(),
        ], $row['edited']);
        $this->assertSame($row, $saved);
    }

    public function test_a_sheet_payment_names_its_sheet_and_who_may_open_it(): void
    {
        $manager = $this->user('store_manager', $this->store->id);
        $other   = $this->user('store_manager', Store::factory()->create(['tenant_id' => $this->tenant->id])->id);
        $receipt = $this->payOnSheet(100, $manager);
        $sheet   = ['id' => CashSheet::sole()->id, 'sheet_date' => '2026-12-19'];

        $this->list($manager)->assertOk()->assertJsonPath('data.0.sheet', $sheet + ['can_view' => true]);
        $this->list($other)->assertOk()->assertJsonPath('data.0.sheet', $sheet + ['can_view' => false]);

        $this->correct($receipt, ['amount' => 90]);
        $this->list()->assertOk()->assertJsonPath('data.0.sheet', $sheet + ['can_view' => true]);
    }

    public function test_a_refunded_payment_says_why_it_cannot_be_corrected(): void
    {
        $this->invoice(200);
        $this->invoice(100);
        $receipt = $this->pay(300);
        $this->postJson("/api/customers/{$this->customer->id}/refund", [
            'amount' => 10, 'method' => 'cash', 'payment_id_target' => $receipt->payments[1]->id,
        ])->assertOk();

        $this->list()->assertOk()
            ->assertJsonPath('data.0.edit_blocked', 'refunded')
            ->assertJsonPath('data.0.invoices.1.refunded_amount', '10.00');
        $this->patchJson("/api/receipts/{$receipt->id}", ['amount' => 250, 'method' => 'cash'])->assertStatus(422);
    }

    public function test_a_payment_on_a_cancelled_invoice_says_why_it_cannot_be_corrected(): void
    {
        $product = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 100]);
        $shelf   = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $shelf->id, 'product_id' => $product->id, 'quantity' => 10,
        ]);
        $orderId = $this->actingAs($this->admin)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => '2026-12-19',
            'items'       => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated()->json('id');
        $number  = Order::findOrFail($orderId)->invoice_number;
        $receipt = $this->pay(200);
        $this->postJson("/api/orders/{$orderId}/cancel", ['settlement' => 'credit'])->assertOk();

        $this->list()->assertOk()
            ->assertJsonPath('data.0.edit_blocked', 'cancelled')
            ->assertJsonPath('data.0.invoices.0.invoice_number', $number)
            ->assertJsonPath('data.0.invoices.0.invoice_cancelled', true);
        $this->assertSame([$receipt->id], $this->found($number));
        $this->patchJson("/api/receipts/{$receipt->id}", ['amount' => 150, 'method' => 'cash'])->assertStatus(422);
    }

    public function test_everyone_sees_the_payments_and_which_of_them_they_can_correct(): void
    {
        $this->invoice(500);
        $staff   = $this->user('store_staff', $this->store->id);
        $manager = $this->user('store_manager', $this->store->id);

        $byOwner   = $this->pay(80)->id;
        $byStaff   = $this->payOnSheet(70, $staff)->id;
        $byManager = $this->payOnSheet(60, $manager)->id;

        $canEdit = fn (User $user) => collect($this->list($user)->assertOk()->json('data'))->pluck('can_edit', 'id')->all();

        $this->assertSame([$byManager => true, $byStaff => true, $byOwner => true], $canEdit($this->admin));
        $this->assertSame([$byManager => true, $byStaff => true, $byOwner => false], $canEdit($manager));
        $this->assertSame([$byManager => false, $byStaff => true, $byOwner => false], $canEdit($staff));
    }

    public function test_only_this_customers_payments_and_only_for_their_shop(): void
    {
        $mine  = $this->pay(80);
        $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->pay(30, ['customer_id' => $other->id]);

        $this->assertSame([$mine->id], $this->list()->assertOk()->json('data.*.id'));

        $stranger = User::factory()->create([
            'tenant_id' => Tenant::factory()->create()->id, 'role' => 'tenant_admin', 'store_id' => null,
        ]);
        $this->list($stranger)->assertNotFound();
    }

    public function test_search_finds_a_payment_by_reference_or_by_any_invoice_it_paid(): void
    {
        $first  = $this->invoice(200);
        $second = $this->invoice(250);
        $split  = $this->pay(450, ['method' => 'instapay', 'payment_reference' => 'REF-8841']);
        $credit = $this->pay(70);

        $this->assertSame([$split->id], $this->found('884'));
        $this->assertSame([$split->id], $this->found($first->invoice_number));
        $this->assertSame([$split->id], $this->found($second->invoice_number));
        $this->assertSame([$split->id], $this->found('INV-T'));
        $this->assertSame([], $this->found('nothing like this'));
        $this->assertSame([$credit->id, $split->id], $this->found(''));
    }

    public function test_search_matches_the_whole_amount_only(): void
    {
        $this->invoice(200);
        $fifty    = $this->pay(50);
        $large    = $this->pay(1350);
        $piastres = $this->pay(50.5);
        $this->pay(500);

        $this->assertSame([$fifty->id], $this->found('50'));
        $this->assertSame([$fifty->id], $this->found('50.00'));
        $this->assertSame([$piastres->id], $this->found('50.5'));
        $this->assertSame([$piastres->id], $this->found('50٫5'));
        $this->assertSame([$large->id], $this->found('1,350.00'));
        $this->assertSame([$large->id], $this->found('1٬350٫00'));
        $this->assertSame([], $this->found('150'));
    }

    public function test_search_leaves_out_replaced_payments_and_other_customers(): void
    {
        $old   = $this->pay(150, ['payment_reference' => 'REF-1']);
        $saved = $this->correct($old, ['amount' => 120, 'payment_reference' => 'REF-2']);
        $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->pay(120, ['customer_id' => $other->id, 'payment_reference' => 'REF-2']);

        $this->assertSame([], $this->found('REF-1'));
        $this->assertSame([], $this->found('150'));
        $this->assertSame([$saved['id']], $this->found('REF-2'));
        $this->assertSame([$saved['id']], $this->found('120'));
    }

    public function test_search_pages_count_only_the_matches(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->pay(20);
            $this->pay(30);
        }

        $this->list(search: '20')->assertOk()->assertJsonCount(10, 'data')
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 2, 'total' => 11]);
        $this->list(page: 2, search: '20')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount', '20.00');
    }

    public function test_a_search_that_is_too_long_is_refused(): void
    {
        $this->list(search: str_repeat('a', 101))->assertStatus(422)->assertJsonValidationErrors('search');
    }

    public function test_more_payments_do_not_need_more_queries(): void
    {
        $add = function (): void {
            $this->invoice(50);
            $this->correct($this->payOnSheet(40, $this->admin), ['amount' => 50]);
        };

        $add();
        $one = $this->queries();

        for ($i = 0; $i < 5; $i++) {
            $add();
        }

        $this->list()->assertJsonCount(6, 'data');
        $this->assertSame($one, $this->queries());
    }

    private function queries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->list()->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
