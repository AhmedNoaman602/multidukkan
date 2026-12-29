<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
use App\Services\LedgerService;
use App\Support\LocalDateRange;

// A cash sheet is saved in one request: every line or none. Each line pays the customer's
// unpaid invoices oldest first and keeps the rest as credit. Clock frozen at 2026-12-19 12:00 local.
class CashSheetTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Store $store;
    private Warehouse $warehouse;
    private Product $product;
    private Customer $ali;
    private Customer $omar;
    private string $tz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tz = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $this->tz));

        $this->tenant    = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $this->tz)]);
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

    private function save(array $lines, ?string $date = null, ?User $user = null, ?string $key = null): TestResponse
    {
        $body = ['lines' => $lines];
        if ($date !== null) {
            $body['sheet_date'] = $date;
        }

        return $this->actingAs($user ?? $this->admin)
            ->withHeaders($key === null ? [] : ['Idempotency-Key' => $key])
            ->postJson('/api/cash-sheets', $body);
    }

    private function balance(Customer $customer): float
    {
        return app(LedgerService::class)->getBalance($this->tenant->id, $customer->id);
    }

    private function assertNothingSaved(): void
    {
        $this->assertDatabaseCount('cash_sheets', 0);
        $this->assertDatabaseCount('cash_sheet_lines', 0);
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, LedgerEntry::whereIn('type', ['PAYMENT', 'CREDIT_APPLY'])->count());
    }

    // ── Saving ──

    public function test_a_sheet_pays_invoices_oldest_first_and_keeps_the_rest_as_credit(): void
    {
        $order = $this->unpaidOrder($this->ali, 300);

        $response = $this->save([$this->line($this->ali, 500), $this->line($this->omar, 80, 'instapay')])
            ->assertStatus(201)
            ->assertJsonPath('data.sheet_date', '2026-12-19')
            ->assertJsonPath('data.total', '580.00')
            ->assertJsonPath('data.lines.0.position', 1)
            ->assertJsonPath('data.lines.0.customer.id', $this->ali->id)
            ->assertJsonPath('data.lines.0.amount', '500.00')
            ->assertJsonPath('data.lines.0.credit_amount', '200.00')
            ->assertJsonPath('data.lines.1.position', 2)
            ->assertJsonPath('data.lines.1.method', 'instapay')
            ->assertJsonPath('data.lines.1.credit_amount', '80.00');

        $sheetId = $response->json('data.id');
        $this->assertDatabaseHas('cash_sheets', [
            'id'         => $sheetId,
            'tenant_id'  => $this->tenant->id,
            'store_id'   => null,
            'user_id'    => $this->admin->id,
            'sheet_date' => '2026-12-19',
            'total'      => 580,
        ]);

        $aliLine = $response->json('data.lines.0.id');
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'amount' => 300, 'cash_sheet_line_id' => $aliLine]);
        $this->assertSame(1, Payment::count());
        $this->assertEquals(-200, $this->balance($this->ali));
        $this->assertEquals(-80, $this->balance($this->omar));
    }

    public function test_a_sheet_for_yesterday_dates_every_payment_and_ledger_row_at_its_end(): void
    {
        $this->unpaidOrder($this->ali, 300);

        $this->save([$this->line($this->ali, 500), $this->line($this->omar, 80)], '2026-12-18')
            ->assertStatus(201)->assertJsonPath('data.sheet_date', '2026-12-18');

        $endOfDay = Carbon::parse('2026-12-18 23:59:59', $this->tz)->utc()->format('Y-m-d H:i:s');
        $this->assertSame([$endOfDay], Payment::pluck('paid_at')->map(fn ($at) => Carbon::parse($at)->format('Y-m-d H:i:s'))->unique()->values()->all());
        $this->assertSame(
            [$endOfDay],
            LedgerEntry::whereIn('type', ['PAYMENT', 'CREDIT_APPLY'])->pluck('created_at')
                ->map(fn ($at) => Carbon::parse($at)->format('Y-m-d H:i:s'))->unique()->values()->all(),
        );
    }

    public function test_the_same_customer_twice_pays_in_the_order_typed(): void
    {
        $this->unpaidOrder($this->ali, 300);

        $this->save([$this->line($this->ali, 200), $this->line($this->ali, 150)])
            ->assertStatus(201)
            ->assertJsonPath('data.lines.0.credit_amount', '0.00')
            ->assertJsonPath('data.lines.1.credit_amount', '50.00');

        $this->assertEquals(-50, $this->balance($this->ali));
    }

    public function test_a_managers_sheet_belongs_to_their_store(): void
    {
        $manager = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'store_manager',
            'store_id'  => $this->store->id,
        ]);

        $this->save([$this->line($this->omar, 50)], user: $manager)->assertStatus(201);

        $this->assertDatabaseHas('cash_sheets', ['store_id' => $this->store->id, 'user_id' => $manager->id]);
    }

    // ── All or nothing ──

    public function test_one_refused_line_saves_nothing_and_names_the_line(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
        $this->unpaidOrder($walkIn, 100);
        $this->unpaidOrder($this->ali, 300);

        $this->save([$this->line($this->ali, 300), $this->line($walkIn, 150)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('lines.1.amount');

        $this->assertNothingSaved();
        $this->assertEquals(300, $this->balance($this->ali));
    }

    // ── Validation ──

    public function test_a_sheet_needs_lines_and_each_line_is_checked(): void
    {
        $stranger = Customer::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);

        $this->save([])->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->save([$this->line($stranger, 50)])->assertStatus(422)->assertJsonValidationErrors('lines.0.customer_id');
        $this->save([$this->line($this->ali, 0)])->assertStatus(422)->assertJsonValidationErrors('lines.0.amount');
        $this->save([$this->line($this->ali, 50, 'gold')])->assertStatus(422)->assertJsonValidationErrors('lines.0.method');

        $this->assertNothingSaved();
    }

    public function test_a_refused_line_names_the_field_in_words(): void
    {
        foreach (['ar' => ['المبلغ', 'العميل', 'طريقة الدفع'], 'en' => ['amount', 'customer', 'payment method']] as $lang => [$amount, $customer, $method]) {
            $this->withHeaders(['X-Locale' => $lang]);

            $errors = $this->save([
                $this->line($this->ali, 50),
                ['amount' => 100000000, 'method' => 'gold'],
            ])->assertStatus(422)->json('errors');

            $this->assertStringContainsString($amount, $errors['lines.1.amount'][0]);
            $this->assertStringContainsString($customer, $errors['lines.1.customer_id'][0]);
            $this->assertStringContainsString($method, $errors['lines.1.method'][0]);
            $this->assertStringNotContainsString('lines.', implode(' ', array_merge(...array_values($errors))));
        }

        $this->assertNothingSaved();
    }

    public function test_the_sheet_date_follows_the_payment_date_rules(): void
    {
        $staff = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'store_staff',
            'store_id'  => $this->store->id,
        ]);

        $this->save([$this->line($this->ali, 50)], '2026-12-20')->assertStatus(422)->assertJsonValidationErrors('sheet_date');
        $this->save([$this->line($this->ali, 50)], '2026-09-30')->assertStatus(422)->assertJsonValidationErrors('sheet_date');
        $this->save([$this->line($this->ali, 50)], '2026-12-18', $staff)->assertStatus(422)->assertJsonValidationErrors('sheet_date');
        $this->assertNothingSaved();

        $this->save([$this->line($this->ali, 50)], '2026-12-19', $staff)->assertStatus(201);
    }

    // ── Retry key ──

    public function test_a_retry_returns_the_same_sheet_and_saves_nothing_twice(): void
    {
        $this->unpaidOrder($this->ali, 300);
        $lines = [$this->line($this->ali, 100), $this->line($this->omar, 40)];

        $first  = $this->save($lines, key: 'sheet-1')->assertStatus(201);
        $second = $this->save($lines, key: 'sheet-1')->assertStatus(201);

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertDatabaseCount('cash_sheets', 1);
        $this->assertSame(1, Payment::count());

        $this->save([$this->line($this->ali, 100)], key: 'sheet-1')->assertStatus(409);
        $this->assertDatabaseCount('cash_sheets', 1);
    }
}
