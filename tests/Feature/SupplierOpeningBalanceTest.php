<?php

namespace Tests\Feature;

use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Services\OpeningBalanceService;
use App\Support\LocalDateRange;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SupplierOpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Warehouse $shelf;
    private User $admin;
    private Supplier $supplier;
    private Product $product;
    private OpeningBalanceService $openings;
    private LedgerService $ledger;
    private int $year;

    private const EVE = '2026-12-31';

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $store          = Store::factory()->withShelf()->create(['tenant_id' => $this->tenant->id]);
        $this->shelf    = $store->shelf;
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'unit' => 'pcs']);
        $this->year     = LocalDateRange::today(LocalDateRange::businessTimezone())->year;

        $this->openings = app(OpeningBalanceService::class);
        $this->ledger   = app(LedgerService::class);
    }

    private function open(float $amount, ?Supplier $supplier = null): PurchaseOrder
    {
        return $this->openings->openSupplier($supplier ?? $this->supplier, $amount, self::EVE, $this->admin);
    }

    private function purchase(int $pieces, ?Supplier $supplier = null): PurchaseOrder
    {
        $id = $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'items'       => [[
                'product_id'   => $this->product->id,
                'warehouse_id' => $this->shelf->id,
                'quantity'     => $pieces,
                'unit_price'   => 10,
            ]],
        ])->assertStatus(201)->json('data.id');

        return PurchaseOrder::findOrFail($id);
    }

    private function pay(float $amount, ?PurchaseOrder $purchaseOrder = null): void
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', array_filter([
            'supplier_id'       => $this->supplier->id,
            'purchase_order_id' => $purchaseOrder?->id,
            'amount'            => $amount,
            'method'            => 'cash',
        ]))->assertStatus(201);
    }

    private function remaining(PurchaseOrder $purchaseOrder): float
    {
        return (float) $this->actingAs($this->admin)
            ->getJson("/api/purchase-orders/{$purchaseOrder->id}")
            ->assertOk()
            ->json('data.amount_remaining');
    }

    private function balance(): float
    {
        return $this->ledger->getSupplierBalance($this->tenant->id, $this->supplier->id);
    }

    private function assertRefused(callable $action, string $field): void
    {
        $purchases = PurchaseOrder::withTrashed()->count();
        $entries = LedgerEntry::count();

        try {
            $action();
            $this->fail('Expected the opening balance to be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }

        $this->assertSame($purchases, PurchaseOrder::withTrashed()->count(), 'A refused opening writes no purchase order.');
        $this->assertSame($entries, LedgerEntry::count(), 'A refused opening writes no ledger entry.');
    }

    public function test_an_opening_balance_is_an_item_less_purchase_with_one_charge(): void
    {
        $po = $this->open(1000);

        $this->assertSame(PurchaseOrder::KIND_OPENING, $po->kind);
        $this->assertTrue($po->isOpening());
        $this->assertSame('POB-001', $po->invoice_number);
        $this->assertEquals(1000, $po->total);
        $this->assertSame(self::EVE, (string) $po->fresh()->order_date);
        $this->assertSame(0, $po->items()->count());

        $entries = LedgerEntry::where('supplier_id', $this->supplier->id)->get();
        $this->assertCount(1, $entries);
        $this->assertSame('PURCHASE_CHARGE', $entries->first()->type);
        $this->assertEquals(1000, $entries->first()->amount);
        $this->assertSame($po->id, (int) $entries->first()->reference_id);
        $this->assertEquals(1000, $this->balance());
    }

    public function test_a_normal_purchase_is_still_a_purchase(): void
    {
        $this->assertSame(PurchaseOrder::KIND_PURCHASE, $this->purchase(1)->kind);
        $this->assertSame(1, PurchaseOrder::purchases()->count());
        $this->assertSame(0, PurchaseOrder::opening()->count());
    }

    public function test_a_second_active_opening_for_the_same_supplier_is_refused(): void
    {
        $this->open(1000);

        $this->assertRefused(fn () => $this->open(500), 'supplier');
        $this->assertSame(1, PurchaseOrder::opening()->count());
    }

    public function test_a_cancelled_opening_can_be_replaced_and_stays_in_history(): void
    {
        $first = $this->open(1000);
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$first->id}")->assertOk();

        $replacement = $this->open(1500);

        $this->assertSoftDeleted('purchase_orders', ['id' => $first->id]);
        $this->assertSame('POB-002', $replacement->invoice_number);
        $this->assertEquals(1500, $this->balance());
    }

    public function test_the_database_refuses_a_second_active_opening_written_around_the_service(): void
    {
        $this->open(1000);

        $this->expectException(QueryException::class);

        PurchaseOrder::create([
            'tenant_id' => $this->tenant->id, 'supplier_id' => $this->supplier->id,
            'invoice_number' => 'POB-999', 'kind' => PurchaseOrder::KIND_OPENING,
            'total' => 500, 'order_date' => self::EVE,
        ]);
    }

    public function test_a_supplier_who_already_has_a_purchase_is_refused(): void
    {
        $this->purchase(1);

        $this->assertRefused(fn () => $this->open(1000), 'supplier');
    }

    public function test_a_supplier_with_only_a_cancelled_purchase_is_refused(): void
    {
        $po = $this->purchase(1);
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$po->id}")->assertOk();

        $this->assertRefused(fn () => $this->open(1000), 'supplier');
    }

    public function test_a_supplier_paid_in_advance_but_without_a_purchase_is_refused(): void
    {
        $this->pay(200);

        $this->assertRefused(fn () => $this->open(1000), 'supplier');
    }

    public function test_a_zero_or_negative_amount_is_refused(): void
    {
        $this->assertRefused(fn () => $this->open(0), 'amount');
        $this->assertRefused(fn () => $this->open(-50), 'amount');
    }

    public function test_opening_numbers_count_up_and_leave_normal_purchase_numbers_alone(): void
    {
        $other = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->assertSame('POB-001', $this->open(100, $other)->invoice_number);
        $this->assertSame('POB-002', $this->open(200)->invoice_number);

        $this->assertSame("{$this->year}-001", $this->purchase(1)->invoice_number);
    }

    public function test_an_opening_between_two_purchases_does_not_change_their_numbering(): void
    {
        $first = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->assertSame("{$this->year}-001", $this->purchase(1, $first)->invoice_number);

        foreach (range(1, 3) as $i) {
            $this->open(500, Supplier::factory()->create(['tenant_id' => $this->tenant->id]));
        }

        $this->assertSame("{$this->year}-002", $this->purchase(1, $first)->invoice_number);
    }

    public function test_a_payment_pays_the_opening_balance_without_creating_credit(): void
    {
        $po = $this->open(1000);

        $this->pay(400, $po);

        $this->assertEquals(600, $this->balance());
        $this->assertEquals(600, $this->remaining($po));
        $this->assertSame(0.0, $this->ledger->supplierAvailableCredit($this->tenant->id, $this->supplier->id));
    }

    public function test_the_opening_balance_is_paid_before_a_later_purchase(): void
    {
        $opening = $this->open(1000);
        $later = $this->purchase(5);

        $this->pay(1020);

        $this->assertEquals(0, $this->remaining($opening));
        $this->assertEquals(30, $this->remaining($later));
    }

    public function test_cancelling_an_unpaid_opening_brings_the_balance_back_to_zero(): void
    {
        $po = $this->open(1000);

        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$po->id}")->assertOk();

        $this->assertSoftDeleted('purchase_orders', ['id' => $po->id]);
        $this->assertEquals(0, $this->balance());
    }
}
