<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\LookupRequest;
use App\Http\Requests\StoreSupplierRequest;
use App\Http\Requests\UpdateSupplierRequest;
use App\Models\Supplier;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SupplierPayment;
use App\Http\Resources\SupplierResource;
use App\Http\Resources\SupplierLookupResource;
use App\Http\Resources\PurchaseOrderResource; 
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Services\LedgerService;
use App\Http\Resources\SupplierProductResource;
use App\Http\Resources\SupplierRefundResource;
use App\Http\Resources\SupplierReturnResource;

class SupplierController extends Controller
{
    public function __construct(protected LedgerService $ledgerService) {}

    public function index(Request $request)
{
    $this->authorize('viewAny', Supplier::class);

    $user = auth()->user();

    $query = Supplier::where('tenant_id', $user->tenant_id)
        ->when($request->search, fn ($q) => $q->where(fn ($q) => $q
            ->where('name', 'like', "%$request->search%")
            ->orWhere('phone', 'like', "%$request->search%")
            ->orWhere('code', 'like', "%$request->search%")
            ->orWhere('area', 'like', "%$request->search%")
        ))
        ->orderBySearchMatch($request->search)
        ->orderByRaw("CASE WHEN code LIKE 'S-%' THEN 0 ELSE 1 END ASC")
        ->orderByRaw("CAST(SUBSTRING(code, 3) AS UNSIGNED) ASC");

    $supplierIds = (clone $query)->pluck('id')->toArray();

    $balances = $this->ledgerService->getBalancesForSuppliers($user->tenant_id, $supplierIds);

    $totalOwed = round(array_sum(array_filter($balances, fn ($balance) => $balance > 0)), 2);

    $perPage = $request->per_page === 'all' ? max(count($supplierIds), 1) : 20;

    $suppliers = $query->paginate($perPage);

    $suppliers->getCollection()->transform(function ($supplier) use ($balances) {
        $supplier->balance = $balances[$supplier->id] ?? 0;
        return $supplier;
    });

    return response()->json([
        // Adding resolve to convert the resource into array
        'data' => SupplierResource::collection($suppliers)->resolve(),
        'meta' => [
            'current_page' => $suppliers->currentPage(),
            'last_page'    => $suppliers->lastPage(),
            'total'        => $suppliers->total(),
        ],
        'stats' => [
            'total_suppliers' => $suppliers->total(),
            'total_owed'      => $totalOwed,
        ],
    ]);
}

    // Pickers search here a page at a time; no balances, so typing stays cheap.
    public function lookup(LookupRequest $request)
    {
        $this->authorize('viewAny', Supplier::class);

        $search = $request->validated('search');

        $suppliers = Supplier::where('tenant_id', auth()->user()->tenant_id)
            ->when($search, fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('code', 'like', "%{$search}%")
                ->orWhere('area', 'like', "%{$search}%")
            ))
            ->orderBySearchMatch($search)
            ->orderByRaw("CASE WHEN code LIKE 'S-%' THEN 0 ELSE 1 END ASC")
            ->orderByRaw("CAST(SUBSTRING(code, 3) AS UNSIGNED) ASC")
            ->orderBy('id')
            ->paginate(20, ['id', 'code', 'name', 'phone', 'area']);

