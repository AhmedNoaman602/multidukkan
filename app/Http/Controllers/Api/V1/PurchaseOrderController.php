<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\PurchaseOrder;
use App\Models\SupplierReturn;
use App\Http\Requests\ListPurchaseOrdersRequest;
use App\Http\Requests\StorePurchaseOrderRequest;
use App\Http\Requests\UpdatePurchaseOrderRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Services\PurchaseOrderService;
use App\Support\LocalDateRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PurchaseOrderController extends Controller
{
    public function __construct(
        protected PurchaseOrderService $purchaseOrderService
    ) {}

    public function index(ListPurchaseOrdersRequest $request)
{
    $this->authorize('viewAny', PurchaseOrder::class);

    $user = auth()->user();

    $years = PurchaseOrder::where('tenant_id', $user->tenant_id)
        ->selectRaw('DISTINCT substr(order_date, 1, 4) as year')
        ->orderByDesc('year')
        ->pluck('year')
        ->map(fn ($y) => (int) $y)
        ->values();

        $query = PurchaseOrder::where('tenant_id', $user->tenant_id)
        ->when($request->search, function ($q) use ($request) {
            $q->where(function ($q) use ($request) {
                $q->where('invoice_number', 'like', "%$request->search%")
                  ->orWhereHas('supplier', fn($q) =>
                      $q->where('name', 'like', "%$request->search%"));
            });
        })
        ->when($request->validated('product_id'), fn ($q, $productId) =>
            $q->whereHas('items', fn ($items) => $items->where('product_id', $productId)))
        ->tap(fn($q) => LocalDateRange::applyCalendarDate($q, $request, 'order_date', LocalDateRange::businessTimezone()));

    $purchases = (clone $query)->purchases();
    $totals = $this->paymentTotals($purchases);
    $openingUnpaid = $this->paymentTotals(
        PurchaseOrder::where('tenant_id', $user->tenant_id)->opening()
    )['unpaid'];

    $purchaseOrders = $query
        ->with('supplier', 'items.product', 'items.warehouse', 'supplierPayments')
        ->orderBy('id', 'desc')
        ->paginate(10);

    return response()->json([
        'data' => PurchaseOrderResource::collection($purchaseOrders)->resolve(),
        'meta' => [
            'current_page' => $purchaseOrders->currentPage(),
            'last_page'    => $purchaseOrders->lastPage(),
            'total'        => $purchaseOrders->total(),
        ],
        'years' => $years,
        'stats' => [
            'total_orders'    => $purchases->count(),
            'total_spent'     => $totals['total'],
            'unpaid_amount'   => $totals['unpaid'],
            'paid_amount'     => $totals['paid'],
            'returned_amount' => $totals['returned'],
            'opening_unpaid'  => $openingUnpaid,
        ],
    ]);
}

    /**
     * Total, paid, returned and unpaid of one set of purchase documents. unpaid = total − paid − returned,
     * so all four must come from the same set.
     */
    private function paymentTotals(Builder $purchaseOrders): array
    {
        $total = (float) (clone $purchaseOrders)->sum('total');

        $settled = DB::table('supplier_payments')
            ->whereIn('purchase_order_id', (clone $purchaseOrders)->select('id'))
            ->whereNull('deleted_at')
            ->selectRaw("COALESCE(SUM(CASE WHEN method = 'return_offset' THEN 0 ELSE amount END), 0) as paid")
            ->selectRaw("COALESCE(SUM(CASE WHEN method = 'return_offset' THEN amount ELSE 0 END), 0) as returned")
            ->first();

        $paid     = (float) $settled->paid;
        $returned = (float) $settled->returned;

        return [
            'total'    => round($total, 2),
            'paid'     => round($paid, 2),
            'returned' => round($returned, 2),
            'unpaid'   => max(0, round($total - $paid - $returned, 2)),
        ];
    }

    public function store(StorePurchaseOrderRequest $request)
    {
        try {
        $this->authorize('create', PurchaseOrder::class);
        
        $purchaseOrder = $this->purchaseOrderService->createPurchaseOrder($request->validated());
        return (new PurchaseOrderResource($purchaseOrder->load('items.product', 'items.warehouse', 'supplierPayments', 'supplier')))
            ->response()
            ->setStatusCode(201);
    } catch (\InvalidArgumentException $e) {
        return response()->json(['message' => $e->getMessage()], 422);
    }
    }

    public function show(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->authorize('view', $purchaseOrder);
        $user = auth()->user();

        if ($purchaseOrder->tenant_id !== $user->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }

        return new PurchaseOrderResource($purchaseOrder->load([
            'items' => fn ($query) => $query->withSum(['returnItems as returned_quantity' => fn ($returned) => $returned
                ->whereHas('supplierReturn', fn ($return) => $return->where('status', SupplierReturn::STATUS_POSTED)),
            ], 'quantity'),
            'supplier', 'items.product', 'items.warehouse', 'supplierPayments',
            'supplierReturns' => fn ($query) => $query->orderBy('id'),
        ]));
    }

    public function update(UpdatePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder)
    {
        $this->authorize('update', $purchaseOrder);
        $user = auth()->user();
        if ($purchaseOrder->tenant_id !== $user->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }

        $purchaseOrder->update($request->validated());
        return new PurchaseOrderResource($purchaseOrder);
    }

    public function destroy(PurchaseOrder $purchaseOrder)
    {
        $this->authorize('delete', $purchaseOrder);
        
        if ($purchaseOrder->trashed()) {
            return response()->json(['message' => __('messages.purchase_order_already_cancelled')], 422);
        }

        if ($purchaseOrder->tenant_id != auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }
        $this->purchaseOrderService->cancelPurchaseOrder($purchaseOrder, auth()->user());

        return response()->json(['message' => __('messages.purchase_order_cancelled')], 200);
    }
}
