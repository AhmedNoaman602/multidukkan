<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListSupplierReturnsRequest;
use App\Http\Requests\StoreSupplierReturnRequest;
use App\Http\Resources\SupplierReturnPreviewResource;
use App\Http\Resources\SupplierReturnResource;
use App\Models\PurchaseOrder;
use App\Models\SupplierReturn;
use App\Services\SupplierReturnService;
use App\Support\LocalDateRange;

class SupplierReturnController extends Controller
{
    public function __construct(protected SupplierReturnService $supplierReturns) {}

    public function index(ListSupplierReturnsRequest $request)
    {
        $this->authorize('viewAny', PurchaseOrder::class);

        $tenantId = $request->user()->tenant_id;
        $filters  = $request->validated();

        $filtered = fn () => SupplierReturn::where('tenant_id', $tenantId)
            ->when($filters['supplier_id'] ?? null, fn ($q, $supplierId) => $q->where('supplier_id', $supplierId))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($w) => $w
                ->where('return_number', 'like', "%{$search}%")
                ->orWhereHas('purchaseOrder', fn ($o) => $o->where('invoice_number', 'like', "%{$search}%"))
                ->orWhereHas('supplier', fn ($s) => $s->withTrashed()->where('name', 'like', "%{$search}%"))
                ->orWhereHas('items.product', fn ($p) => $p->where('name', 'like', "%{$search}%"))))
            ->tap(fn ($q) => LocalDateRange::applyCalendarDate($q, $request, 'return_date', LocalDateRange::businessTimezone()));

        $returns = $filtered()
            ->with($this->details())
            ->orderByDesc('id')
            ->paginate(20);

        $totals = $filtered()
            ->where('status', SupplierReturn::STATUS_POSTED)
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(total_value), 0) as total_value, COALESCE(SUM(offset_amount), 0) as offset_amount,
                COALESCE(SUM(cash_amount), 0) as cash_amount, COALESCE(SUM(credit_amount), 0) as credit_amount')
            ->first();
        $money = fn ($amount) => number_format((float) $amount, 2, '.', '');

        return response()->json([
            'data' => SupplierReturnResource::collection($returns->getCollection())->resolve(),
            'meta' => [
                'current_page' => $returns->currentPage(),
                'last_page'    => $returns->lastPage(),
                'total'        => $returns->total(),
            ],
            'totals' => [
                'count'         => (int) $totals->count,
                'total_value'   => $money($totals->total_value),
                'offset_amount' => $money($totals->offset_amount),
                'cash_amount'   => $money($totals->cash_amount),
                'credit_amount' => $money($totals->credit_amount),
            ],
            'years' => SupplierReturn::where('tenant_id', $tenantId)
                ->selectRaw('DISTINCT substr(return_date, 1, 4) as year')
                ->orderByDesc('year')
                ->pluck('year')
                ->map(fn ($year) => (int) $year)
                ->values(),
        ]);
    }

    public function store(StoreSupplierReturnRequest $request, PurchaseOrder $purchaseOrder)
    {
        $this->authorize('create', PurchaseOrder::class);

        $return = $this->supplierReturns->create($purchaseOrder, $request->validated(), $request->user());

        return (new SupplierReturnResource($return->load('items.product', 'purchaseOrder')))
            ->response()
            ->setStatusCode(201);
    }

    public function preview(StoreSupplierReturnRequest $request, PurchaseOrder $purchaseOrder)
    {
        $this->authorize('create', PurchaseOrder::class);

        return new SupplierReturnPreviewResource($this->supplierReturns->preview($purchaseOrder, $request->validated()));
    }

    public function options(PurchaseOrder $purchaseOrder)
    {
        $this->authorize('create', PurchaseOrder::class);

        return response()->json(['data' => $this->supplierReturns->options($purchaseOrder)]);
    }

    public function show(SupplierReturn $supplierReturn)
    {
        $this->authorize('viewAny', PurchaseOrder::class);

        return new SupplierReturnResource($supplierReturn->load([
            ...$this->details(),
            'items.warehouse:id,name',
            'offsets.purchaseOrder' => fn ($q) => $q->withTrashed()->select('id', 'invoice_number'),
        ]));
    }

    /** @return array<int|string, mixed> */
    private function details(): array
    {
        return [
            'supplier' => fn ($q) => $q->withTrashed()->select('id', 'name', 'phone'),
            'purchaseOrder:id,invoice_number',
            'items.product:id,name,unit',
            'items.purchaseOrderItem' => fn ($q) => $q->withTrashed()->select('id', 'unit_name'),
            'creator:id,name',
        ];
    }
}
