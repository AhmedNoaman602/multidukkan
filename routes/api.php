<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\CustomerReturnController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\CashSheetController;
use App\Http\Controllers\Api\V1\CustomerReceiptController;
use App\Http\Controllers\Api\V1\LedgerEntryController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\WarehouseController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\StockTransferController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\SupplierPaymentController;
use App\Http\Controllers\Api\V1\SupplierReceiptController;
use App\Http\Controllers\Api\V1\SupplierReturnController;
use App\Http\Controllers\Api\V1\SupplierSheetController;
use App\Http\Controllers\Api\V1\SupplierRefundController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\SupplierProductController;
use App\Http\Controllers\Api\V1\AIController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\TenantSettingsController;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/logout-all', [AuthController::class, 'logoutAll']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::patch('/tenant/settings', [TenantSettingsController::class, 'update']);

    Route::get('/dashboard', [DashboardController::class, 'index']);

    Route::get('/users', [App\Http\Controllers\Api\V1\UserController::class, 'index']);
    Route::post('/users', [App\Http\Controllers\Api\V1\UserController::class, 'store']);
    Route::delete('/users/{user}', [App\Http\Controllers\Api\V1\UserController::class, 'destroy']);

    Route::get('/stores', [StoreController::class, 'index']);
    Route::get('/stores/{store}', [StoreController::class, 'show']);
    Route::post('/stores', [StoreController::class, 'store']);
    Route::put('/stores/{store}', [StoreController::class, 'update']);
    Route::delete('/stores/{store}', [StoreController::class, 'destroy'])->withTrashed();

    Route::get('/orders', [OrderController::class, 'index']);
    Route::post('/orders', [OrderController::class, 'store']);
    Route::delete('/orders/{order}', [OrderController::class, 'cancel'])->withTrashed();
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->withTrashed();
    Route::get('/orders/{order}/cancellation', [OrderController::class, 'cancellation']);
    Route::post('/orders/{order}/returns', [CustomerReturnController::class, 'store'])->withTrashed();
    Route::post('/orders/{order}/returns/preview', [CustomerReturnController::class, 'preview'])->withTrashed();
    Route::get('/returns', [CustomerReturnController::class, 'index']);
    Route::get('/returns/{customerReturn}', [CustomerReturnController::class, 'show']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::patch('/orders/{order}', [OrderController::class, 'update']);
    Route::patch('/orders/{order}/items/{item}', [OrderController::class, 'updateItem']);
    Route::post('/orders/{order}/items', [OrderController::class, 'addItem']);

    Route::get('/payments', [PaymentController::class, 'index']);
    Route::post('/payments/auto', [PaymentController::class, 'autoPayment']);
    Route::post('/payments', [PaymentController::class, 'store']);
    Route::patch('/receipts/{receipt}', [CustomerReceiptController::class, 'update'])->withTrashed();
    Route::get('/cash-sheets', [CashSheetController::class, 'index']);
    Route::get('/cash-sheets/{cashSheet}', [CashSheetController::class, 'show']);
    Route::post('/cash-sheets', [CashSheetController::class, 'store']);

    Route::get('/customers', [CustomerController::class, 'index']);
    Route::get('/customers/lookup', [CustomerController::class, 'lookup']);
    Route::get('/customers/{customer}', [CustomerController::class, 'show']);
    Route::post('/customers', [CustomerController::class, 'store']);
    Route::put('/customers/{customer}', [CustomerController::class, 'update']);
    Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])->withTrashed();
    Route::get('/customers/{customer}/balance', [LedgerEntryController::class, 'balance']);
    Route::get('/customers/{customer}/ledger', [LedgerEntryController::class, 'history']);
    Route::post('/customers/{customer}/refund', [CustomerController::class, 'refund']);
    Route::get('/customers/{customer}/receipts', [CustomerReceiptController::class, 'index']);
    Route::get('/customers/{customer}/summary', [LedgerEntryController::class, 'summary']);
    Route::get('/customers/{customer}/statement', [LedgerEntryController::class, 'statement']);

    Route::get('products', [ProductController::class, 'index']);
    Route::get('products/{product}/suppliers', [ProductController::class, 'suppliers']);
    Route::get('products/{product}', [ProductController::class, 'show']);
    Route::post('/products', [ProductController::class, 'store']);
    Route::put('products/{product}', [ProductController::class, 'update']);
    Route::delete('products/{product}', [ProductController::class, 'destroy'])->withTrashed();


    Route::get('warehouses', [WarehouseController::class, 'index']);
    Route::get('warehouses/{warehouse}', [WarehouseController::class, 'show']);
    Route::post('/warehouses', [WarehouseController::class, 'store']);
    Route::put('warehouses/{warehouse}', [WarehouseController::class, 'update']);
    Route::delete('warehouses/{warehouse}', [WarehouseController::class, 'destroy'])->withTrashed();



    Route::get('/inventory', [InventoryController::class, 'index']);
    Route::get('/inventory/availability', [InventoryController::class, 'availability']);
    Route::get('/inventory/{inventory}', [InventoryController::class, 'show']);
    Route::post('/inventory', [InventoryController::class, 'store']);
    Route::put('/inventory/{inventory}', [InventoryController::class, 'update']);
    Route::post('/inventory/{inventory}/adjust', [InventoryController::class, 'adjust']);

    Route::get('/stock-transfers', [StockTransferController::class, 'index']);
    Route::post('/stock-transfers', [StockTransferController::class, 'store']);
    Route::get('/stock-transfers/{stockTransfer}', [StockTransferController::class, 'show']);

    Route::get('/audit-log', [AuditLogController::class, 'index']);
    Route::get('/audit-log/inventory-batches/{batchId}', [AuditLogController::class, 'inventoryBatch']);


    Route::get('/units', [UnitController::class, 'index']);
    Route::post('/units', [UnitController::class, 'store']);
    Route::delete('/units/{unit}', [UnitController::class, 'destroy']);


    Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
    Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
    Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show']);
    Route::patch('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update']);
    Route::delete('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'destroy'])->withTrashed();
    Route::post('/purchase-orders/{purchaseOrder}/returns', [SupplierReturnController::class, 'store']);
    Route::post('/purchase-orders/{purchaseOrder}/returns/preview', [SupplierReturnController::class, 'preview']);
    Route::get('/purchase-orders/{purchaseOrder}/returns/options', [SupplierReturnController::class, 'options']);
    Route::get('/supplier-returns', [SupplierReturnController::class, 'index']);
    Route::get('/supplier-returns/{supplierReturn}', [SupplierReturnController::class, 'show']);
    Route::post('/suppliers/{supplier}/refunds', [SupplierRefundController::class, 'store']);
    Route::post('/supplier-refunds/{supplierRefund}/reverse', [SupplierRefundController::class, 'reverse']);

    Route::get('/expenses', [ExpenseController::class, 'index']);
    Route::post('/expenses', [ExpenseController::class, 'store']);
    Route::patch('/expenses/{expense}', [ExpenseController::class, 'update']);
    Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy']);

    Route::get('/suppliers', [SupplierController::class, 'index']);
    Route::post('/suppliers', [SupplierController::class, 'store']);
    Route::get('/suppliers/lookup', [SupplierController::class, 'lookup']);
    Route::get('/suppliers/{supplier}', [SupplierController::class, 'show']);
    Route::put('/suppliers/{supplier}', [SupplierController::class, 'update']);
    Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])->withTrashed();
    Route::get('/suppliers/{supplier}/balance', [LedgerEntryController::class, 'supplierBalance']);
    Route::get('/suppliers/{supplier}/ledger',  [LedgerEntryController::class, 'supplierHistory']);
    Route::get('/suppliers/{supplier}/statement', [LedgerEntryController::class, 'supplierStatement']);
    Route::get('/suppliers/{supplier}/summary', [SupplierController::class, 'summary']);
    Route::get('/suppliers/{supplier}/receipts', [SupplierReceiptController::class, 'index']);

    Route::post('/supplier-payments', [SupplierPaymentController::class, 'store']);
    Route::get('/supplier-payments', [SupplierPaymentController::class, 'index']);
    Route::delete('/supplier-payments/{supplierPayment}', [SupplierPaymentController::class, 'destroy']);
    Route::patch('/supplier-receipts/{supplierReceipt}', [SupplierReceiptController::class, 'update'])->withTrashed();
    Route::delete('/supplier-receipts/{supplierReceipt}', [SupplierReceiptController::class, 'destroy'])->withTrashed();
    Route::get('/supplier-sheets', [SupplierSheetController::class, 'index']);
    Route::get('/supplier-sheets/{supplierSheet}', [SupplierSheetController::class, 'show']);
    Route::post('/supplier-sheets', [SupplierSheetController::class, 'store']);

    Route::get('suppliers/{supplier}/products', [SupplierController::class, 'products']);
    Route::post('suppliers/{supplier}/products/bulk', [SupplierProductController::class, 'bulkAttach']);
    Route::post('suppliers/{supplier}/products/{product}', [SupplierProductController::class, 'attach']);
    Route::put('suppliers/{supplier}/products/{product}', [SupplierProductController::class, 'update']);
    Route::delete('suppliers/{supplier}/products/{product}', [SupplierProductController::class, 'detach']);
    // Route::get('/suppliers/{supplier}/stock', [SupplierController::class, 'products']);

    Route::get('/reports/daily', [ReportController::class, 'daily'])->middleware('can:view-reports');

    Route::get('/search', [SearchController::class, 'search']);

    Route::get('/ai/insights', [AIController::class, 'insights'])->middleware('throttle:ai');
    Route::post('/ai/chat', [AIController::class, 'chat'])->middleware('throttle:ai');
});

