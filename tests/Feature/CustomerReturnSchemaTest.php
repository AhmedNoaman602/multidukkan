<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomerReturnSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const CHECK_FAILED = 3819;
    private const DUPLICATE_KEY = 1062;
    private const ROW_IS_REFERENCED = 1451;

    protected Tenant $tenant;
    protected Store $store;
    protected Warehouse $shelf;
    protected User $admin;
    protected Customer $customer;
    protected Product $product;
    protected Order $order;
    protected OrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->shelf    = Warehouse::factory()->shelf()->create(['tenant_id' => $this->tenant->id, 'store_id' => $this->store->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->product  = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 50, 'cost_price' => 20]);
        $this->order    = Order::factory()->create([
            'tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'customer_id' => $this->customer->id,
        ]);
        $this->item     = OrderItem::factory()->create([
            'order_id' => $this->order->id, 'product_id' => $this->product->id, 'warehouse_id' => $this->shelf->id,
            'quantity' => 4, 'unit_price' => 50,
        ]);
    }

    private function insertReturn(array $overrides = []): int
    {
        return DB::table('customer_returns')->insertGetId(array_merge([
            'tenant_id'     => $this->tenant->id,
            'store_id'      => $this->store->id,
            'customer_id'   => $this->customer->id,
            'order_id'      => $this->order->id,
            'return_number' => 'R2026-001',
            'return_date'   => '2026-11-27',
            'total_value'   => 100,
            'offset_amount' => 40,
            'cash_amount'   => 50,
            'credit_amount' => 10,
            'created_by'    => $this->admin->id,
            'created_at'    => now(),
            'updated_at'    => now(),
        ], $overrides));
    }

    private function insertItem(int $returnId, array $overrides = []): int
    {
        return DB::table('customer_return_items')->insertGetId(array_merge([
            'tenant_id'          => $this->tenant->id,
            'customer_return_id' => $returnId,
            'order_item_id'      => $this->item->id,
            'product_id'         => $this->product->id,
            'warehouse_id'       => $this->shelf->id,
            'quantity'           => 2,
            'conversion_factor'  => 1,
            'base_quantity'      => 2,
            'line_value'         => 100,
            'unit_cost'          => 20,
            'created_at'         => now(),
            'updated_at'         => now(),
        ], $overrides));
    }

    private function insertOffset(?int $returnId, array $overrides = []): void
    {
        DB::table('payments')->insert(array_merge([
            'tenant_id'          => $this->tenant->id,
            'order_id'           => $this->order->id,
            'customer_id'        => $this->customer->id,
            'amount'             => 40,
            'method'             => 'return_offset',
            'counts_as_cash'     => false,
            'is_auto_reversible' => false,
            'customer_return_id' => $returnId,
            'paid_at'            => now(),
            'created_at'         => now(),
            'updated_at'         => now(),
        ], $overrides));
    }

    private function assertRejected(callable $write, int $code, string $what): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->assertSame($code, $e->errorInfo[1] ?? null, "{$what}: expected MySQL error {$code}, got: ".$e->getMessage());

            return;
        }

        $this->fail("The database accepted: {$what}");
    }

    public function test_a_valid_return_with_a_line_is_stored_and_starts_as_posted(): void
    {
        $returnId = $this->insertReturn();
        $this->insertItem($returnId);

        $this->assertDatabaseHas('customer_returns', ['id' => $returnId, 'status' => 'posted', 'reversed_at' => null, 'reversed_by' => null]);
        $this->assertDatabaseHas('customer_return_items', ['customer_return_id' => $returnId, 'base_quantity' => 2]);
    }

    public function test_the_breakdown_and_status_have_safe_defaults(): void
    {
        $zeroId = DB::table('customer_returns')->insertGetId([
            'tenant_id' => $this->tenant->id, 'store_id' => $this->store->id, 'customer_id' => $this->customer->id,
            'order_id' => $this->order->id, 'return_number' => 'R2026-002', 'return_date' => '2026-11-27',
            'total_value' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $zero = DB::table('customer_returns')->find($zeroId);
        $this->assertEquals([0, 0, 0, 'posted'], [(float) $zero->offset_amount, (float) $zero->cash_amount, (float) $zero->credit_amount, $zero->status]);
    }

    public function test_return_numbers_are_unique_within_a_tenant(): void
    {
        $this->insertReturn();

        $this->assertRejected(fn () => $this->insertReturn(), self::DUPLICATE_KEY, 'two returns numbered R2026-001 in one tenant');
        $this->assertSame(1, DB::table('customer_returns')->count());
    }

    public function test_two_tenants_can_use_the_same_return_number(): void
    {
        $this->insertReturn();

        $other         = Tenant::factory()->create();
        $otherStore    = Store::factory()->create(['tenant_id' => $other->id]);
        $otherCustomer = Customer::factory()->create(['tenant_id' => $other->id]);
        $otherOrder    = Order::factory()->create(['tenant_id' => $other->id, 'store_id' => $otherStore->id, 'customer_id' => $otherCustomer->id]);

        $this->insertReturn([
            'tenant_id' => $other->id, 'store_id' => $otherStore->id, 'customer_id' => $otherCustomer->id,
            'order_id' => $otherOrder->id, 'created_by' => null,
        ]);

        $this->assertSame(2, DB::table('customer_returns')->where('return_number', 'R2026-001')->count());
    }

    public function test_the_money_breakdown_must_add_up_to_the_total(): void
    {
        $this->assertRejected(
            fn () => $this->insertReturn(['total_value' => 100, 'offset_amount' => 40, 'cash_amount' => 50, 'credit_amount' => 9.99]),
            self::CHECK_FAILED, 'a breakdown of 99.99 for a total of 100'
        );
        $this->assertSame(0, DB::table('customer_returns')->count());
    }

    public function test_no_return_amount_can_be_negative(): void
    {
        foreach ([
            ['total_value' => -10, 'offset_amount' => 0, 'cash_amount' => 0, 'credit_amount' => -10],
            ['total_value' => 10, 'offset_amount' => -5, 'cash_amount' => 15, 'credit_amount' => 0],
            ['total_value' => 10, 'offset_amount' => 15, 'cash_amount' => -5, 'credit_amount' => 0],
            ['total_value' => 10, 'offset_amount' => 15, 'cash_amount' => 0, 'credit_amount' => -5],
        ] as $amounts) {
            $this->assertRejected(fn () => $this->insertReturn($amounts), self::CHECK_FAILED, 'negative amounts '.json_encode($amounts));
        }

        $this->assertSame(0, DB::table('customer_returns')->count());
    }

    public function test_status_must_be_posted_or_reversed(): void
    {
        $this->assertRejected(fn () => $this->insertReturn(['status' => 'cancelled']), self::CHECK_FAILED, 'status "cancelled"');
    }

    public function test_reversed_at_is_set_exactly_when_the_return_is_reversed(): void
    {
        $this->assertRejected(fn () => $this->insertReturn(['status' => 'reversed']), self::CHECK_FAILED, 'reversed without reversed_at');
        $this->assertRejected(fn () => $this->insertReturn(['reversed_at' => now()]), self::CHECK_FAILED, 'posted with reversed_at');

        $this->insertReturn(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by' => $this->admin->id]);
        $this->assertDatabaseHas('customer_returns', ['status' => 'reversed', 'reversed_by' => $this->admin->id]);
    }

    public function test_a_return_line_needs_a_positive_quantity_and_conversion_factor(): void
    {
        $returnId = $this->insertReturn();

        $this->assertRejected(fn () => $this->insertItem($returnId, ['quantity' => 0, 'base_quantity' => 0]), self::CHECK_FAILED, 'quantity 0');
        $this->assertRejected(fn () => $this->insertItem($returnId, ['conversion_factor' => 0, 'base_quantity' => 0]), self::CHECK_FAILED, 'conversion factor 0');
        $this->assertSame(0, DB::table('customer_return_items')->count());
    }

    public function test_base_quantity_must_equal_quantity_times_conversion_factor(): void
    {
        $returnId = $this->insertReturn();

        $this->assertRejected(
            fn () => $this->insertItem($returnId, ['quantity' => 2, 'conversion_factor' => 12, 'base_quantity' => 2]),
            self::CHECK_FAILED, '2 boxes of 12 stored as 2 pieces'
        );

        $this->insertItem($returnId, ['quantity' => 2, 'conversion_factor' => 12, 'base_quantity' => 24]);
        $this->assertDatabaseHas('customer_return_items', ['customer_return_id' => $returnId, 'base_quantity' => 24]);
    }

    public function test_line_value_and_unit_cost_cannot_be_negative(): void
    {
        $returnId = $this->insertReturn();

        $this->assertRejected(fn () => $this->insertItem($returnId, ['line_value' => -1]), self::CHECK_FAILED, 'negative line value');
        $this->assertRejected(fn () => $this->insertItem($returnId, ['unit_cost' => -0.0001]), self::CHECK_FAILED, 'negative unit cost');
        $this->assertSame(0, DB::table('customer_return_items')->count());
    }

    public function test_an_order_or_order_line_with_a_return_cannot_be_hard_deleted(): void
    {
        $returnId = $this->insertReturn();
        $this->insertItem($returnId);

        $this->assertRejected(fn () => DB::table('order_items')->where('id', $this->item->id)->delete(), self::ROW_IS_REFERENCED, 'deleting a returned order line');
        $this->assertRejected(fn () => DB::table('orders')->where('id', $this->order->id)->delete(), self::ROW_IS_REFERENCED, 'deleting an order with a return');
        $this->assertDatabaseHas('order_items', ['id' => $this->item->id]);
    }

    public function test_a_return_with_lines_or_offsets_cannot_be_deleted(): void
    {
        $withLine = $this->insertReturn();
        $this->insertItem($withLine);
        $this->assertRejected(fn () => DB::table('customer_returns')->where('id', $withLine)->delete(), self::ROW_IS_REFERENCED, 'deleting a return with lines');

        $withOffset = $this->insertReturn(['return_number' => 'R2026-002']);
        $this->insertOffset($withOffset);
        $this->assertRejected(fn () => DB::table('customer_returns')->where('id', $withOffset)->delete(), self::ROW_IS_REFERENCED, 'deleting a return with an offset payment');
    }

    public function test_a_return_offset_payment_must_name_its_return(): void
    {
        $this->assertRejected(fn () => $this->insertOffset(null), self::CHECK_FAILED, 'a return_offset payment without customer_return_id');

        $returnId = $this->insertReturn();
        $this->insertOffset($returnId);
        $this->assertDatabaseHas('payments', ['method' => 'return_offset', 'customer_return_id' => $returnId]);
    }

    public function test_only_a_return_offset_payment_can_point_at_a_return(): void
    {
        $returnId = $this->insertReturn();

        $this->assertRejected(
            fn () => $this->insertOffset($returnId, ['method' => 'cash', 'counts_as_cash' => true]),
            self::CHECK_FAILED, 'a cash payment pointing at a return'
        );
        $this->assertSame(0, DB::table('payments')->where('customer_return_id', $returnId)->count());
    }

    public function test_ordinary_payments_are_still_accepted(): void
    {
        $this->insertOffset(null, ['method' => 'cash', 'counts_as_cash' => true, 'amount' => 25]);
        $this->insertOffset(null, ['method' => 'credit', 'is_auto_reversible' => true, 'amount' => 5]);

        $this->assertSame(2, DB::table('payments')->whereNull('customer_return_id')->count());
    }

    public function test_the_models_link_a_return_to_its_order_lines_and_offsets(): void
    {
        $returnId = $this->insertReturn();
        $this->insertItem($returnId);
        $this->insertOffset($returnId);
        $this->actingAs($this->admin);

        $return = CustomerReturn::with(['items.orderItem', 'order', 'payments', 'customer', 'creator'])->findOrFail($returnId);

        $this->assertTrue($return->order->is($this->order));
        $this->assertTrue($return->customer->is($this->customer));
        $this->assertTrue($return->creator->is($this->admin));
        $this->assertTrue($return->items->sole()->orderItem->is($this->item));
        $this->assertInstanceOf(CustomerReturnItem::class, $return->items->sole());
        $this->assertSame(40.0, (float) $return->payments->sole()->amount);
        $this->assertTrue(Payment::where('customer_return_id', $returnId)->sole()->customerReturn->is($return));
        $this->assertTrue($this->order->customerReturns()->sole()->is($return));
        $this->assertSame('100.00', $return->total_value);
        $this->assertSame('20.0000', $return->items->sole()->unit_cost);
    }

    public function test_the_factories_build_a_valid_return_from_an_order_line(): void
    {
        $this->actingAs($this->admin);
        $this->item->update(['conversion_factor' => 12, 'unit_type' => 'secondary']);

        $return = CustomerReturn::factory()->create(['order_id' => $this->order->id]);
        $line   = CustomerReturnItem::factory()->create([
            'customer_return_id' => $return->id, 'order_item_id' => $this->item->id, 'quantity' => 2,
        ]);

        $this->assertSame([$this->tenant->id, $this->store->id, $this->customer->id], [$return->tenant_id, $return->store_id, $return->customer_id]);
        $this->assertSame(CustomerReturn::STATUS_POSTED, $return->fresh()->status);
        $this->assertSame([$this->product->id, $this->shelf->id, 12, 24], [$line->product_id, $line->warehouse_id, $line->conversion_factor, $line->base_quantity]);
    }

    public function test_a_return_number_cannot_be_changed_once_saved(): void
    {
        $returnId = $this->insertReturn();
        $this->actingAs($this->admin);
        $return = CustomerReturn::findOrFail($returnId);

        $this->expectException(\LogicException::class);
        $return->update(['return_number' => 'R2026-999']);
    }

    public function test_another_tenants_returns_are_invisible(): void
    {
        $returnId = $this->insertReturn();

        $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'store_id' => null, 'role' => 'tenant_admin']);
        $this->actingAs($outsider);

        $this->assertNull(CustomerReturn::find($returnId));
        $this->assertSame(0, CustomerReturnItem::count());
    }
}
