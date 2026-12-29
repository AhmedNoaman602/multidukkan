<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierReceipt;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Services\SupplierPaymentService;
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

// Saving several supplier payments as one sheet: every line or none. Clock frozen at
// 2026-12-19 12:00 shop time.
class SupplierSheetTest extends TestCase
{
    use RefreshDatabase;

    private const MONEY_TABLES = [
        'supplier_sheets', 'supplier_sheet_lines', 'supplier_receipts', 'supplier_payments', 'idempotency_keys',
    ];

    private Tenant $tenant;
    private Store $store;
    private Supplier $delta;
    private Supplier $nile;
    private Product $product;
    private User $admin;
    private Warehouse $shelf;
    private string $tz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tz = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $this->tz));

        $this->tenant  = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $this->tz)]);
        $this->store   = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->delta   = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->nile    = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product = Product::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin   = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'tenant_admin', 'store_id' => null]);
        $this->shelf   = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
    }

    private function purchase(Supplier $supplier, float $total): int
    {
        return $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'items'       => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'warehouse_id' => $this->shelf->id, 'unit_price' => $total],
            ],
        ])->assertCreated()->json('data.id');
    }

    private function line(Supplier $supplier, float $amount, string $method = 'cash'): array
    {
        return ['supplier_id' => $supplier->id, 'amount' => $amount, 'method' => $method];
    }

    private function save(array $lines, ?string $date = null, ?User $user = null, string $key = ''): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)
            ->withHeaders(['Idempotency-Key' => $key])
            ->postJson('/api/supplier-sheets', ['lines' => $lines] + ($date === null ? [] : ['sheet_date' => $date]));
    }

    private function balance(Supplier $supplier): float
    {
        return app(LedgerService::class)->getSupplierBalance($this->tenant->id, $supplier->id);
    }

    private function assertNothingSaved(): void
    {
        foreach (self::MONEY_TABLES as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseMissing('ledger_entries', ['type' => 'SUPPLIER_PAYMENT']);
    }

    // ── Saving ──

    public function test_a_sheet_pays_the_oldest_purchases_first_and_keeps_the_rest_as_credit(): void
    {
        $first  = $this->purchase($this->delta, 200);
        $second = $this->purchase($this->delta, 250);
        $third  = $this->purchase($this->nile, 100);

        $response = $this->save([$this->line($this->delta, 300), $this->line($this->nile, 150, 'instapay')])
            ->assertCreated()
            ->assertJsonPath('data.sheet_date', '2026-12-19')
            ->assertJsonPath('data.total', '450.00')
            ->assertJsonPath('data.user.name', $this->admin->name)
            ->assertJsonPath('data.lines.0.position', 1)
            ->assertJsonPath('data.lines.0.supplier.id', $this->delta->id)
            ->assertJsonPath('data.lines.0.supplier.name', $this->delta->name)
            ->assertJsonPath('data.lines.0.receipt.amount', '300.00')
            ->assertJsonPath('data.lines.0.receipt.credit_amount', '0.00')
            ->assertJsonPath('data.lines.1.position', 2)
            ->assertJsonPath('data.lines.1.supplier.id', $this->nile->id)
            ->assertJsonPath('data.lines.1.receipt.method', 'instapay')
            ->assertJsonPath('data.lines.1.receipt.credit_amount', '50.00');

        $this->assertDatabaseHas('supplier_sheets', [
            'id' => $response->json('data.id'), 'tenant_id' => $this->tenant->id, 'user_id' => $this->admin->id,
            'sheet_date' => '2026-12-19', 'total' => 450,
        ]);
        $this->assertSame(['sheet'], SupplierReceipt::pluck('source')->unique()->all());
        $this->assertSame(
            DB::table('supplier_receipts')->orderBy('id')->pluck('id')->all(),
            DB::table('supplier_sheet_lines')->orderBy('position')->pluck('supplier_receipt_id')->all()
        );
        $this->assertEquals(
            [[$first, 200], [$second, 100], [$third, 100], [null, 50]],
            DB::table('supplier_payments')->orderBy('id')->get()->map(fn ($p) => [$p->purchase_order_id, (float) $p->amount])->all()
        );
        $this->assertEquals(150, $this->balance($this->delta));
        $this->assertEquals(-50, $this->balance($this->nile));
    }

    public function test_a_sheet_for_yesterday_dates_every_payment_and_ledger_row_at_its_end(): void
    {
        $this->purchase($this->delta, 200);

        $this->save([$this->line($this->delta, 300), $this->line($this->nile, 80)], '2026-12-18')
            ->assertCreated()->assertJsonPath('data.sheet_date', '2026-12-18');

        $moments = collect(['supplier_receipts' => 'paid_at', 'supplier_payments' => 'paid_at'])
            ->flatMap(fn (string $column, string $table) => DB::table($table)->pluck($column))
            ->concat(DB::table('ledger_entries')->where('type', 'SUPPLIER_PAYMENT')->pluck('created_at'))
            ->map(fn ($at) => Carbon::parse($at)->format('Y-m-d H:i:s'));

        $this->assertCount(8, $moments);
        $this->assertSame(
            [Carbon::parse('2026-12-18 23:59:59', $this->tz)->utc()->format('Y-m-d H:i:s')],
            $moments->unique()->values()->all()
        );
    }

    public function test_the_same_supplier_twice_pays_in_the_order_typed(): void
    {
        $purchase = $this->purchase($this->delta, 200);

        $this->save([$this->line($this->delta, 150), $this->line($this->delta, 100, 'check')])
            ->assertCreated()
            ->assertJsonPath('data.lines.0.receipt.credit_amount', '0.00')
            ->assertJsonPath('data.lines.1.receipt.credit_amount', '50.00');

        $this->assertEquals(
            [[$purchase, 150, 'cash'], [$purchase, 50, 'check'], [null, 50, 'check']],
            DB::table('supplier_payments')->orderBy('id')->get()->map(fn ($p) => [$p->purchase_order_id, (float) $p->amount, $p->method])->all()
        );
        $this->assertEquals(-50, $this->balance($this->delta));
    }

    public function test_a_sheet_leaves_the_customer_sheets_alone(): void
    {
        $this->save([$this->line($this->delta, 100)])->assertCreated();

        $this->assertDatabaseCount('cash_sheets', 0);
        $this->assertDatabaseCount('customer_receipts', 0);
        $this->actingAs($this->admin)->getJson('/api/cash-sheets')->assertOk()->assertJsonPath('meta.total', 0);
    }

    // ── All or nothing ──

    public function test_a_line_that_fails_saves_nothing_and_names_the_line(): void
    {
        $this->purchase($this->delta, 200);
        $nile = $this->nile->id;
        SupplierReceipt::creating(function (SupplierReceipt $receipt) use ($nile) {
            if ($receipt->supplier_id === $nile) {
                throw ValidationException::withMessages(['amount' => 'refused']);
            }
        });

        $this->save([$this->line($this->delta, 300), $this->line($this->nile, 50)], key: 'sheet-1')
            ->assertStatus(422)
            ->assertJsonValidationErrors('lines.1.amount');

        $this->assertNothingSaved();
        $this->assertEquals(200, $this->balance($this->delta));
    }

    // ── Who and what is accepted ──

    public function test_only_the_owner_can_save_a_supplier_sheet(): void
    {
        foreach (['store_manager', 'store_staff'] as $role) {
            $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => $role, 'store_id' => $this->store->id]);

            $this->save([$this->line($this->delta, 50)], user: $user)->assertStatus(403);
            $this->save([], user: $user)->assertStatus(403);
        }

        $this->assertNothingSaved();
    }

    public function test_a_guest_cannot_save_a_supplier_sheet(): void
    {
        $this->postJson('/api/supplier-sheets', ['lines' => [$this->line($this->delta, 50)]])->assertStatus(401);

        $this->assertNothingSaved();
    }

    public function test_a_sheet_needs_lines_and_each_line_is_checked(): void
    {
        $stranger = Supplier::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);

        $this->save([])->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->save(array_fill(0, 201, $this->line($this->delta, 1)))->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->save([$this->line($stranger, 50)])->assertStatus(422)->assertJsonValidationErrors('lines.0.supplier_id');
        $this->save([$this->line($this->delta, 0)])->assertStatus(422)->assertJsonValidationErrors('lines.0.amount');
        $this->save([$this->line($this->delta, 10.555)])->assertStatus(422)->assertJsonValidationErrors('lines.0.amount');
        $this->save([$this->line($this->delta, 50, 'credit')])->assertStatus(422)->assertJsonValidationErrors('lines.0.method');
        $this->save([$this->line($this->delta, 50), ['amount' => 5, 'method' => 'cash']])->assertStatus(422)->assertJsonValidationErrors('lines.1.supplier_id');

        $this->assertNothingSaved();
    }

    public function test_a_refused_line_names_the_field_in_words(): void
    {
        foreach (['ar' => ['المبلغ', 'المورد', 'طريقة الدفع'], 'en' => ['amount', 'supplier', 'payment method']] as $lang => [$amount, $supplier, $method]) {
            $this->withHeaders(['X-Locale' => $lang]);

            $errors = $this->save([
                $this->line($this->delta, 50),
                ['amount' => 100000000, 'method' => 'gold'],
            ])->assertStatus(422)->json('errors');

            $this->assertStringContainsString($amount, $errors['lines.1.amount'][0]);
            $this->assertStringContainsString($supplier, $errors['lines.1.supplier_id'][0]);
            $this->assertStringContainsString($method, $errors['lines.1.method'][0]);
            $this->assertStringNotContainsString('lines.', implode(' ', array_merge(...array_values($errors))));
        }

        $this->assertNothingSaved();
    }

    public function test_the_sheet_date_follows_the_payment_date_rules(): void
    {
        foreach (['2026-12-20', '2026-09-30', '18/12/2026'] as $date) {
            $this->save([$this->line($this->delta, 50)], $date)->assertStatus(422)->assertJsonValidationErrors('sheet_date');
        }

        $this->assertNothingSaved();
    }

    // ── Retry key ──

    public function test_a_retry_returns_the_same_sheet_and_saves_nothing_twice(): void
    {
        $lines = [$this->line($this->delta, 100), $this->line($this->nile, 40)];

        $first  = $this->save($lines, key: 'sheet-1')->assertCreated();
        $second = $this->save($lines, key: 'sheet-1')->assertCreated();

        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertDatabaseCount('supplier_sheets', 1);
        $this->assertDatabaseCount('supplier_payments', 2);

        $this->save([$this->line($this->delta, 100)], key: 'sheet-1')->assertStatus(409);
        $this->save($lines, '2026-12-18', key: 'sheet-1')->assertStatus(409);
        $this->assertDatabaseCount('supplier_sheets', 1);
        $this->assertEquals(-100, $this->balance($this->delta));
    }

    public function test_a_key_used_for_a_supplier_sheet_cannot_save_anything_else(): void
    {
        $this->save([$this->line($this->delta, 100)], key: 'same-key')->assertCreated();

        $this->actingAs($this->admin)->withHeaders(['Idempotency-Key' => 'same-key'])
            ->postJson('/api/supplier-payments', $this->line($this->delta, 100))
            ->assertStatus(409);

        $this->assertDatabaseCount('supplier_payments', 1);
    }

    // ── After saving ──

    public function test_a_supplier_on_a_sheet_cannot_be_deleted(): void
    {
        $this->save([$this->line($this->delta, 100)])->assertCreated();
        app(SupplierPaymentService::class)->cancelReceipt(SupplierReceipt::sole(), $this->admin);

        $this->actingAs($this->admin)->deleteJson("/api/suppliers/{$this->delta->id}")->assertStatus(422);

        $this->assertDatabaseHas('suppliers', ['id' => $this->delta->id, 'deleted_at' => null]);
    }
}
