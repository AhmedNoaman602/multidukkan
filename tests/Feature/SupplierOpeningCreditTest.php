<?php

namespace Tests\Feature;

use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierPayment;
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
 * Credit the shop had with a supplier in the old program (paid in advance) comes in as one
 * SUPPLIER_OPENING_CREDIT dated the eve of go-live. The next purchase spends it like any other credit.
 */
class SupplierOpeningCreditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Warehouse $shelf;
    private User $admin;
    private Supplier $supplier;
    private Product $product;
    private OpeningBalanceService $openings;
    private LedgerService $ledger;
    private string $today;
    private string $eve;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $store          = Store::factory()->withShelf()->create(['tenant_id' => $this->tenant->id]);
        $this->shelf    = $store->shelf;
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'unit' => 'pcs']);

        $this->openings = app(OpeningBalanceService::class);
        $this->ledger   = app(LedgerService::class);
        $this->today    = LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();
        $this->eve      = LocalDateRange::today(LocalDateRange::businessTimezone())->subDay()->toDateString();
    }

    private function credit(float $amount = 200): LedgerEntry
    {
        return $this->openings->openSupplierCredit($this->supplier, $amount, $this->eve, $this->admin);
    }

    private function debt(float $amount = 1000): PurchaseOrder
    {
        return $this->openings->openSupplier($this->supplier, $amount, $this->eve, $this->admin);
    }

    private function purchase(int $pieces = 30): PurchaseOrder
    {
        $id = $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'items'       => [[
                'product_id'   => $this->product->id,
                'warehouse_id' => $this->shelf->id,
                'quantity'     => $pieces,
                'unit_price'   => 10,
            ]],
        ])->assertStatus(201)->json('data.id');

        return PurchaseOrder::findOrFail($id);
    }

    private function balance(): float
    {
        return $this->ledger->getSupplierBalance($this->tenant->id, $this->supplier->id);
    }

    private function statement(string $from, string $to)
    {
        return $this->actingAs($this->admin)
            ->getJson("/api/suppliers/{$this->supplier->id}/statement?from={$from}&to={$to}")
            ->assertOk();
    }

    private function assertRefused(callable $action, string $field): void
    {
        $purchases = PurchaseOrder::withTrashed()->count();
        $entries   = LedgerEntry::count();

        try {
            $action();
            $this->fail('Expected the opening credit to be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }

        $this->assertSame($purchases, PurchaseOrder::withTrashed()->count(), 'A refused opening writes no purchase order.');
        $this->assertSame($entries, LedgerEntry::count(), 'A refused opening writes no ledger entry.');
    }

    public function test_an_opening_credit_is_one_credit_entry_dated_the_eve(): void
    {
        $entry = $this->credit(200);

        $this->assertSame('SUPPLIER_OPENING_CREDIT', $entry->type);
        $this->assertSame('credit', $entry->direction);
        $this->assertSame('supplier', $entry->entity_type);
        $this->assertSame($this->supplier->id, (int) $entry->entity_id);
        $this->assertSame('opening', $entry->reference_type);
        $this->assertEquals(200, $entry->amount);
        $this->assertSame(1, LedgerEntry::where('supplier_id', $this->supplier->id)->count());
        $this->assertSame(0, PurchaseOrder::withTrashed()->count());
        $this->assertSame(0, SupplierPayment::withTrashed()->count(), 'No money moved, so no payment row.');
        $this->assertEquals(-200, $this->balance());
        $this->assertEquals(200, $this->ledger->supplierAvailableCredit($this->tenant->id, $this->supplier->id));

        $day = $entry->fresh()->created_at->setTimezone(LocalDateRange::businessTimezone())->toDateString();
        $this->assertSame($this->eve, $day);
    }

    public function test_the_next_purchase_spends_the_opening_credit(): void
    {
        $this->credit(200);

        $po = $this->purchase(30);

        $this->assertEquals(100, $this->balance());
        $this->assertSame(1, SupplierPayment::where('purchase_order_id', $po->id)->where('method', 'credit')->count());
        $this->actingAs($this->admin)->getJson("/api/purchase-orders/{$po->id}")->assertJsonPath('data.amount_remaining', 100);
    }

    public function test_the_supplier_can_pay_the_opening_credit_back(): void
    {
        $this->credit(200);

        $this->actingAs($this->admin)->postJson("/api/suppliers/{$this->supplier->id}/refunds", [
            'amount' => 200, 'method' => 'cash',
        ])->assertStatus(201);

        $this->assertEquals(0, $this->balance());
    }

    public function test_a_second_opening_credit_is_refused(): void
    {
        $this->credit(200);

        $this->assertRefused(fn () => $this->credit(50), 'supplier');
    }

    public function test_an_opening_credit_after_an_opening_debt_is_refused(): void
    {
        $this->debt();

        $this->assertRefused(fn () => $this->credit(), 'supplier');
    }

    public function test_an_opening_debt_after_an_opening_credit_is_refused(): void
    {
        $this->credit();

        $this->assertRefused(fn () => $this->debt(), 'supplier');
    }

    public function test_a_supplier_with_a_purchase_is_refused(): void
    {
        $this->purchase(1);

        $this->assertRefused(fn () => $this->credit(), 'supplier');
    }

    public function test_a_supplier_paid_in_advance_is_refused(): void
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'amount' => 200, 'method' => 'cash',
        ])->assertStatus(201);

        $this->assertRefused(fn () => $this->credit(), 'supplier');
    }

    public function test_a_zero_or_negative_amount_is_refused(): void
    {
        $this->assertRefused(fn () => $this->credit(0), 'amount');
        $this->assertRefused(fn () => $this->credit(-10), 'amount');
    }

    public function test_the_statement_shows_an_opening_credit_row_on_the_eve(): void
    {
        $this->credit(200);

        $response = $this->statement($this->eve, $this->eve)
            ->assertJsonPath('data.summary.opening_credit', '200.00')
            ->assertJsonPath('data.summary.opening', '0.00')
            ->assertJsonPath('data.summary.paid', '0.00')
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
}
