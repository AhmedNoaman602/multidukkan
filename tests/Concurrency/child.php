<?php

// Runs money operations on its own MySQL connection for ConcurrencyTest, all inside
// one transaction:
//   1. the first step, then creates ready_file;
//   2. waits pause_seconds, then runs the remaining steps;
//   3. holds the transaction (and every lock it took) for hold_seconds, then commits.
//
// Usage: php tests/Concurrency/child.php <base64 json job>

use App\Models\CustomerReceipt;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierReceipt;
use App\Models\SupplierRefund;
use App\Models\User;
use App\Services\CashSheetService;
use App\Services\CustomerReturnService;
use App\Services\InventoryService;
use App\Services\LedgerService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PurchaseOrderService;
use App\Services\SupplierPaymentService;
use App\Services\SupplierReturnService;
use App\Services\SupplierSheetService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$job = json_decode(base64_decode($argv[1]), true);

$user = User::findOrFail($job['user_id']);
Auth::setUser($user);

$run = fn (array $step) => match ($step['op']) {
    'sale'           => app(OrderService::class)->createOrder($step['data']),
    'auto_payment'   => app(PaymentService::class)->processAutoPayment($step['data'], $user),
    'cash_sheet'     => app(CashSheetService::class)->create($step['data'], $user),
    'direct_payment' => app(PaymentService::class)->processDirectPayment($step['data'], $user),
    'edit_receipt'   => app(PaymentService::class)->editReceipt(CustomerReceipt::findOrFail($step['data']['receipt_id']), $step['data'], $user),
    'cancel'         => app(OrderService::class)->cancelOrder(Order::findOrFail($step['data']['order_id']), $user, $step['data']['settlement'] ?? null),
    'refund'         => app(LedgerService::class)->issueRefund($step['data'] + ['tenant_id' => $user->tenant_id, 'user_id' => $user->id]),
    'purchase'       => app(PurchaseOrderService::class)->createPurchaseOrder($step['data']),
    'lock_stock'     => app(InventoryService::class)->lockRows($step['data']['product_ids'], $step['data']['warehouse_ids']),
    'purchase_cancel' => app(PurchaseOrderService::class)->cancelPurchaseOrder(PurchaseOrder::findOrFail($step['data']['purchase_order_id']), $user),
    'supplier_payment' => app(SupplierPaymentService::class)->processSupplierPayment($step['data'], $user),
    'supplier_sheet' => app(SupplierSheetService::class)->create($step['data'], $user),
    'edit_supplier_receipt' => app(SupplierPaymentService::class)->editReceipt(SupplierReceipt::findOrFail($step['data']['receipt_id']), $step['data'], $user),
    'cancel_supplier_receipt' => app(SupplierPaymentService::class)->cancelReceipt(SupplierReceipt::findOrFail($step['data']['receipt_id']), $user),
    'supplier_payment_reverse' => app(SupplierPaymentService::class)->reversePayment(SupplierPayment::findOrFail($step['data']['payment_id']), $user),
    'return'         => app(CustomerReturnService::class)->create(Order::findOrFail($step['data']['order_id']), $step['data'], $user),
    'supplier_return' => app(SupplierReturnService::class)->create(PurchaseOrder::findOrFail($step['data']['purchase_order_id']), $step['data'], $user),
    'supplier_refund' => app(SupplierPaymentService::class)->receiveRefund(Supplier::findOrFail($step['data']['supplier_id']), $step['data'], $user),
    'supplier_refund_reverse' => app(SupplierPaymentService::class)->reverseRefund(SupplierRefund::findOrFail($step['data']['refund_id']), $step['data']['reason'], $user),
};

DB::beginTransaction();

try {
    $steps = $job['steps'];

    $run(array_shift($steps));
    // A file, not stdout: on Windows the parent can read stdout late, after this
    // process has already committed, and then nothing would run concurrently.
    file_put_contents($job['ready_file'], 'ready');
    fwrite(STDOUT, "READY\n");

    sleep($job['pause_seconds'] ?? 0);
    foreach ($steps as $step) {
        $run($step);
    }

    sleep($job['hold_seconds'] ?? 0);

    DB::commit();
    fwrite(STDOUT, "COMMITTED\n");
} catch (Throwable $e) {
    DB::rollBack();
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n");
    exit(1);
}
