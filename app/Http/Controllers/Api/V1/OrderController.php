<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\LedgerService;
use App\Services\OrderService;
use App\Http\Resources\OrderResource;
use App\Http\Requests\CancelOrderRequest;
use App\Http\Requests\ListOrdersRequest;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Requests\UpdateOrderRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Support\LocalDateRange;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function __construct(
        protected OrderService $order,
        protected LedgerService $ledger,
    ) {}

    public function index(ListOrdersRequest $request)
{
    $this->authorize('viewAny', Order::class);

    $user = auth()->user();
    $filters = $request->validated();

    // Dropdowns and the filter below all key off order_date — the business date on the
    // order, which is what "show me August" means to the shop.
    $months = Order::where('tenant_id', $user->tenant_id)
        ->whereNotNull('order_date')
        ->selectRaw('DISTINCT substr(order_date, 1, 7) as ym')
        ->orderByDesc('ym')
        ->pluck('ym')
        ->map(fn ($ym) => ['year' => (int) substr($ym, 0, 4), 'month' => (int) substr($ym, 5, 2)])
        ->values();

    $years = $months
        ->map(fn ($m) => $m['year'])
        ->unique()
        ->values();

    // Extract base query into variable so we can clone it for stats
    $query = Order::where('tenant_id', $user->tenant_id)
    ->when($user->store_id, fn($q) => $q->where('store_id', $user->store_id))
    ->when($filters['search'] ?? null, function ($q, $search) {
        $q->where(function ($q) use ($search) {
            $q->where('invoice_number', 'like', "%$search%")
              ->orWhereHas('customer', fn($q) =>
                  $q->where('name', 'like', "%$search%"));
        });
    })
    ->when($filters['product_id'] ?? null, fn ($q, $productId) =>
        $q->whereHas('items', fn ($items) => $items->where('product_id', $productId)))
    ->tap(fn($q) => LocalDateRange::applyCalendarDate($q, $request, 'order_date', LocalDateRange::businessTimezone()));


    $sales = (clone $query)->sales();
    $totals = $this->ledger->orderPaymentTotals(clone $sales);
    $openingUnpaid = $this->ledger->orderPaymentTotals(
        Order::where('tenant_id', $user->tenant_id)
            ->when($user->store_id, fn ($q) => $q->where('store_id', $user->store_id))
            ->opening()
    )['unpaid'];

    $orders = $query->with('items.warehouse', 'payments', 'customer', 'store')
        ->withActiveReturnFlag()
        ->orderBy('id', 'desc')
        ->paginate(10);

    $balances = $this->ledger->getBalancesForCustomers(
        $user->tenant_id,
        $orders->pluck('customer_id')->unique()->values()->all(),
    );

    return response()->json([
        'data' => collect(OrderResource::collection($orders)->resolve())
            ->map(fn ($order) => $order + ['customer_balance' => $balances[$order['customer_id']] ?? 0])
            ->all(),
        'meta' => [
            'current_page' => $orders->currentPage(),
            'last_page'    => $orders->lastPage(),
            'total'        => $orders->total(),
        ],
        'months' => $months,
        'years' => $years,
        'stats' => [
            'total_orders'   => $sales->count(),
            'total_revenue'  => $totals['total'],
            'unpaid_amount'  => $totals['unpaid'],
            'paid_amount'    => $totals['paid'],
            'opening_unpaid' => $openingUnpaid,
        ],
    ]);
}

   public function store(StoreOrderRequest $request)
{
    try {
        $this->authorize('create', Order::class);
        
        $order = $this->order->createOrder($request->validated());
        return (new OrderResource($order->load('items', 'payments', 'customer')))
            ->response()
            ->setStatusCode(201);
    } catch (ValidationException $e) {
        return response()->json(['message' => collect($e->errors())->flatten()->first()], 422);
    }
}

    public function show(Request $request , Order $order)
    {
        $this->authorize('view', $order);
        
        if ($order->tenant_id != auth()->user()->tenant_id) {
        return response()->json(['message' => __('messages.unauthorized')], 403);
    }
        return new OrderResource($this->withDetails($order));
    }

    // The invoice page shows the answer of both show and update, so both load the same.
    private function withDetails(Order $order): Order
    {
        return $order->load([
            'items.warehouse', 'payments', 'customer', 'store',
            'customerReturns' => fn ($returns) => $returns->orderBy('id'),
            'customerReturns.items.orderItem', 'customerReturns.creator',
        ]);
    }

    public function update(UpdateOrderRequest $request, Order $order)
    {
        $this->authorize('update', $order);


        if ($order->tenant_id != auth()->user()->tenant_id) {
        return response()->json(['message' => __('messages.unauthorized')], 403);
    }

    $validated = $request->validated();

    try {
        $order = $this->order->updateOrder($order, $validated, auth()->user());
        return new OrderResource($this->withDetails($order));

    } catch (ValidationException $e) {
        return response()->json([
            'message' => $e->errors()['order'][0],
        ], 422);
    }    }

    // POST /orders/{order}/cancel, and the older DELETE /orders/{order} (no settlement sent).
    public function cancel(CancelOrderRequest $request, Order $order)
    {
        $this->authorize('delete', $order);

        if ($order->tenant_id != auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }

        if ($order->trashed()) {
            return response()->json(['message' => __('messages.order_already_cancelled')], 422);
        }

        $this->order->cancelOrder($order, auth()->user(), $request->validated()['settlement'] ?? null);

        return response()->json(['message' => __('messages.order_cancelled')], 200);
    }

    // Informational only: the cancel recalculates everything under its locks.
    public function cancellation(Order $order)
    {
        $this->authorize('delete', $order);

        if ($order->tenant_id != auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }

        $summary = $this->ledger->cancellationSummary($order->load('payments', 'customer'));

        return response()->json(['data' => $summary]);
    }



    // D32: a created invoice is final — no line quantity or price changes.
    public function updateItem(Request $request, Order $order, OrderItem $item){
        $this->authorize('update', $order);

        if ($order->tenant_id != auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }

        if ($item->order_id !== $order->id) {
            return response()->json(['message' => __('messages.order_item_mismatch')], 404);
        }

        return response()->json(['message' => __('messages.order_is_final')], 422);
    }

    // D32: a created invoice is final — more products need a new invoice.
    public function addItem(Request $request, Order $order){
        $this->authorize('update', $order);

        if ($order->tenant_id != auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }

        return response()->json(['message' => __('messages.order_is_final')], 422);
    }
    
}