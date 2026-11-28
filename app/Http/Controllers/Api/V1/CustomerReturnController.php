<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListCustomerReturnsRequest;
use App\Http\Requests\StoreCustomerReturnRequest;
use App\Http\Resources\CustomerReturnPreviewResource;
use App\Http\Resources\CustomerReturnResource;
use App\Http\Resources\InvoiceReturnsResource;
use App\Models\CustomerReturn;
use App\Models\Order;
use App\Services\CustomerReturnService;
use App\Support\LocalDateRange;

class CustomerReturnController extends Controller
{
    public function __construct(protected CustomerReturnService $returns) {}

    public function index(ListCustomerReturnsRequest $request)
    {
        $this->authorize('viewAny', CustomerReturn::class);

        $user    = $request->user();
        $filters = $request->validated();

        $filtered = fn () => CustomerReturn::where('tenant_id', $user->tenant_id)
            ->when($user->store_id, fn ($q) => $q->where('store_id', $user->store_id))
            ->when(! $user->store_id && ! empty($filters['store_id']), fn ($q) => $q->where('store_id', $filters['store_id']))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($w) => $w
                ->where('return_number', 'like', "%{$search}%")
                ->orWhereHas('order', fn ($o) => $o->withTrashed()->where('invoice_number', 'like', "%{$search}%"))
                ->orWhereHas('customer', fn ($c) => $c->withTrashed()->where('name', 'like', "%{$search}%"))))
            ->tap(fn ($q) => LocalDateRange::applyCalendarDate($q, $request, 'return_date', LocalDateRange::businessTimezone()));

        $invoices = $filtered()
            ->select('order_id')
            ->selectRaw('MAX(id) as latest_return_id')
            ->groupBy('order_id')
            ->orderByDesc('latest_return_id')
            ->paginate(20);

        $returnsByInvoice = $filtered()
            ->whereIn('order_id', $invoices->pluck('order_id'))
            ->with(['items.orderItem:id,product_name,unit_name', 'creator:id,name'])
            ->orderByDesc('id')
            ->get()
            ->groupBy('order_id');

        $orders = Order::withTrashed()
            ->whereIn('id', $invoices->pluck('order_id'))
            ->with(['customer' => fn ($c) => $c->withTrashed()->select('id', 'name')])
            ->get(['id', 'invoice_number', 'customer_id'])
            ->keyBy('id');

        $rows = $invoices->getCollection()->map(fn ($invoice) => [
            'order'   => $orders->get($invoice->order_id),
            'returns' => $returnsByInvoice->get($invoice->order_id, collect()),
        ]);

        $totals = $filtered()
            ->where('status', CustomerReturn::STATUS_POSTED)
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(total_value), 0) as total_value, COALESCE(SUM(offset_amount), 0) as offset_amount,
                COALESCE(SUM(cash_amount), 0) as cash_amount, COALESCE(SUM(credit_amount), 0) as credit_amount')
            ->first();
        $money = fn ($amount) => number_format((float) $amount, 2, '.', '');

        return response()->json([
            'data' => InvoiceReturnsResource::collection($rows)->resolve(),
            'meta' => [
                'current_page' => $invoices->currentPage(),
                'last_page'    => $invoices->lastPage(),
                'total'        => $invoices->total(),
            ],
            'totals' => [
                'count'         => (int) $totals->count,
                'total_value'   => $money($totals->total_value),
                'offset_amount' => $money($totals->offset_amount),
                'cash_amount'   => $money($totals->cash_amount),
                'credit_amount' => $money($totals->credit_amount),
            ],
            'years' => CustomerReturn::where('tenant_id', $user->tenant_id)
                ->when($user->store_id, fn ($q) => $q->where('store_id', $user->store_id))
                ->selectRaw('DISTINCT substr(return_date, 1, 4) as year')
                ->orderByDesc('year')
                ->pluck('year')
                ->map(fn ($year) => (int) $year)
                ->values(),
        ]);
    }

    public function store(StoreCustomerReturnRequest $request, Order $order)
    {
        $this->authorize('create', [CustomerReturn::class, $order]);

        $return = $this->returns->create($order, $request->validated(), $request->user());

        return (new CustomerReturnResource($return->load('items.orderItem', 'order', 'customer', 'creator')))
            ->response()
            ->setStatusCode(201);
    }

    public function preview(StoreCustomerReturnRequest $request, Order $order)
    {
        $this->authorize('create', [CustomerReturn::class, $order]);

        return new CustomerReturnPreviewResource($this->returns->preview($order, $request->validated(), $request->user()));
    }
}