        return response()->json([
            'data' => SupplierLookupResource::collection($suppliers)->resolve(),
            'meta' => [
                'current_page' => $suppliers->currentPage(),
                'last_page'    => $suppliers->lastPage(),
                'total'        => $suppliers->total(),
            ],
        ]);
    }

    public function store(StoreSupplierRequest $request)
    {
        $this->authorize('create', Supplier::class);
        $user      = auth()->user();
        $validated = $request->validated();

        $supplier = Supplier::create([
            'tenant_id' => $user->tenant_id,
            'code'      => $validated['code'] ?? $this->generateSupplierCode($user->tenant_id),
            'name'      => $validated['name'],
            'phone'     => $validated['phone'] ?? null,
            'email'     => $validated['email'] ?? null,
            'address'   => $validated['address'] ?? null,
            'area'      => $validated['area'] ?? null,
            'notes'     => $validated['notes'] ?? null,
        ]);

        return (new SupplierResource($supplier))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Supplier $supplier)
    {
        $this->authorize('view', $supplier);
        if ($supplier->tenant_id !== auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }
        return new SupplierResource($supplier);
    }

    public function update(UpdateSupplierRequest $request, Supplier $supplier)
    {
        $this->authorize('update', $supplier);
        if ($supplier->tenant_id !== auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }
        $supplier->update($request->validated());
        return new SupplierResource($supplier);
    }

    public function destroy(Supplier $supplier)
    {
        $this->authorize('delete', $supplier);
        if ($supplier->tenant_id !== auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }
        try{
            DB::transaction(fn () => $supplier->delete());
            return response()->json(['message' => __('messages.supplier_deleted')]);
        }catch(ValidationException $e){
            return response()->json(['message' => $e->errors()['supplier'][0]],422);    
        }
    }

  private function generateSupplierCode(int $tenantId): string
{
    $last = Supplier::where('tenant_id', $tenantId)
        ->whereNotNull('code')
        ->where('code', 'like', 'S-%')
        ->orderByRaw('CAST(SUBSTRING(code, 3) AS UNSIGNED) DESC')
        ->value('code');

    $lastNumber = $last ? (int) substr($last, 2) : 0;
    $next = str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);

    return "S-{$next}";
}

    public function summary(Supplier $supplier)
{
    $this->authorize('view', $supplier);

    $tenantId = auth()->user()->tenant_id;
    $ledger   = app(LedgerService::class);

    $products = $supplier->products()->with('inventories')->get();

    $productsResource = SupplierProductResource::collection($products);

    $totalStock = $products->sum(fn($p) => $p->inventories->sum('quantity'));

    $payments = SupplierPayment::where('tenant_id', $tenantId)
        ->where('supplier_id', $supplier->id)
        ->with('purchaseOrder:id,invoice_number')
        ->orderByDesc('paid_at')
        ->get()
        ->map(fn($p) => [
            'id'                => $p->id,
            'amount'            => $p->amount,
            'method'            => $p->method,
            'paid_at'           => $p->paid_at,
            'invoice_number'    => $p->purchaseOrder?->invoice_number ?? '—',
            'purchase_order_id' => $p->purchase_order_id,
        ]);

    $lost = $ledger->purchasesLostToCorrections($tenantId, $supplier->id);

    $purchaseOrders = $supplier->purchaseOrders()
        ->with(['supplier', 'items.product', 'items.warehouse', 'supplierPayments'])
        ->orderByDesc('created_at')
        ->get()
        ->each(function (PurchaseOrder $order) use ($lost) {
            $total = (float) $order->total;
            $paid  = round((float) $order->supplierPayments->sum('amount'), 2);

            $order->setAttribute('unpaid_after_correction', $paid < $total && round($paid + ($lost[$order->id] ?? 0), 2) >= $total);
        });

    return response()->json([
        'supplier_id'     => $supplier->id,
        'supplier_name'   => $supplier->name,
        'balance'         => $ledger->getSupplierBalance($tenantId, $supplier->id),
        'available_credit' => $ledger->supplierAvailableCredit($tenantId, $supplier->id),
        'purchase_orders' => PurchaseOrderResource::collection($purchaseOrders),
        'total_products' => $productsResource->count(),
        'total_stock' => $totalStock,
        'products' => $productsResource,
        'payments' => $payments,
        'returns'  => SupplierReturnResource::collection(
            $supplier->supplierReturns()->with('purchaseOrder:id,invoice_number')->orderByDesc('id')->get()
        ),
        'refunds'  => SupplierRefundResource::collection($supplier->supplierRefunds()->orderByDesc('id')->get()),
    ]);
}


    public function products(Supplier $supplier)
{
    $this->authorize('view', $supplier);

    if ($supplier->tenant_id !== auth()->user()->tenant_id) {
        return response()->json(['message' => __('messages.unauthorized')], 403);
    }

    $products = $supplier->products()->with('inventories')->get();

    $productsResource = SupplierProductResource::collection($products);

    $totalStock = $products->sum(fn($p) => $p->inventories->sum('quantity'));


    return response()->json([
        'data' => [
            'products' => $productsResource,
            'total_products' => $productsResource->count(),
            'total_stock' => $totalStock,
        ]
    ]);
}
}