<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierReturn;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use App\Services\SupplierStatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupplierStatementTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Store $store;
    protected Supplier $supplier;
    protected Product $product;
    protected User $admin;
    protected Warehouse $shelf;
    protected LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'cost_price' => 100]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
        $this->ledger = app(LedgerService::class);
    }

    private function enteredAt(string $cairoTime): void
    {
        $this->travelTo(Carbon::parse($cairoTime, 'Africa/Cairo'));
    }

    private function purchase(int $quantity, float $unitPrice = 100, ?Supplier $supplier = null, ?string $orderDate = null): PurchaseOrder
    {
        $id = $this->actingAs($this->admin)->postJson('/api/purchase-orders', array_filter([
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'order_date'  => $orderDate,
            'items'       => [[
                'product_id'   => $this->product->id,
                'quantity'     => $quantity,
                'warehouse_id' => $this->shelf->id,
                'unit_price'   => $unitPrice,
            ]],
        ]))->assertCreated()->json('data.id');

        return PurchaseOrder::findOrFail($id);
    }

    private function pay(PurchaseOrder $po, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id'       => $this->supplier->id,
            'purchase_order_id' => $po->id,
            'amount'            => $amount,
            'method'            => 'cash',
        ])->assertCreated();
    }

    private function openingOn(string $date): float
    {
        return $this->ledger->supplierBalanceBefore($this->tenant->id, $this->supplier->id, $date);
    }

    private function advance(float $amount): int
    {
        return $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id,
            'amount'      => $amount,
            'method'      => 'bank_transfer',
        ])->assertCreated()->json('payments.0.id');
    }

    private function lastPaymentId(): int
    {
        return SupplierPayment::withTrashed()->where('supplier_id', $this->supplier->id)->max('id');
    }

    private function void(int $paymentId): void
    {
        $receiptId = SupplierPayment::findOrFail($paymentId)->supplier_receipt_id;

        $this->actingAs($this->admin)->deleteJson("/api/supplier-receipts/{$receiptId}")->assertOk();
    }

    private function cancel(PurchaseOrder $po): void
    {
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$po->id}")->assertOk();
    }

    private function giveBack(PurchaseOrder $po, int $quantity, string $settlement = 'credit'): SupplierReturn
    {
        $id = $this->actingAs($this->admin)->postJson("/api/purchase-orders/{$po->id}/returns", [
            'items'      => [['purchase_order_item_id' => $po->items()->firstOrFail()->id, 'quantity' => $quantity]],
            'settlement' => $settlement,
        ])->assertCreated()->json('data.id');

        return SupplierReturn::findOrFail($id);
    }

    private function statement(string $from = '2026-12-01', string $to = '2026-12-31'): array
    {
        return app(SupplierStatementService::class)->forSupplier($this->tenant->id, $this->supplier->id, $from, $to);
    }

    /** Each row moves the balance by its own amounts, and the summary explains the closing. */
    private function assertAddsUp(array $statement): void
    {
        $balance = $statement['opening'];
        foreach ($statement['rows'] as $row) {
            $balance = round($balance + $row['debit'] - $row['credit'], 2);
            $this->assertEquals($balance, $row['balance']);
        }

        $summary = $statement['summary'];
        $this->assertEquals($balance, $statement['closing']);
        $this->assertEquals($statement['closing'], round($statement['opening'] + $summary['purchases'] - $summary['cancelled']
            - $summary['returns'] - $summary['paid'] + $summary['received'], 2));
        $this->assertEquals($this->ledger->getSupplierBalance($this->tenant->id, $this->supplier->id), $statement['closing']);
    }

    private function row(array $statement, int $index): array
    {
        return array_intersect_key($statement['rows'][$index], array_flip(['date', 'kind', 'document', 'method', 'debit', 'credit', 'amount']));
    }

    public function test_the_opening_balance_counts_only_entries_before_the_day(): void
    {
        $this->enteredAt('2026-12-01 12:00');
        $po = $this->purchase(5);

        $this->enteredAt('2026-12-05 12:00');
        $this->pay($po, 200);

        $this->assertEquals(0, $this->openingOn('2026-12-01'));
        $this->assertEquals(500, $this->openingOn('2026-12-02'));
        $this->assertEquals(500, $this->openingOn('2026-12-05'));
        $this->assertEquals(300, $this->openingOn('2026-12-06'));
        $this->assertEquals(
            $this->ledger->getSupplierBalance($this->tenant->id, $this->supplier->id),
            $this->openingOn('2026-12-06'),
        );
    }

    public function test_a_payment_entered_just_after_midnight_belongs_to_the_shops_day_not_the_utc_day(): void
    {
        $this->enteredAt('2026-11-20 12:00');
        $po = $this->purchase(5);

        $this->enteredAt('2026-12-01 00:30');
        $this->pay($po, 200);

        $this->assertEquals(500, $this->openingOn('2026-12-01'));
        $this->assertEquals(300, $this->openingOn('2026-12-02'));
    }

    public function test_another_suppliers_purchases_are_not_counted(): void
    {
        $other = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->enteredAt('2026-12-01 12:00');
        $this->purchase(5);
        $this->purchase(3, 100, $other);

        $this->assertEquals(500, $this->openingOn('2026-12-02'));
        $this->assertEquals(300, $this->ledger->supplierBalanceBefore($this->tenant->id, $other->id, '2026-12-02'));
    }

    public function test_a_purchase_entered_late_counts_from_its_invoice_date(): void
    {
        $this->enteredAt('2026-12-05 12:00');
        $this->purchase(5, 100, null, '2026-12-01');

        $this->assertEquals(0, $this->openingOn('2026-12-01'));
        $this->assertEquals(500, $this->openingOn('2026-12-02'));
    }

    public function test_cancelling_a_late_purchase_counts_on_the_day_it_was_cancelled(): void
    {
        $this->enteredAt('2026-12-05 12:00');
        $po = $this->purchase(5, 100, null, '2026-12-01');

        $this->enteredAt('2026-12-07 12:00');
        $this->actingAs($this->admin)->deleteJson("/api/purchase-orders/{$po->id}")->assertOk();

        $this->assertEquals(500, $this->openingOn('2026-12-02'));
        $this->assertEquals(500, $this->openingOn('2026-12-07'));
        $this->assertEquals(0, $this->openingOn('2026-12-08'));
    }

    public function test_a_late_purchase_falls_in_the_period_of_its_invoice_date(): void
    {
        $this->enteredAt('2026-12-05 12:00');
        $po = $this->purchase(5, 100, null, '2026-12-01');

        $charge = LedgerEntry::where('type', 'PURCHASE_CHARGE')->where('reference_id', $po->id)->firstOrFail();
        $inPeriod = fn (string $from, string $to) => LedgerEntry::whereKey($charge->id)
            ->where($this->ledger->datedBetween($from, $to))->exists();

        $this->assertTrue($inPeriod('2026-12-01', '2026-12-03'));
        $this->assertFalse($inPeriod('2026-12-04', '2026-12-31'));
        $this->assertSame('2026-12-01', $this->ledger->entryDay($charge->type, $po->order_date, $charge->created_at));
    }

    // ── Statement rows ──

    public function test_a_purchase_a_payment_and_its_void_are_three_rows(): void
    {
        $this->enteredAt('2026-12-01 12:00');
        $po = $this->purchase(5);
        $this->enteredAt('2026-12-02 12:00');
        $this->pay($po, 200);
        $this->enteredAt('2026-12-03 12:00');
        $this->void($this->lastPaymentId());

        $statement = $this->statement();

        $this->assertCount(3, $statement['rows']);
        $this->assertEquals(['date' => '2026-12-01', 'kind' => 'purchase', 'document' => $po->invoice_number, 'method' => null, 'debit' => 500, 'credit' => 0, 'amount' => null], $this->row($statement, 0));
        $this->assertEquals(['date' => '2026-12-02', 'kind' => 'payment', 'document' => $po->invoice_number, 'method' => 'cash', 'debit' => 0, 'credit' => 200, 'amount' => null], $this->row($statement, 1));
        $this->assertEquals(['date' => '2026-12-03', 'kind' => 'payment_cancelled', 'document' => $po->invoice_number, 'method' => 'cash', 'debit' => 200, 'credit' => 0, 'amount' => null], $this->row($statement, 2));
        $this->assertEquals(['opening' => 0, 'opening_credit' => 0, 'purchases' => 500, 'cancelled' => 0, 'returns' => 0, 'paid' => 0, 'received' => 0], $statement['summary']);
        $this->assertEquals(500, $statement['closing']);
        $this->assertAddsUp($statement);
    }

    public function test_a_purchase_paid_from_credit_and_its_cancellation_show_as_notes(): void
    {
        $this->enteredAt('2026-12-01 12:00');
        $this->advance(300);
        $this->enteredAt('2026-12-02 12:00');
        $po = $this->purchase(2);
        $this->enteredAt('2026-12-03 12:00');
        $this->cancel($po);

        $statement = $this->statement();

        $this->assertSame(['payment', 'purchase', 'paid_from_credit', 'cancel', 'credit_back'], array_column($statement['rows'], 'kind'));
        $this->assertEquals(['date' => '2026-12-01', 'kind' => 'payment', 'document' => null, 'method' => 'bank_transfer', 'debit' => 0, 'credit' => 300, 'amount' => null], $this->row($statement, 0));
        $this->assertEquals(['date' => '2026-12-02', 'kind' => 'paid_from_credit', 'document' => $po->invoice_number, 'method' => null, 'debit' => 0, 'credit' => 0, 'amount' => 200], $this->row($statement, 2));
        $this->assertEquals(['date' => '2026-12-03', 'kind' => 'cancel', 'document' => $po->invoice_number, 'method' => null, 'debit' => 0, 'credit' => 200, 'amount' => null], $this->row($statement, 3));
        $this->assertEquals(['date' => '2026-12-03', 'kind' => 'credit_back', 'document' => $po->invoice_number, 'method' => null, 'debit' => 0, 'credit' => 0, 'amount' => 200], $this->row($statement, 4));
        $this->assertEquals(-300, $statement['closing']);
        $this->assertAddsUp($statement);
    }

    public function test_half_of_a_credit_payment_before_the_period_stays_a_balance_row(): void
    {
        $this->enteredAt('2026-12-01 12:00');
        $this->advance(300);
        $this->enteredAt('2026-12-02 12:00');
        $po = $this->purchase(2);
        DB::table('ledger_entries')->where('type', 'SUPPLIER_CREDIT_CONSUMED')->update(['created_at' => Carbon::parse('2026-12-01 23:00', 'Africa/Cairo')->utc()]);

        $statement = $this->statement('2026-12-02');

        $this->assertEquals(-100, $statement['opening']);
        $this->assertSame(['purchase', 'credit_used'], array_column($statement['rows'], 'kind'));
        $this->assertEquals(['date' => '2026-12-02', 'kind' => 'credit_used', 'document' => $po->invoice_number, 'method' => null, 'debit' => 0, 'credit' => 200, 'amount' => null], $this->row($statement, 1));
        $this->assertEquals(-100, $statement['closing']);
        $this->assertEquals($this->ledger->getSupplierBalance($this->tenant->id, $this->supplier->id), $statement['closing']);
    }

    public function test_a_return_that_settles_a_purchase_and_keeps_the_rest_as_credit_is_one_row(): void
    {
        $this->enteredAt('2026-12-01 12:00');
        $po = $this->purchase(5);
        $this->pay($po, 450);
        $this->enteredAt('2026-12-04 12:00');
        $return = $this->giveBack($po, 1);

        $statement = $this->statement();

        $this->assertSame(['purchase', 'payment', 'return'], array_column($statement['rows'], 'kind'));
        $this->assertEquals(['date' => '2026-12-04', 'kind' => 'return', 'document' => $return->return_number, 'method' => null, 'debit' => 0, 'credit' => 100, 'amount' => null], $this->row($statement, 2));
        $this->assertEquals(-50, $statement['closing']);
        $this->assertAddsUp($statement);
    }

    public function test_cash_back_for_a_return_is_its_own_row(): void
    {
        $this->enteredAt('2026-12-01 12:00');
        $po = $this->purchase(5);
        $this->pay($po, 500);
        $this->enteredAt('2026-12-04 12:00');
        $return = $this->giveBack($po, 1, 'cash');

        $statement = $this->statement();

        $this->assertSame(['purchase', 'payment', 'return', 'refund'], array_column($statement['rows'], 'kind'));
        $this->assertEquals(['date' => '2026-12-04', 'kind' => 'refund', 'document' => $return->return_number, 'method' => 'cash', 'debit' => 100, 'credit' => 0, 'amount' => null], $this->row($statement, 3));
        $this->assertEquals(['opening' => 0, 'opening_credit' => 0, 'purchases' => 500, 'cancelled' => 0, 'returns' => 100, 'paid' => 500, 'received' => 100], $statement['summary']);
        $this->assertEquals(0, $statement['closing']);
        $this->assertAddsUp($statement);
    }

    public function test_credit_paid_back_by_the_supplier_and_its_reversal_are_two_rows(): void
    {
        $this->enteredAt('2026-12-01 12:00');
        $this->advance(300);
        $this->enteredAt('2026-12-02 12:00');
        $refundId = $this->actingAs($this->admin)->postJson("/api/suppliers/{$this->supplier->id}/refunds", ['amount' => 100, 'method' => 'cash'])
            ->assertCreated()->json('data.id');
        $this->enteredAt('2026-12-03 12:00');
        $this->actingAs($this->admin)->postJson("/api/supplier-refunds/{$refundId}/reverse", ['reason' => 'typed twice'])->assertOk();

        $statement = $this->statement();

        $this->assertEquals(['date' => '2026-12-02', 'kind' => 'refund', 'document' => null, 'method' => 'cash', 'debit' => 100, 'credit' => 0, 'amount' => null], $this->row($statement, 1));
        $this->assertEquals(['date' => '2026-12-03', 'kind' => 'refund_cancelled', 'document' => null, 'method' => 'cash', 'debit' => 0, 'credit' => 100, 'amount' => null], $this->row($statement, 2));
        $this->assertEquals(0, $statement['summary']['received']);
        $this->assertEquals(-300, $statement['closing']);
        $this->assertAddsUp($statement);
    }

    public function test_payments_voided_before_they_were_kept_still_group_by_their_ledger_entries(): void
    {
        $this->enteredAt('2026-12-01 12:00');
        $this->advance(200);
        $po = $this->purchase(2);
        $cash = $this->purchase(1);
        $this->pay($cash, 100);
        $this->enteredAt('2026-12-02 12:00');
        $this->void($this->lastPaymentId());
        $this->cancel($po);
        SupplierPayment::onlyTrashed()->forceDelete();

        $statement = $this->statement();

        $this->assertSame(['payment', 'purchase', 'paid_from_credit', 'purchase', 'payment', 'payment_cancelled', 'cancel', 'credit_back'], array_column($statement['rows'], 'kind'));
        $this->assertEquals(['date' => '2026-12-02', 'kind' => 'payment_cancelled', 'document' => null, 'method' => null, 'debit' => 100, 'credit' => 0, 'amount' => null], $this->row($statement, 5));
        $this->assertEquals(200, $statement['rows'][7]['amount']);
        $this->assertAddsUp($statement);
    }

    public function test_rows_outside_the_period_move_into_the_opening_balance(): void
    {
        $other = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->enteredAt('2026-12-01 12:00');
        $po = $this->purchase(5);
        $this->purchase(3, 100, $other);
        $this->enteredAt('2026-12-05 12:00');
        $this->pay($po, 200);
        $this->enteredAt('2026-12-09 12:00');
        $this->purchase(1);

        $statement = $this->statement('2026-12-03', '2026-12-06');

        $this->assertEquals(500, $statement['opening']);
        $this->assertSame(['payment'], array_column($statement['rows'], 'kind'));
        $this->assertEquals(300, $statement['closing']);
        $this->assertEquals(['debit' => 0, 'credit' => 200], $statement['totals']);
    }
}
