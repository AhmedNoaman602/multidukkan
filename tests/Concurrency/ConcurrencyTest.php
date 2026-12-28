<?php

namespace Tests\Concurrency;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Two real MySQL connections: this test's own, and a child PHP process.
 * RefreshDatabase can't be used here: it wraps the test in one transaction
 * that the child's connection would never see.
 */
class ConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected Tenant $tenant;
    protected Store $store;
    protected Customer $customer;
    protected User $user;
    protected Warehouse $shelf;
    protected Product $productA;
    protected Product $productB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->user     = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => null,
            'role'      => 'tenant_admin',
        ]);
        $this->shelf = Warehouse::factory()->shelf()->create([
            'tenant_id' => $this->tenant->id,
            'store_id'  => $this->store->id,
        ]);

        // Two products, so the two sales never wait on the same inventory row.
        $this->productA = $this->stockedProduct();
        $this->productB = $this->stockedProduct();
    }

    protected function tearDown(): void
    {
        // Leave the database empty for the RefreshDatabase tests that run after this class.
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    private function stockedProduct(): Product
    {
        $product = Product::factory()->create(['tenant_id' => $this->tenant->id, 'price' => 60]);

        Inventory::factory()->create([
            'tenant_id'    => $this->tenant->id,
            'warehouse_id' => $this->shelf->id,
            'product_id'   => $product->id,
            'quantity'     => 100,
        ]);

        return $product;
    }

    private function saleData(Product $product): array
    {
        return [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => now()->toDateString(),
            'items'       => [['product_id' => $product->id, 'quantity' => 1]],
        ];
    }

    /** Starts the child, waits until its first step ran inside its open transaction. */
    private function startChild(array $steps, int $pauseSeconds = 0, int $holdSeconds = 0): Process
    {
        $readyFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'concurrency-ready-'.uniqid();

        $job = base64_encode(json_encode([
            'user_id'       => $this->user->id,
            'steps'         => $steps,
            'pause_seconds' => $pauseSeconds,
            'hold_seconds'  => $holdSeconds,
            'ready_file'    => $readyFile,
        ]));

        $process = new Process(
            [PHP_BINARY, base_path('tests/Concurrency/child.php'), $job],
            base_path(),
            [
                'APP_ENV'       => 'testing',
                'DB_CONNECTION' => config('database.default'),
                'DB_DATABASE'   => DB::connection()->getDatabaseName(),
            ],
            null,
            60,
        );
        $process->start();

        $deadline = microtime(true) + 30;
        while (!file_exists($readyFile) && $process->isRunning() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        @unlink($readyFile);

        $this->assertTrue($process->isRunning(), sprintf(
            "Child stopped before holding its transaction (exit %s).\nstdout: %s\nstderr: %s",
            var_export($process->getExitCode(), true), $process->getOutput(), $process->getErrorOutput()
        ));

        return $process;
    }

    private function finish(Process $child): void
    {
        $child->wait();
        $this->assertTrue($child->isSuccessful(), 'Child failed: '.$child->getErrorOutput());
    }

    /**
     * C5. Customer has 50 credit. Two sales of 60 at the same moment: the child's sale
     * has consumed the credit but not committed when this connection's sale runs.
     * Correct result: credit consumed once (50), balance 120 - 50 = 70.
     */
    public function test_two_simultaneous_sales_spend_the_credit_only_once(): void
    {
        $this->actingAs($this->user)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id,
            'amount'      => 50,
            'method'      => 'cash',
        ])->assertStatus(201);

        $child = $this->startChild([['op' => 'sale', 'data' => $this->saleData($this->productA)]], holdSeconds: 3);

        $this->actingAs($this->user)
            ->postJson('/api/orders', $this->saleData($this->productB))
            ->assertStatus(201);

        $this->finish($child);

        $consumed = DB::table('ledger_entries')
            ->where('customer_id', $this->customer->id)
            ->where('type', 'CREDIT_CONSUMED')
            ->sum('amount');

        $this->assertEquals(50, $consumed, 'Credit was spent more than once.');
        $this->assertSame(1, DB::table('payments')->where('method', 'credit')->count());
        $this->assertEquals(70, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    private function unpaidOrder(float $total, $createdAt): Order
    {
        $order = Order::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'total'       => $total,
            'created_at'  => $createdAt,
        ]);

        app(LedgerService::class)->chargeOrder([
            'tenant_id'      => $order->tenant_id,
            'customer_id'    => $order->customer_id,
            'store_id'       => $order->store_id,
            'order_id'       => $order->id,
            'amount'         => $total,
            'invoice_number' => $order->invoice_number,
            'user_id'        => $this->user->id,
        ]);

        return $order;
    }

    private function directPayment(Order $order, float $amount): array
    {
        return ['op' => 'direct_payment', 'data' => [
            'order_id'    => $order->id,
            'customer_id' => $this->customer->id,
            'amount'      => $amount,
            'method'      => 'cash',
        ]];
    }

    /**
     * Two unpaid invoices: A (older) and B (newer), 100 each.
     * The child locks B, then reaches for A — the lock order of a direct payment on B
     * whose excess spills over to the older A. Meanwhile an auto-payment locks oldest
     * first: A, then B. Each holds what the other wants.
     * Correct result: both succeed (one waits for the other), nothing surfaces to the client.
     */
    public function test_direct_and_auto_payment_for_one_customer_do_not_deadlock(): void
    {
        $orderA = $this->unpaidOrder(100, now()->subDay());
        $orderB = $this->unpaidOrder(100, now());

        $child = $this->startChild(
            [$this->directPayment($orderB, 50), $this->directPayment($orderA, 50)],
            pauseSeconds: 2,
        );

        $auto = $this->actingAs($this->user)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id,
            'amount'      => 200,
            'method'      => 'cash',
        ]);

        $child->wait();

        $this->assertTrue($child->isSuccessful(), 'Direct payments failed: '.$child->getErrorOutput());
        $auto->assertStatus(201);

        // 50 + 50 direct, then auto-payment pays the 50 left on each and keeps 100 as credit.
        $this->assertEquals(200, DB::table('payments')->sum('amount'));
        $this->assertEquals(100, DB::table('ledger_entries')->where('type', 'CREDIT_APPLY')->sum('amount'));
        $this->assertEquals(-100, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /**
     * Two cash sheets share two customers, typed in opposite order. The child's sheet
     * has run and holds both customers' locks when this one arrives.
     * Correct result: this sheet waits (customers are locked in id order), then both save.
     */
    public function test_two_cash_sheets_sharing_customers_both_save(): void
    {
        $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->unpaidOrder(100, now()->subDay());

        $line = fn (Customer $customer, float $amount) => ['customer_id' => $customer->id, 'amount' => $amount, 'method' => 'cash'];

        $child = $this->startChild(
            [['op' => 'cash_sheet', 'data' => ['lines' => [$line($other, 30), $line($this->customer, 60)]]]],
            holdSeconds: 2,
        );

        $this->actingAs($this->user)->postJson('/api/cash-sheets', [
            'lines' => [$line($this->customer, 60), $line($other, 20)],
        ])->assertStatus(201);

        $this->finish($child);

        $this->assertSame(2, DB::table('cash_sheets')->count());
        $this->assertSame(4, DB::table('cash_sheet_lines')->count());
        // 100 owed: the child's 60 pays first, this sheet's 60 pays the last 40 and keeps 20.
        $this->assertEquals(-20, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
        $this->assertEquals(-50, app(LedgerService::class)->getBalance($this->tenant->id, $other->id));
    }

    /**
     * Two cancels of one unpaid order at the same moment (a double click). The child's
     * cancel has run but not committed when this one arrives; both passed the
     * controller's "already cancelled?" check before either transaction began.
     * Correct result: stock and charge are reversed once; the second cancel is refused.
     */
    public function test_two_simultaneous_cancels_reverse_the_order_only_once(): void
    {
        $orderId = $this->actingAs($this->user)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'order_date'  => now()->toDateString(),
            'items'       => [['product_id' => $this->productA->id, 'quantity' => 5]],
        ])->assertStatus(201)->json('id');

        $child = $this->startChild([['op' => 'cancel', 'data' => ['order_id' => $orderId]]], holdSeconds: 3);

        $second = $this->actingAs($this->user)->deleteJson("/api/orders/{$orderId}");

        $this->finish($child);

        $stock = DB::table('inventory')->where('product_id', $this->productA->id)->value('quantity');
        $this->assertEquals(100, $stock, 'Stock must be restored once: 100 - 5 + 5.');
        $this->assertSame(1, DB::table('ledger_entries')->where('type', 'REVERSAL')->count());
        $this->assertEquals(0, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));

        $second->assertStatus(422)->assertJsonPath('message', __('messages.order_already_cancelled'));
    }

    /**
     * Two purchases of 10 into the shelf (stock 100 → 120). A double click cancels the second
     * one: the child cancels it and holds its transaction while the same cancel arrives here.
     * The stock check can't stop the second cancel — 10 pieces of the first purchase are still
     * there. Correct result: 10 pieces leave once (110), the supplier charge is reversed once,
     * the second cancel is refused.
     */
    public function test_two_simultaneous_purchase_cancels_reverse_it_only_once(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $purchase = fn () => $this->actingAs($this->user)->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'items'       => [[
                'product_id'   => $this->productA->id,
                'warehouse_id' => $this->shelf->id,
                'quantity'     => 10,
                'unit_price'   => 30,
            ]],
        ])->assertStatus(201)->json('data.id');

        $purchase();
        $secondId = $purchase();

        $child = $this->startChild([['op' => 'purchase_cancel', 'data' => ['purchase_order_id' => $secondId]]], holdSeconds: 3);

        $second = $this->actingAs($this->user)->deleteJson("/api/purchase-orders/{$secondId}");

        $this->finish($child);

        $stock = DB::table('inventory')->where('product_id', $this->productA->id)->value('quantity');
        $reversals = DB::table('ledger_entries')->where('type', 'PURCHASE_REVERSAL')->where('reference_id', $secondId)->count();

        $this->assertEquals(110, $stock, "Stock is {$stock}: the cancelled purchase's 10 pieces must leave once (second cancel answered {$second->status()}).");
        $this->assertSame(1, $reversals, 'The supplier charge was reversed '.$reversals.' times.');
        $this->assertEquals(300, app(LedgerService::class)->getSupplierBalance($this->tenant->id, $supplier->id), 'Only the first purchase is still owed.');

        $second->assertStatus(422)->assertJsonPath('message', __('messages.purchase_order_already_cancelled'));
    }

    private function purchaseOf(Supplier $supplier, int $quantity, float $unitPrice): int
    {
        return $this->actingAs($this->user)->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'items'       => [[
                'product_id'   => $this->productA->id,
                'warehouse_id' => $this->shelf->id,
                'quantity'     => $quantity,
                'unit_price'   => $unitPrice,
            ]],
        ])->assertStatus(201)->json('data.id');
    }

    /**
     * A purchase of 100, nothing paid. A double click on "pay 100 against this purchase":
     * the child pays and holds its transaction while the same payment arrives here.
     * Overpaying a supplier is kept as credit (like customers), so the second click is not
     * refused — but the purchase must never be paid twice: 100 on it, 100 kept as credit.
     */
    public function test_two_simultaneous_payments_of_one_purchase_cannot_overpay_it(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $poId     = $this->purchaseOf($supplier, 10, 10);
        $payment  = ['supplier_id' => $supplier->id, 'purchase_order_id' => $poId, 'amount' => 100, 'method' => 'cash'];

        $child  = $this->startChild([['op' => 'supplier_payment', 'data' => $payment]], holdSeconds: 3);
        $second = $this->actingAs($this->user)->postJson('/api/supplier-payments', $payment);
        $this->finish($child);

        $paid   = (float) DB::table('supplier_payments')->where('purchase_order_id', $poId)->sum('amount');
        $credit = (float) DB::table('supplier_payments')->where('supplier_id', $supplier->id)->whereNull('purchase_order_id')->sum('amount');

        $this->assertEquals(100, $paid, "A purchase of 100 has {$paid} paid against it (second payment answered {$second->status()}).");
        $second->assertStatus(422);
        $this->assertEquals(0, $credit);
        $this->assertEquals(0, app(LedgerService::class)->getSupplierBalance($this->tenant->id, $supplier->id));
    }

    /**
     * Two purchases of 100 and 50 (owed 150). Two "pay the supplier 150" requests at once
     * (no purchase chosen, oldest first). The purchases are paid once; the second 150 finds
     * nothing owed and is kept as credit.
     */
    public function test_two_simultaneous_supplier_payments_without_a_purchase_cannot_overpay(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchaseOf($supplier, 10, 10);
        $this->purchaseOf($supplier, 5, 10);
        $payment = ['supplier_id' => $supplier->id, 'amount' => 150, 'method' => 'cash'];

        $child  = $this->startChild([['op' => 'supplier_payment', 'data' => $payment]], holdSeconds: 3);
        $second = $this->actingAs($this->user)->postJson('/api/supplier-payments', $payment);
        $this->finish($child);

        $onPurchases = (float) DB::table('supplier_payments')->where('supplier_id', $supplier->id)->whereNotNull('purchase_order_id')->sum('amount');
        $credit      = (float) DB::table('supplier_payments')->where('supplier_id', $supplier->id)->whereNull('purchase_order_id')->sum('amount');

        $this->assertEquals(150, $onPurchases, "The purchases were owed 150 and {$onPurchases} was paid on them (second payment answered {$second->status()}).");
        $second->assertStatus(201);
        $this->assertEquals(150, $credit);
        $this->assertEquals(-150, app(LedgerService::class)->getSupplierBalance($this->tenant->id, $supplier->id));
    }

    /**
     * A purchase of 5. Two "return 3 to the supplier" at once: the child returns 3 and holds its
     * transaction while the same return arrives here. Only 2 are left, so the second must be
     * refused: one return, stock down by 3 once.
     */
    public function test_two_simultaneous_supplier_returns_cannot_over_return_a_line(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $poId     = $this->purchaseOf($supplier, 5, 10);
        $lineId   = DB::table('purchase_order_items')->where('purchase_order_id', $poId)->value('id');
        $stock    = (int) Inventory::where('warehouse_id', $this->shelf->id)->where('product_id', $this->productA->id)->value('quantity');
        $return   = ['purchase_order_id' => $poId, 'items' => [['purchase_order_item_id' => $lineId, 'quantity' => 3]]];

        $child  = $this->startChild([['op' => 'supplier_return', 'data' => $return]], holdSeconds: 3);
        $second = $this->actingAs($this->user)->postJson("/api/purchase-orders/{$poId}/returns", ['items' => $return['items']]);
        $this->finish($child);

        $returned = (int) DB::table('supplier_return_items')->where('purchase_order_item_id', $lineId)->sum('quantity');

        $this->assertSame(3, $returned, "5 were bought and {$returned} were returned (second return answered {$second->status()}).");
        $second->assertStatus(422);
        $this->assertSame($stock - 3, (int) Inventory::where('warehouse_id', $this->shelf->id)->where('product_id', $this->productA->id)->value('quantity'));
    }

    /**
     * 300 of credit with a supplier. Two "the supplier paid back 300" at once: the child
     * records it and holds its transaction. Correct result: one refund, the second refused,
     * the balance 0, never +300.
     */
    public function test_two_simultaneous_supplier_refunds_cannot_exceed_the_credit(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->actingAs($this->user)->postJson('/api/supplier-payments', [
            'supplier_id' => $supplier->id, 'amount' => 300, 'method' => 'cash',
        ])->assertStatus(201);
        $refund = ['supplier_id' => $supplier->id, 'amount' => 300, 'method' => 'cash'];

        $child  = $this->startChild([['op' => 'supplier_refund', 'data' => $refund]], holdSeconds: 3);
        $second = $this->actingAs($this->user)->postJson("/api/suppliers/{$supplier->id}/refunds", $refund);
        $this->finish($child);

        $refunds = DB::table('supplier_refunds')->where('supplier_id', $supplier->id)->count();

        $this->assertSame(1, $refunds, "300 of credit was paid back {$refunds} times (second refund answered {$second->status()}).");
        $second->assertStatus(422);
        $this->assertEquals(0, app(LedgerService::class)->getSupplierBalance($this->tenant->id, $supplier->id));
    }

    /**
     * A refund of 200. Two "reverse this refund" at once: the child reverses and holds its
     * transaction. Correct result: one reversal entry, the second refused, credit back once.
     */
    public function test_two_simultaneous_reversals_of_one_supplier_refund_reverse_it_once(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->actingAs($this->user)->postJson('/api/supplier-payments', [
            'supplier_id' => $supplier->id, 'amount' => 300, 'method' => 'cash',
        ])->assertStatus(201);
        $refundId = $this->actingAs($this->user)->postJson("/api/suppliers/{$supplier->id}/refunds", [
            'amount' => 200, 'method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $child  = $this->startChild([['op' => 'supplier_refund_reverse', 'data' => ['refund_id' => $refundId, 'reason' => 'typo']]], holdSeconds: 3);
        $second = $this->actingAs($this->user)->postJson("/api/supplier-refunds/{$refundId}/reverse", ['reason' => 'typo']);
        $this->finish($child);

        $reversals = DB::table('ledger_entries')->where('type', 'SUPPLIER_REFUND_REVERSAL')->where('reference_id', $refundId)->count();

        $this->assertSame(1, $reversals, "The refund was reversed {$reversals} times (second reversal answered {$second->status()}).");
        $second->assertStatus(422);
        $this->assertEquals(-300, app(LedgerService::class)->getSupplierBalance($this->tenant->id, $supplier->id));
    }

    private function paidSale(Product $product, int $quantity = 1): int
    {
        return $this->actingAs($this->user)->postJson('/api/orders', array_merge($this->saleData($product), [
            'items'           => [['product_id' => $product->id, 'quantity' => $quantity]],
            'pay_immediately' => true,
            'payment_method'  => 'cash',
        ]))->assertStatus(201)->json('id');
    }

    /**
     * Invoice paid 60 in cash. The child cancels it as customer credit and holds; the cash
     * payment row still shows 60 unrefunded. A refund of that payment passes validation (the
     * invoice isn't cancelled yet) and then waits on the customer lock.
     * Correct result: the refund is refused once the cancel commits; the 60 is paid back once (as credit).
     */
    public function test_a_refund_waiting_on_a_cancel_to_credit_is_refused(): void
    {
        $orderId   = $this->paidSale($this->productA);
        $paymentId = DB::table('payments')->where('order_id', $orderId)->value('id');

        $child = $this->startChild([['op' => 'cancel', 'data' => ['order_id' => $orderId, 'settlement' => 'credit']]], holdSeconds: 3);

        $refund = $this->actingAs($this->user)->postJson("/api/customers/{$this->customer->id}/refund", [
            'payment_id_target' => $paymentId,
            'amount'            => 60,
            'method'            => 'cash',
        ]);

        $this->finish($child);

        $refund->assertStatus(422)->assertJsonPath('errors.payment_id_target.0', __('messages.refund_order_cancelled'));
        $this->assertEquals(0, DB::table('payments')->where('id', $paymentId)->value('refunded_amount'));
        $this->assertSame(0, DB::table('ledger_entries')->where('type', 'REFUND')->count());
        $this->assertEquals(-60, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /**
     * Invoice paid 60 in cash. The child refunds 20 and holds; the cancel (cash) waits.
     * Correct result: the cancel refunds only the 40 left — 60 paid back in total, never 80.
     */
    public function test_a_cancel_waiting_on_a_refund_pays_back_only_the_rest(): void
    {
        $orderId = $this->paidSale($this->productA);

        $child = $this->startChild([['op' => 'refund', 'data' => [
            'customer_id' => $this->customer->id,
            'store_id'    => $this->store->id,
            'amount'      => 20,
            'method'      => 'cash',
            'order_id'    => $orderId,
        ]]], holdSeconds: 3);

        $cancel = $this->actingAs($this->user)->postJson("/api/orders/{$orderId}/cancel", ['settlement' => 'cash']);

        $this->finish($child);

        $cancel->assertOk();
        $this->assertEquals(60, DB::table('ledger_entries')->where('type', 'REFUND')->sum('amount'));
        $this->assertEquals(60, DB::table('payments')->where('order_id', $orderId)->value('refunded_amount'));
        $this->assertEquals(0, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /**
     * Invoice paid entirely by store credit. Two cash cancels at once.
     * Correct result: the credit is restored and paid out once; the second cancel is refused.
     */
    public function test_two_cash_cancels_pay_the_store_credit_out_once(): void
    {
        $this->actingAs($this->user)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id, 'amount' => 60, 'method' => 'cash',
        ])->assertStatus(201);
        $orderId = $this->actingAs($this->user)->postJson('/api/orders', $this->saleData($this->productA))
            ->assertStatus(201)->json('id');

        $child = $this->startChild([['op' => 'cancel', 'data' => ['order_id' => $orderId, 'settlement' => 'cash']]], holdSeconds: 3);

        $second = $this->actingAs($this->user)->postJson("/api/orders/{$orderId}/cancel", ['settlement' => 'cash']);

        $this->finish($child);

        $second->assertStatus(422)->assertJsonPath('message', __('messages.order_already_cancelled'));
        $this->assertSame(1, DB::table('ledger_entries')->where('type', 'CREDIT_PAYOUT')->count());
        $this->assertEquals(60, DB::table('ledger_entries')->where('type', 'CREDIT_PAYOUT')->sum('amount'));
        $this->assertEquals(0, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /**
     * Store credit 60 paid invoice A; invoice B (60) is owed. The child pays B in cash and
     * holds the customer lock. A cash cancel of A must wait and then read the balance after
     * that payment — reading it before would see B's debt and wrongly refuse the payout.
     * Correct result: the cancel waits, then pays the 60 credit out.
     */
    public function test_a_cash_cancel_reads_the_credit_after_a_payment_it_waited_for(): void
    {
        $this->actingAs($this->user)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id, 'amount' => 60, 'method' => 'cash',
        ])->assertStatus(201);
        $orderA = $this->actingAs($this->user)->postJson('/api/orders', $this->saleData($this->productA))
            ->assertStatus(201)->json('id');
        $orderB = Order::findOrFail($this->actingAs($this->user)->postJson('/api/orders', $this->saleData($this->productB))
            ->assertStatus(201)->json('id'));

        $child = $this->startChild([$this->directPayment($orderB, 60)], holdSeconds: 3);

        $cancel = $this->actingAs($this->user)->postJson("/api/orders/{$orderA}/cancel", ['settlement' => 'cash']);

        $this->finish($child);

        $cancel->assertOk();
        $this->assertEquals(60, DB::table('ledger_entries')->where('type', 'CREDIT_PAYOUT')->sum('amount'));
        $this->assertEquals(0, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /**
     * D24. The customer has 60 credit, and invoice X (60) paid in cash. The child refunds X's payment
     * and holds the customer lock: once it commits, the customer has no credit left (balance 0,
     * X owed again). A sale started meanwhile must read the credit after the refund, so it spends none.
     * Without the customer lock as its first read, the sale reads a snapshot from before the refund
     * and spends 60 credit that no longer exists.
     */
    public function test_a_sale_never_spends_credit_a_refund_already_took_away(): void
    {
        $orderX = $this->actingAs($this->user)->postJson('/api/orders', $this->saleData($this->productA))
            ->assertStatus(201)->json('id');
        $paymentId = $this->actingAs($this->user)->postJson('/api/payments', [
            'order_id' => $orderX, 'customer_id' => $this->customer->id, 'amount' => 60, 'method' => 'cash',
        ])->assertStatus(201)->json('payment.id');
        $this->actingAs($this->user)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id, 'amount' => 60, 'method' => 'cash',
        ])->assertStatus(201);

        $child = $this->startChild([['op' => 'refund', 'data' => [
            'customer_id' => $this->customer->id, 'store_id' => $this->store->id,
            'amount' => 60, 'method' => 'cash', 'payment_id_target' => $paymentId,
        ]]], holdSeconds: 3);

        $saleId = $this->actingAs($this->user)->postJson('/api/orders', $this->saleData($this->productB))
            ->assertStatus(201)->json('id');

        $this->finish($child);

        $this->assertSame(0, DB::table('payments')->where('order_id', $saleId)->where('method', 'credit')->count(),
            'The sale spent credit that the refund had already taken away.');
        $this->assertEquals(60, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /**
     * Walk-in sales take no customer lock (they never read or spend credit); their stock is protected
     * by the stock-row locks. Two walk-in sales of the same product at the same moment both succeed,
     * stock drops by exactly 2 and the walk-in account stays at 0.
     */
    public function test_two_walk_in_sales_of_the_same_product_keep_stock_right(): void
    {
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
        $walkInSale = [
            'store_id' => $this->store->id, 'customer_id' => $walkIn->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->productA->id, 'quantity' => 1]],
            'pay_immediately' => true, 'payment_method' => 'cash',
        ];

        $child = $this->startChild([['op' => 'sale', 'data' => $walkInSale]], holdSeconds: 3);

        $this->actingAs($this->user)->postJson('/api/orders', $walkInSale)->assertStatus(201);

        $this->finish($child);

        $this->assertSame(98, (int) DB::table('inventory')->where('product_id', $this->productA->id)->value('quantity'));
        $this->assertSame(2, DB::table('orders')->where('customer_id', $walkIn->id)->count());
        $this->assertEquals(0, app(LedgerService::class)->getBalance($this->tenant->id, $walkIn->id));
    }

    /**
     * Lock order customer → invoice → payments → stock → products for the cancel, and customer
     * first for the sale: a cash cancel and a sale of the same product for the same customer
     * queue instead of deadlocking, and stock and balance end up right.
     */
    public function test_a_sale_and_a_cash_cancel_of_the_same_product_do_not_deadlock(): void
    {
        $orderId = $this->actingAs($this->user)->postJson('/api/orders', $this->saleData($this->productA))
            ->assertStatus(201)->json('id');
        $this->actingAs($this->user)->postJson('/api/payments', [
            'order_id' => $orderId, 'customer_id' => $this->customer->id, 'amount' => 60, 'method' => 'cash',
        ])->assertStatus(201);

        $child = $this->startChild([['op' => 'cancel', 'data' => ['order_id' => $orderId, 'settlement' => 'cash']]], holdSeconds: 3);

        $this->actingAs($this->user)->postJson('/api/orders', $this->saleData($this->productA))->assertStatus(201);

        $this->finish($child);

        $this->assertSame(99, (int) DB::table('inventory')->where('product_id', $this->productA->id)->value('quantity'));
        $this->assertEquals(60, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    // ─── Customer returns (3.5) ─────────────────────────────────────────────

    private function saleOf(Product $product, int $quantity, ?Customer $customer = null, bool $paid = false): int
    {
        return $this->actingAs($this->user)->postJson('/api/orders', [
            'store_id'    => $this->store->id,
            'customer_id' => ($customer ?? $this->customer)->id,
            'order_date'  => now()->toDateString(),
            'items'       => [['product_id' => $product->id, 'quantity' => $quantity]],
        ] + ($paid ? ['pay_immediately' => true, 'payment_method' => 'cash'] : []))->assertStatus(201)->json('id');
    }

    private function lineOf(int $orderId): object
    {
        return DB::table('order_items')->where('order_id', $orderId)->first();
    }

    private function returnStep(int $orderId, int $lineId, int $quantity, ?string $settlement = 'credit'): array
    {
        return ['op' => 'return', 'data' => [
            'order_id'   => $orderId,
            'items'      => [['order_item_id' => $lineId, 'quantity' => $quantity]],
            'settlement' => $settlement,
        ]];
    }

    private function giveBack(int $orderId, int $lineId, int $quantity, ?string $settlement = 'credit')
    {
        return $this->actingAs($this->user)->postJson("/api/orders/{$orderId}/returns", [
            'items'      => [['order_item_id' => $lineId, 'quantity' => $quantity]],
            'settlement' => $settlement,
        ]);
    }

    /** Runs the competing request and proves it queued behind the child's 3-second hold. */
    private function queued(callable $request)
    {
        $started = microtime(true);
        $result  = $request();

        $this->assertGreaterThanOrEqual(2.5, microtime(true) - $started, 'The request did not wait for the child, so the two never overlapped.');

        return $result;
    }

    private function stockOf(Product $product): int
    {
        return (int) DB::table('inventory')->where('product_id', $product->id)->value('quantity');
    }

    /**
     * 3 sold. The child returns 2 and holds; a second return of 2 arrives meanwhile. It must count
     * the child's 2 once it gets the locks, so only 1 is left and it is refused.
     */
    public function test_two_returns_of_one_line_never_take_back_more_than_was_sold(): void
    {
        $orderId = $this->saleOf($this->productA, 3);
        $line    = $this->lineOf($orderId);

        $child  = $this->startChild([$this->returnStep($orderId, $line->id, 2)], holdSeconds: 3);
        $second = $this->queued(fn () => $this->giveBack($orderId, $line->id, 2));
        $this->finish($child);

        $second->assertStatus(422)->assertJsonPath('errors.items.0', __('messages.return_quantity_exceeds', [
            'available' => 1, 'product' => $line->product_name,
        ]));
        $this->assertSame(1, DB::table('customer_returns')->count());
        $this->assertEquals(2, DB::table('customer_return_items')->sum('quantity'));
        $this->assertSame(99, $this->stockOf($this->productA), 'Stock must come back once: 100 - 3 + 2.');
    }

    /**
     * Invoice of 120, unpaid. The child pays it in full and holds; a return of one item (60) arrives.
     * It must see the payment: nothing is left to offset, so the whole 60 becomes credit and the
     * invoice is never paid twice.
     */
    public function test_a_return_waiting_on_a_payment_does_not_offset_an_invoice_that_is_now_paid(): void
    {
        $orderId = $this->saleOf($this->productA, 2);
        $line    = $this->lineOf($orderId);

        $child  = $this->startChild([$this->directPayment(Order::findOrFail($orderId), 120)], holdSeconds: 3);
        $return = $this->queued(fn () => $this->giveBack($orderId, $line->id, 1));
        $this->finish($child);

        $return->assertStatus(201)
            ->assertJsonPath('data.offset_amount', '0.00')
            ->assertJsonPath('data.credit_amount', '60.00');
        $this->assertSame(0, DB::table('payments')->where('method', 'return_offset')->count());
        $this->assertEquals(120, DB::table('payments')->where('order_id', $orderId)->sum('amount'));
        $this->assertEquals(-60, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /** The child cancels the invoice and holds; a return on it must be refused once the cancel commits. */
    public function test_a_return_waiting_on_a_cancel_is_refused(): void
    {
        $orderId = $this->saleOf($this->productA, 2);
        $line    = $this->lineOf($orderId);

        $child  = $this->startChild([['op' => 'cancel', 'data' => ['order_id' => $orderId]]], holdSeconds: 3);
        $return = $this->queued(fn () => $this->giveBack($orderId, $line->id, 1));
        $this->finish($child);

        $return->assertStatus(422)->assertJsonPath('errors.order.0', __('messages.return_order_cancelled'));
        $this->assertSame(0, DB::table('customer_returns')->count());
        $this->assertSame(100, $this->stockOf($this->productA), 'Stock must come back once, by the cancel.');
        $this->assertEquals(0, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /** The child takes a return and holds; a cancel of the same invoice must then see it and be refused. */
    public function test_a_cancel_waiting_on_a_return_is_refused(): void
    {
        $orderId = $this->saleOf($this->productA, 2);
        $line    = $this->lineOf($orderId);

        $child  = $this->startChild([$this->returnStep($orderId, $line->id, 1)], holdSeconds: 3);
        $cancel = $this->queued(fn () => $this->actingAs($this->user)->postJson("/api/orders/{$orderId}/cancel"));
        $this->finish($child);

        $cancel->assertStatus(422)->assertJsonPath('errors.order.0', __('messages.order_has_returns_locked'));
        $this->assertNotSoftDeleted('orders', ['id' => $orderId]);
        $this->assertSame(99, $this->stockOf($this->productA), 'Only the returned item comes back: 100 - 2 + 1.');
        $this->assertEquals(60, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /**
     * A walk-in return locks the walk-in account; walk-in sales don't take that lock but insert an
     * order for it and lock the same stock row. Both succeed, the stock is exact, the account stays at 0.
     */
    public function test_a_walk_in_sale_during_a_walk_in_return_of_the_same_product_keeps_stock_right(): void
    {
        $walkIn  = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
        $orderId = $this->saleOf($this->productA, 2, $walkIn, paid: true);
        $line    = $this->lineOf($orderId);

        $child = $this->startChild([$this->returnStep($orderId, $line->id, 1, null)], holdSeconds: 3);
        $this->queued(fn () => $this->saleOf($this->productA, 1, $walkIn, paid: true));
        $this->finish($child);

        $this->assertSame(98, $this->stockOf($this->productA), 'Stock: 100 - 2 + 1 - 1.');
        $this->assertEquals(60, DB::table('ledger_entries')->where('type', 'CREDIT_PAYOUT')->sum('amount'));
        $this->assertEquals(0, app(LedgerService::class)->getBalance($this->tenant->id, $walkIn->id));
    }

    /**
     * A paid invoice; the child returns its item for cash and holds (customer, invoice, stock and
     * product locked). A new sale of the same product for the same customer queues behind it:
     * no deadlock, no credit spent (the return's credit left as cash), stock exact.
     */
    public function test_a_sale_and_a_cash_return_of_the_same_product_do_not_deadlock(): void
    {
        $orderId = $this->saleOf($this->productA, 1, paid: true);
        $line    = $this->lineOf($orderId);

        $child  = $this->startChild([$this->returnStep($orderId, $line->id, 1, 'cash')], holdSeconds: 3);
        $saleId = $this->queued(fn () => $this->saleOf($this->productA, 1));
        $this->finish($child);

        $this->assertSame(0, DB::table('payments')->where('order_id', $saleId)->where('method', 'credit')->count(),
            'The sale spent credit the return paid out in cash.');
        $this->assertEquals(60, DB::table('ledger_entries')->where('type', 'CREDIT_PAYOUT')->sum('amount'));
        $this->assertSame(99, $this->stockOf($this->productA), 'Stock: 100 - 1 + 1 - 1.');
        $this->assertEquals(60, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    // ─── Idempotency-Key on payments ────────────────────────────────────────

    private function payWithKey(string $uri, array $body, string $key)
    {
        return $this->actingAs($this->user)->withHeaders(['Idempotency-Key' => $key])->postJson($uri, $body);
    }

    /**
     * The child pays 200 with key K and holds its transaction; the same request (a retry) arrives
     * here. It must wait on the key's unique index, then replay the child's payment.
     */
    public function test_two_simultaneous_payments_with_one_key_save_one_payment(): void
    {
        $order = $this->unpaidOrder(500, now());
        $key   = (string) \Illuminate\Support\Str::uuid();
        $body  = ['order_id' => $order->id, 'customer_id' => $this->customer->id, 'amount' => 200, 'method' => 'cash'];

        $child = $this->startChild([['op' => 'direct_payment', 'data' => $body + ['idempotency_key' => $key]]], holdSeconds: 3);
        $retry = $this->queued(fn () => $this->payWithKey('/api/payments', $body, $key));
        $this->finish($child);

        $retry->assertStatus(201);
        $this->assertSame(1, DB::table('payments')->where('order_id', $order->id)->count());
        $this->assertSame(DB::table('payments')->where('order_id', $order->id)->value('id'), $retry->json('payment.id'));
        $this->assertSame(1, DB::table('ledger_entries')->where('type', 'PAYMENT')->count());
        $this->assertEquals(300, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    /** The same for a supplier: the retry waits on the key, then gets the child's payment back. */
    public function test_two_simultaneous_supplier_payments_with_one_key_save_one_payment(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchaseOf($supplier, 10, 10);
        $key  = (string) \Illuminate\Support\Str::uuid();
        $body = ['supplier_id' => $supplier->id, 'amount' => 60, 'method' => 'cash'];

        $child = $this->startChild([['op' => 'supplier_payment', 'data' => $body + ['idempotency_key' => $key]]], holdSeconds: 3);
        $retry = $this->queued(fn () => $this->payWithKey('/api/supplier-payments', $body, $key));
        $this->finish($child);

        $retry->assertStatus(201);
        $this->assertSame(1, DB::table('supplier_receipts')->count());
        $this->assertSame(1, DB::table('supplier_payments')->where('supplier_id', $supplier->id)->count());
        $this->assertSame(DB::table('supplier_payments')->where('supplier_id', $supplier->id)->value('id'), $retry->json('payments.0.id'));
        $this->assertEquals(40, app(LedgerService::class)->getSupplierBalance($this->tenant->id, $supplier->id));
    }

    /**
     * Same key, different customer: the two requests share no customer lock, so only the key's
     * unique index can make the second wait. It must wait, then be refused with 409.
     */
    public function test_one_key_used_for_two_customers_at_once_is_refused_without_the_customer_lock(): void
    {
        $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->unpaidOrder(100, now());
        $key = (string) \Illuminate\Support\Str::uuid();

        $child = $this->startChild([['op' => 'auto_payment', 'data' => [
            'customer_id' => $this->customer->id, 'amount' => 100, 'method' => 'cash', 'idempotency_key' => $key,
        ]]], holdSeconds: 3);
        $second = $this->queued(fn () => $this->payWithKey('/api/payments/auto', [
            'customer_id' => $other->id, 'amount' => 100, 'method' => 'cash',
        ], $key));
        $this->finish($child);

        $second->assertStatus(409);
        $this->assertSame(0, DB::table('payments')->where('customer_id', $other->id)->count());
        $this->assertSame(0, DB::table('ledger_entries')->where('customer_id', $other->id)->count());
        $this->assertSame(1, DB::table('idempotency_keys')->count());
    }

    /**
     * The child reserves key K with a valid payment, then fails (a walk-in overpayment) and rolls
     * back. The retry waiting on K must then go through as a normal first payment.
     */
    public function test_a_retry_waiting_on_a_payment_that_rolls_back_goes_through(): void
    {
        $order  = $this->unpaidOrder(100, now());
        $walkIn = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'is_walk_in' => true]);
        $key    = (string) \Illuminate\Support\Str::uuid();
        $body   = ['customer_id' => $this->customer->id, 'amount' => 100, 'method' => 'cash'];

        $child = $this->startChild([
            ['op' => 'auto_payment', 'data' => $body + ['idempotency_key' => $key]],
            ['op' => 'auto_payment', 'data' => ['customer_id' => $walkIn->id, 'amount' => 10, 'method' => 'cash']],
        ], pauseSeconds: 3);
        $retry = $this->queued(fn () => $this->payWithKey('/api/payments/auto', $body, $key));
        $child->wait();

        $this->assertFalse($child->isSuccessful(), 'The child was meant to roll back.');
        $retry->assertStatus(201);
        $this->assertSame(1, DB::table('payments')->where('order_id', $order->id)->count());
        $this->assertSame(1, DB::table('ledger_entries')->where('type', 'PAYMENT')->count());
        $this->assertSame(1, DB::table('idempotency_keys')->count());
        $this->assertEquals(0, app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id));
    }

    // ── Correcting a receipt while something else happens to the same customer ──

    private function receiptOf(float $amount): int
    {
        $this->actingAs($this->user)->postJson('/api/payments/auto', [
            'customer_id' => $this->customer->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201);

        return DB::table('customer_receipts')->max('id');
    }

    private function correctionStep(int $receiptId, float $amount): array
    {
        return ['op' => 'edit_receipt', 'data' => ['receipt_id' => $receiptId, 'amount' => $amount, 'method' => 'cash']];
    }

    private function correct(int $receiptId, float $amount)
    {
        return $this->actingAs($this->user)->patchJson("/api/receipts/{$receiptId}", ['amount' => $amount, 'method' => 'cash']);
    }

    /** The receipts that count, as amount => credit kept. */
    private function activeReceipts(): array
    {
        return DB::table('customer_receipts')->whereNull('deleted_at')->orderBy('id')->get()
            ->map(fn ($receipt) => [(float) $receipt->amount, (float) $receipt->credit_amount])->all();
    }

    private function paidOn(int $orderId): float
    {
        return (float) DB::table('payments')->where('order_id', $orderId)->whereNull('deleted_at')->sum('amount');
    }

    private function customerBalance(): float
    {
        return app(LedgerService::class)->getBalance($this->tenant->id, $this->customer->id);
    }

    /**
     * Invoices of 100 and 100, 60 paid. A new payment of 100 pays 40 + 60 while the 60 is corrected
     * to 150. The correction must see that payment: 60 + 40 to the invoices, 50 credit.
     */
    public function test_a_correction_waiting_on_a_payment_splits_what_is_still_owed(): void
    {
        $first   = $this->unpaidOrder(100, now()->subDay());
        $second  = $this->unpaidOrder(100, now());
        $receipt = $this->receiptOf(60);

        $child = $this->startChild([['op' => 'auto_payment', 'data' => [
            'customer_id' => $this->customer->id, 'amount' => 100, 'method' => 'cash',
        ]]], holdSeconds: 3);
        $correction = $this->queued(fn () => $this->correct($receipt, 150));
        $this->finish($child);

        $correction->assertOk();
        $this->assertSame([[100.0, 0.0], [150.0, 50.0]], $this->activeReceipts());
        $this->assertEquals(100, $this->paidOn($first->id));
        $this->assertEquals(100, $this->paidOn($second->id));
        $this->assertEquals(-50, $this->customerBalance());
    }

    public function test_a_correction_waiting_on_a_refund_is_refused(): void
    {
        $order     = $this->unpaidOrder(100, now());
        $receipt   = $this->receiptOf(100);
        $paymentId = DB::table('payments')->where('receipt_id', $receipt)->value('id');

        $child = $this->startChild([['op' => 'refund', 'data' => [
            'customer_id' => $this->customer->id, 'store_id' => $this->store->id,
            'amount' => 30, 'method' => 'cash', 'payment_id_target' => $paymentId,
        ]]], holdSeconds: 3);
        $correction = $this->queued(fn () => $this->correct($receipt, 80));
        $this->finish($child);

        $correction->assertStatus(422);
        $this->assertSame([[100.0, 0.0]], $this->activeReceipts());
        $this->assertEquals(100, $this->paidOn($order->id));
        $this->assertEquals(30, $this->customerBalance());
    }

    public function test_a_correction_waiting_on_a_cancel_is_refused(): void
    {
        $orderId = $this->saleOf($this->productA, 1);
        $receipt = $this->receiptOf(60);

        $child = $this->startChild([['op' => 'cancel', 'data' => ['order_id' => $orderId, 'settlement' => 'credit']]], holdSeconds: 3);
        $correction = $this->queued(fn () => $this->correct($receipt, 40));
        $this->finish($child);

        $correction->assertStatus(422);
        $this->assertSame([[60.0, 0.0]], $this->activeReceipts());
        $this->assertSame(0, DB::table('ledger_entries')->where('type', 'RECEIPT_REVERSAL')->count());
        $this->assertEquals(-60, $this->customerBalance());
    }

    /** The refund was opened on a payment that the correction then replaced: no cash may leave for it. */
    public function test_a_refund_waiting_on_a_correction_of_its_payment_is_refused(): void
    {
        $order     = $this->unpaidOrder(100, now());
        $receipt   = $this->receiptOf(100);
        $paymentId = DB::table('payments')->where('receipt_id', $receipt)->value('id');

        $child  = $this->startChild([$this->correctionStep($receipt, 80)], holdSeconds: 3);
        $refund = $this->queued(fn () => $this->actingAs($this->user)->postJson("/api/customers/{$this->customer->id}/refund", [
            'amount' => 100, 'method' => 'cash', 'payment_id_target' => $paymentId,
        ]));
        $this->finish($child);

        $refund->assertStatus(422)->assertJsonPath('errors.payment_id_target.0', __('messages.receipt_changed'));
        $this->assertSame(0, DB::table('ledger_entries')->where('type', 'REFUND')->count());
        $this->assertEquals(0, DB::table('payments')->sum('refunded_amount'));
        $this->assertEquals(80, $this->paidOn($order->id));
        $this->assertEquals(20, $this->customerBalance());
    }

    /** 60 was typed but 40 was received: a cash cancel gives back 40. */
    public function test_a_cancel_waiting_on_a_correction_gives_back_the_corrected_amount(): void
    {
        $orderId = $this->saleOf($this->productA, 1);
        $receipt = $this->receiptOf(60);

        $child  = $this->startChild([$this->correctionStep($receipt, 40)], holdSeconds: 3);
        $cancel = $this->queued(fn () => $this->actingAs($this->user)->postJson("/api/orders/{$orderId}/cancel", ['settlement' => 'cash']));
        $this->finish($child);

        $cancel->assertOk();
        $this->assertEquals(40, DB::table('ledger_entries')->where('type', 'REFUND')->sum('amount'));
        $this->assertEquals(0, $this->customerBalance());
    }

    public function test_two_different_corrections_of_one_payment_keep_only_the_first(): void
    {
        $this->unpaidOrder(100, now());
        $receipt = $this->receiptOf(100);

        $child  = $this->startChild([$this->correctionStep($receipt, 80)], holdSeconds: 3);
        $second = $this->queued(fn () => $this->correct($receipt, 70));
        $this->finish($child);

        $second->assertStatus(409);
        $this->assertSame([[80.0, 0.0]], $this->activeReceipts());
        $this->assertEquals(20, $this->customerBalance());
    }

    public function test_the_same_correction_sent_twice_at_once_is_made_once(): void
    {
        $this->unpaidOrder(100, now());
        $receipt = $this->receiptOf(100);

        $child  = $this->startChild([$this->correctionStep($receipt, 80)], holdSeconds: 3);
        $second = $this->queued(fn () => $this->correct($receipt, 80));
        $this->finish($child);

        $second->assertOk()->assertJsonPath('data.replaces_receipt_id', $receipt);
        $this->assertSame([[80.0, 0.0]], $this->activeReceipts());
        $this->assertSame(1, DB::table('ledger_entries')->where('type', 'RECEIPT_REVERSAL')->count());
        $this->assertEquals(20, $this->customerBalance());
    }

    // ── Correcting a supplier payment while something else happens to the same supplier ──

    private function supplierReceiptOf(Supplier $supplier, float $amount): int
    {
        $this->actingAs($this->user)->postJson('/api/supplier-payments', [
            'supplier_id' => $supplier->id, 'amount' => $amount, 'method' => 'cash',
        ])->assertStatus(201);

        return DB::table('supplier_receipts')->max('id');
    }

    private function supplierCorrectionStep(int $receiptId, float $amount): array
    {
        return ['op' => 'edit_supplier_receipt', 'data' => ['receipt_id' => $receiptId, 'amount' => $amount, 'method' => 'cash']];
    }

    private function correctSupplier(int $receiptId, float $amount)
    {
        return $this->actingAs($this->user)->patchJson("/api/supplier-receipts/{$receiptId}", ['amount' => $amount, 'method' => 'cash']);
    }

    private function assertSupplierIs(Supplier $supplier, array $receipts, int $corrections, float $balance): void
    {
        $this->assertEquals($receipts, DB::table('supplier_receipts')->whereNull('deleted_at')->orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->assertSame($corrections, DB::table('ledger_entries')->where('type', 'SUPPLIER_RECEIPT_REVERSAL')->count());
        $this->assertEquals($balance, app(LedgerService::class)->getSupplierBalance($this->tenant->id, $supplier->id));
    }

    public function test_two_different_corrections_of_one_supplier_payment_keep_only_the_first(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchaseOf($supplier, 10, 10);
        $receipt = $this->supplierReceiptOf($supplier, 100);

        $child  = $this->startChild([$this->supplierCorrectionStep($receipt, 80)], holdSeconds: 3);
        $second = $this->queued(fn () => $this->correctSupplier($receipt, 70));
        $this->finish($child);

        $second->assertStatus(409);
        $this->assertSupplierIs($supplier, [80.0], 1, 20);
    }

    public function test_the_same_supplier_correction_sent_twice_at_once_is_made_once(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchaseOf($supplier, 10, 10);
        $receipt = $this->supplierReceiptOf($supplier, 100);

        $child  = $this->startChild([$this->supplierCorrectionStep($receipt, 80)], holdSeconds: 3);
        $second = $this->queued(fn () => $this->correctSupplier($receipt, 80));
        $this->finish($child);

        $second->assertOk()->assertJsonPath('data.replaces_receipt_id', $receipt);
        $this->assertSupplierIs($supplier, [80.0], 1, 20);
    }

    public function test_a_supplier_correction_waiting_on_a_reversal_is_refused(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchaseOf($supplier, 10, 10);
        $receipt   = $this->supplierReceiptOf($supplier, 100);
        $paymentId = DB::table('supplier_payments')->where('supplier_receipt_id', $receipt)->value('id');

        $child      = $this->startChild([['op' => 'supplier_payment_reverse', 'data' => ['payment_id' => $paymentId]]], holdSeconds: 3);
        $correction = $this->queued(fn () => $this->correctSupplier($receipt, 80));
        $this->finish($child);

        $correction->assertStatus(422);
        $this->assertSupplierIs($supplier, [100.0], 0, 100);
    }

    public function test_a_reversal_waiting_on_a_supplier_correction_is_refused(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchaseOf($supplier, 10, 10);
        $receipt   = $this->supplierReceiptOf($supplier, 100);
        $paymentId = DB::table('supplier_payments')->where('supplier_receipt_id', $receipt)->value('id');

        $child    = $this->startChild([$this->supplierCorrectionStep($receipt, 80)], holdSeconds: 3);
        $reversal = $this->queued(fn () => $this->actingAs($this->user)->deleteJson("/api/supplier-payments/{$paymentId}"));
        $this->finish($child);

        $reversal->assertStatus(422);
        $this->assertSupplierIs($supplier, [80.0], 1, 20);
    }

    /** 100 of credit; the supplier pays 60 back while the 100 is corrected to 50: 60 is already gone. */
    public function test_a_supplier_correction_waiting_on_a_refund_cannot_go_below_it(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $receipt  = $this->supplierReceiptOf($supplier, 100);

        $child = $this->startChild([['op' => 'supplier_refund', 'data' => [
            'supplier_id' => $supplier->id, 'amount' => 60, 'method' => 'cash',
        ]]], holdSeconds: 3);
        $correction = $this->queued(fn () => $this->correctSupplier($receipt, 50));
        $this->finish($child);

        $correction->assertStatus(422);
        $this->assertSupplierIs($supplier, [100.0], 0, -40);
    }

    // ── Cancelling a supplier payment while something else happens to the same supplier ──

    private function cancelSupplierPayment(int $receiptId)
    {
        return $this->actingAs($this->user)->deleteJson("/api/supplier-receipts/{$receiptId}");
    }

    private function supplierReversals(): int
    {
        return DB::table('ledger_entries')->where('type', 'SUPPLIER_PAYMENT_REVERSAL')->count();
    }

    public function test_the_same_supplier_payment_cancelled_twice_at_once_is_undone_once(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchaseOf($supplier, 10, 10);
        $receipt = $this->supplierReceiptOf($supplier, 150);

        $child  = $this->startChild([['op' => 'cancel_supplier_receipt', 'data' => ['receipt_id' => $receipt]]], holdSeconds: 3);
        $second = $this->queued(fn () => $this->cancelSupplierPayment($receipt));
        $this->finish($child);

        $second->assertOk();
        $this->assertSame(2, $this->supplierReversals());
        $this->assertSupplierIs($supplier, [150.0], 0, 100);
    }

    public function test_a_cancel_waiting_on_a_supplier_correction_is_refused(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchaseOf($supplier, 10, 10);
        $receipt = $this->supplierReceiptOf($supplier, 100);

        $child  = $this->startChild([$this->supplierCorrectionStep($receipt, 80)], holdSeconds: 3);
        $cancel = $this->queued(fn () => $this->cancelSupplierPayment($receipt));
        $this->finish($child);

        $cancel->assertStatus(409);
        $this->assertSame(0, $this->supplierReversals());
        $this->assertSupplierIs($supplier, [80.0], 1, 20);
    }

    /** 100 of credit; the supplier pays 60 back while the whole payment is being cancelled. */
    public function test_a_cancel_waiting_on_a_supplier_refund_is_refused(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $receipt  = $this->supplierReceiptOf($supplier, 100);

        $child = $this->startChild([['op' => 'supplier_refund', 'data' => [
            'supplier_id' => $supplier->id, 'amount' => 60, 'method' => 'cash',
        ]]], holdSeconds: 3);
        $cancel = $this->queued(fn () => $this->cancelSupplierPayment($receipt));
        $this->finish($child);

        $cancel->assertStatus(422);
        $this->assertSame(0, $this->supplierReversals());
        $this->assertSupplierIs($supplier, [100.0], 0, -40);
    }

    public function test_a_purchase_waiting_on_a_cancel_does_not_spend_its_credit(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $receipt  = $this->supplierReceiptOf($supplier, 100);

        $child    = $this->startChild([['op' => 'cancel_supplier_receipt', 'data' => ['receipt_id' => $receipt]]], holdSeconds: 3);
        $purchase = $this->queued(fn () => $this->purchaseOf($supplier, 10, 10));
        $this->finish($child);

        $this->assertSame(0, DB::table('supplier_payments')->where('purchase_order_id', $purchase)->count());
        $this->assertSupplierIs($supplier, [100.0], 0, 100);
    }

    // ── Supplier sheets ──

    private function sheetLine(Supplier $supplier, float $amount): array
    {
        return ['supplier_id' => $supplier->id, 'amount' => $amount, 'method' => 'cash'];
    }

    /** Typed in opposite order: the second sheet waits on the first supplier, then both save. */
    public function test_two_supplier_sheets_sharing_suppliers_both_save(): void
    {
        [$delta, $nile] = Supplier::factory()->count(2)->create(['tenant_id' => $this->tenant->id])->all();
        $this->purchaseOf($delta, 10, 10);

        $child = $this->startChild([['op' => 'supplier_sheet', 'data' => [
            'lines' => [$this->sheetLine($nile, 30), $this->sheetLine($delta, 60)],
        ]]], holdSeconds: 3);
        $sheet = $this->queued(fn () => $this->actingAs($this->user)->postJson('/api/supplier-sheets', [
            'lines' => [$this->sheetLine($delta, 60), $this->sheetLine($nile, 20)],
        ]));
        $this->finish($child);

        // 100 owed: the child's 60 pays first, this sheet's 60 pays the last 40 and keeps 20.
        $sheet->assertCreated()->assertJsonPath('data.lines.0.receipt.credit_amount', '20.00');
        $this->assertSame([2, 4], [DB::table('supplier_sheets')->count(), DB::table('supplier_sheet_lines')->count()]);
        $this->assertSupplierIs($delta, [30.0, 60.0, 60.0, 20.0], 0, -20);
        $this->assertSupplierIs($nile, [30.0, 60.0, 60.0, 20.0], 0, -50);
    }

    public function test_the_same_supplier_sheet_sent_twice_at_once_is_saved_once(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $lines    = [$this->sheetLine($supplier, 100)];

        $child = $this->startChild([['op' => 'supplier_sheet', 'data' => ['lines' => $lines, 'idempotency_key' => 'sheet-1']]], holdSeconds: 3);
        $again = $this->queued(fn () => $this->actingAs($this->user)
            ->withHeaders(['Idempotency-Key' => 'sheet-1'])
            ->postJson('/api/supplier-sheets', ['lines' => $lines]));
        $this->finish($child);

        $again->assertCreated()->assertJsonPath('data.id', DB::table('supplier_sheets')->sole()->id);
        $this->assertSupplierIs($supplier, [100.0], 0, -100);
    }

    /** 100 owed and paid, corrected to 40 while a sheet pays 50 more: the sheet pays the 60 owed again. */
    public function test_a_supplier_sheet_waiting_on_a_correction_pays_what_is_owed_after_it(): void
    {
        $supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->purchaseOf($supplier, 10, 10);
        $receipt = $this->supplierReceiptOf($supplier, 100);

        $child = $this->startChild([$this->supplierCorrectionStep($receipt, 40)], holdSeconds: 3);
        $sheet = $this->queued(fn () => $this->actingAs($this->user)->postJson('/api/supplier-sheets', ['lines' => [$this->sheetLine($supplier, 50)]]));
        $this->finish($child);

        $sheet->assertCreated()->assertJsonPath('data.lines.0.receipt.credit_amount', '0.00');
        $this->assertSupplierIs($supplier, [40.0, 50.0], 1, 10);
    }

    /** Two suppliers, so only the sheet's own row makes the second correction wait: 180 - 20 - 30. */
    public function test_two_lines_of_one_supplier_sheet_corrected_at_once_both_move_its_total(): void
    {
        [$delta, $nile] = Supplier::factory()->count(2)->create(['tenant_id' => $this->tenant->id])->all();
        $this->actingAs($this->user)->postJson('/api/supplier-sheets', [
            'lines' => [$this->sheetLine($delta, 100), $this->sheetLine($nile, 80)],
        ])->assertCreated();
        [$first, $second] = DB::table('supplier_sheet_lines')->orderBy('position')->pluck('supplier_receipt_id')->all();

        $child      = $this->startChild([$this->supplierCorrectionStep($first, 80)], holdSeconds: 3);
        $correction = $this->queued(fn () => $this->correctSupplier($second, 50));
        $this->finish($child);

        $correction->assertOk();
        $this->assertEquals(130, DB::table('supplier_sheets')->sole()->total);
        $this->assertSupplierIs($delta, [80.0, 50.0], 2, -80);
        $this->assertSupplierIs($nile, [80.0, 50.0], 2, -50);
    }

    /** 180: one line cancelled while the other is corrected from 80 to 50. */
    public function test_a_cancel_and_a_correction_on_one_supplier_sheet_both_move_its_total(): void
    {
        [$delta, $nile] = Supplier::factory()->count(2)->create(['tenant_id' => $this->tenant->id])->all();
        $this->actingAs($this->user)->postJson('/api/supplier-sheets', [
            'lines' => [$this->sheetLine($delta, 100), $this->sheetLine($nile, 80)],
        ])->assertCreated();
        [$first, $second] = DB::table('supplier_sheet_lines')->orderBy('position')->pluck('supplier_receipt_id')->all();

        $child      = $this->startChild([['op' => 'cancel_supplier_receipt', 'data' => ['receipt_id' => $first]]], holdSeconds: 3);
        $correction = $this->queued(fn () => $this->correctSupplier($second, 50));
        $this->finish($child);

        $correction->assertOk();
        $this->assertEquals(50, DB::table('supplier_sheets')->sole()->total);
        $this->assertSupplierIs($delta, [100.0, 50.0], 1, 0);
        $this->assertSupplierIs($nile, [100.0, 50.0], 1, -50);
    }
}
