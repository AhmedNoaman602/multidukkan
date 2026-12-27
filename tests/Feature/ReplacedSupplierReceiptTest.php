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
use App\Support\LocalDateRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Once a supplier payment is corrected, every list shows only the new one. Clock frozen at
// 2026-12-19 12:00 shop time; the payment is dated the day before.
class ReplacedSupplierReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Supplier $supplier;
    private Product $product;
    private User $admin;
    private Warehouse $shelf;

    protected function setUp(): void
    {
        parent::setUp();

        $timezone = LocalDateRange::businessTimezone();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', $timezone));

        $this->tenant   = Tenant::factory()->create(['created_at' => Carbon::parse('2026-10-01 09:00:00', $timezone)]);
        $store          = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'tenant_admin', 'store_id' => null]);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $store->id]);
        Inventory::factory()->create([
            'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->shelf->id, 'product_id' => $this->product->id, 'quantity' => 0,
        ]);
    }

    private function purchase(float $total): int
    {
        return $this->actingAs($this->admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'items'       => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'warehouse_id' => $this->shelf->id, 'unit_price' => $total],
            ],
        ])->assertCreated()->json('data.id');
    }

    /** Paid on the 18th, then corrected to each of the next amounts in turn. */
    private function payThenCorrect(float $amount, float ...$corrections): void
    {
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'amount' => $amount, 'method' => 'cash', 'paid_on' => '2026-12-18',
        ])->assertCreated();

        foreach ($corrections as $correction) {
            $this->actingAs($this->admin)
                ->patchJson('/api/supplier-receipts/'.SupplierReceipt::sole()->id, ['amount' => $correction, 'method' => 'cash'])
                ->assertOk();
        }
    }

    private function get200(string $url): array
    {
        return $this->actingAs($this->admin)->getJson($url)->assertOk()->json();
    }

    private function summaryQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get200("/api/suppliers/{$this->supplier->id}/summary");
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_the_statement_shows_only_the_corrected_payment_and_still_adds_up(): void
    {
        $this->purchase(200);
        $this->payThenCorrect(500, 300, 120);

        foreach ([['2026-12-17', '2026-12-19'], ['2026-12-18', '2026-12-18'], ['2026-12-19', '2026-12-19']] as [$from, $to]) {
            $statement = $this->get200("/api/suppliers/{$this->supplier->id}/statement?from={$from}&to={$to}")['data'];
            $payments  = collect($statement['rows'])->where('kind', 'payment')->pluck('credit')->all();
            $kinds     = collect($statement['rows'])->pluck('kind')->unique()->sort()->values()->all();

            $this->assertSame($from === '2026-12-19' ? [] : ['120.00'], $payments, "payments {$from} to {$to}");
            $this->assertEmpty(array_diff($kinds, ['payment', 'purchase']), "rows {$from} to {$to}");
            $this->assertSame('0.00', $statement['summary']['received']);
            $this->assertEquals(
                app(LedgerService::class)->supplierBalanceBefore(
                    $this->tenant->id, $this->supplier->id, Carbon::parse($to)->addDay()->toDateString()
                ),
                $statement['closing'],
                "closing {$from} to {$to}"
            );
        }

        $this->assertSame('80.00', $statement['closing']);
    }

    public function test_the_statement_marks_only_the_corrected_payment_as_edited(): void
    {
        $this->purchase(200);
        $this->payThenCorrect(500, 120);
        $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'amount' => 30, 'method' => 'cash',
        ])->assertCreated();

        $rows = $this->get200("/api/suppliers/{$this->supplier->id}/statement?from=2026-12-18&to=2026-12-19")['data']['rows'];

        $this->assertSame(
            [['payment', '120.00', true], ['purchase', '0.00', false], ['payment', '30.00', false]],
            array_map(fn (array $row) => [$row['kind'], $row['credit'], $row['edited']], $rows)
        );
    }

    public function test_the_history_and_the_activity_page_show_only_the_corrected_payment(): void
    {
        $this->purchase(200);
        $this->payThenCorrect(500, 300, 120);

        $page = $this->get200("/api/suppliers/{$this->supplier->id}/ledger");
        $this->assertSame(['PURCHASE_CHARGE', 'SUPPLIER_PAYMENT'], collect($page['history'])->pluck('type')->sort()->values()->all());
        $this->assertSame(2, $page['meta']['total']);
        $this->assertEquals(80, $page['balance']);

        foreach (['/api/audit-log?source=ledger', '/api/audit-log'] as $url) {
            $rows = collect($this->get200($url)['data'])->where('source', 'ledger');
            $this->assertSame(['PURCHASE_CHARGE', 'SUPPLIER_PAYMENT'], $rows->pluck('type')->sort()->values()->all(), $url);
            $this->assertEquals(120, $rows->firstWhere('type', 'SUPPLIER_PAYMENT')['amount']);
        }
    }

    public function test_the_activity_page_names_the_supplier_of_every_correction(): void
    {
        $this->payThenCorrect(500, 300, 120);

        $rows = collect($this->get200('/api/audit-log?source=audit')['data'])->where('auditable_type', 'SupplierReceipt');

        $this->assertCount(2, $rows);
        $this->assertSame([$this->supplier->name], $rows->pluck('entity_name')->unique()->values()->all());
        $this->assertEqualsCanonicalizing([['500.00', '300.00'], ['300.00', '120.00']], $rows->pluck('changes.amount')->all());
    }

    public function test_the_supplier_page_counts_only_the_corrected_payment(): void
    {
        $purchase = $this->purchase(200);
        $this->payThenCorrect(500, 120);

        $page = $this->get200("/api/suppliers/{$this->supplier->id}/summary");

        $this->assertEquals([[120, $purchase]], collect($page['payments'])->map(fn ($p) => [(float) $p['amount'], $p['purchase_order_id']])->all());
        $this->assertEquals(80, $page['balance']);
        $this->assertEquals(0, $page['available_credit']);
        $this->assertEquals(80, $page['purchase_orders'][0]['amount_remaining']);
    }

    public function test_the_supplier_page_does_not_query_once_per_purchase(): void
    {
        $this->purchase(10);
        $this->purchase(10);
        $two = $this->summaryQueries();

        foreach (range(1, 4) as $ignored) {
            $this->purchase(10);
        }

        $this->assertSame($two, $this->summaryQueries());
    }
}
