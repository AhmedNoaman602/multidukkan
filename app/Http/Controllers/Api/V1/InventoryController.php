<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreInventoryRequest;
use App\Http\Requests\UpdateInventoryRequest;
use App\Http\Resources\InventoryResource;
use App\Models\Inventory;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use App\Services\InventoryService;
use App\Http\Requests\AdjustInventoryRequest;
use App\Http\Requests\StockAvailabilityRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    public function __construct(private InventoryService $inventoryService){}
public function index(Request $request)
{
    $this->authorize('viewAny', Inventory::class);

    $user = auth()->user();

    $query = Inventory::where('tenant_id', $user->tenant_id)
        ->when($user->store_id, function ($q) use ($user) {
            $q->whereHas('warehouse', fn($w) => $w->where('store_id', $user->store_id));
        })
        ->when($request->boolean('low_stock'), fn($q) => $q->where('quantity', '<=', DB::raw('threshold')))
        ->when($request->search, function ($q) use ($request) {
            $q->where(function ($q) use ($request) {
                $q->whereHas('product', fn($p) =>
                    $p->where('name', 'like', "%$request->search%"))
                  ->orWhereHas('warehouse', fn($w) =>
                    $w->where('name', 'like', "%$request->search%"));
            });
        })
        ->when($request->warehouse_id, fn($q) =>
            $q->where('warehouse_id', $request->warehouse_id)
        )
        ->when($request->integer('store_id'), fn ($q, $storeId) =>
            $q->whereHas('warehouse', fn ($w) => $w->where('store_id', $storeId))
        )
        ->with(['warehouse.store', 'product'])
        ->orderByRaw('(select name from products where products.id = inventory.product_id)')
        ->orderByRaw('(select type from warehouses where warehouses.id = inventory.warehouse_id) = ? desc', [Warehouse::TYPE_SHELF])
        ->orderBy('inventory.id');

    if ($request->per_page === 'all') {
        return response()->json([
            'data' => InventoryResource::collection($query->get())->resolve(),
        ]);
    }

    $inventory = $query->paginate(15);

    return response()->json([
        'data' => InventoryResource::collection($inventory)->resolve(),
        'meta' => [
            'current_page' => $inventory->currentPage(),
            'last_page'    => $inventory->lastPage(),
            'total'        => $inventory->total(),
        ],
    ]);
}
    // Shelf vs storage stock for the order screens. Display only: the sale re-checks under lock.
    public function availability(StockAvailabilityRequest $request)
    {
        $this->authorize('viewAny', Inventory::class);

        $user = auth()->user();
        $data = $request->validated();

        return response()->json([
            'data' => $this->inventoryService->storeAvailability(
                $user->store_id ?? (int) $data['store_id'],
                $data['product_ids']
            ),
        ]);
    }

    public function show(Inventory $inventory)
    {
        $this->authorize('view', $inventory);
        
        if($inventory->tenant_id !== auth()->user()->tenant_id){
            return response()->json(['message' => __('messages.unauthorized')] , 403);
        }
        return new InventoryResource($inventory);
    }
    public function store(StoreInventoryRequest $request)
    {
        $this->authorize('create', Inventory::class);
        
        $user = auth()->user();
        $inventory = $this->inventoryService->setStock(
            (int) $request->product_id,
            (int) $request->warehouse_id,
            $user->tenant_id,
            (int) $request->quantity,
            $request->threshold ?? 0,
            $user->id,
            __('messages.stock_note_initial_stock')
        );

        return (new InventoryResource($inventory))
            ->response()
            ->setStatusCode(201);
    }
    public function update(UpdateInventoryRequest $request, Inventory $inventory)
    {
        $this->authorize('update', $inventory);
        
        if ($inventory->tenant_id !== auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }
        $inventory->update($request->validated());
        return new InventoryResource($inventory);
    }

    public function adjust(AdjustInventoryRequest $request, Inventory $inventory)
    {
        $this->authorize('adjust', $inventory);
        
        $user = auth()->user();
        if ($inventory->tenant_id !== $user->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }
        
       try {
        $this->inventoryService->adjustStock(
            $inventory->product_id,
            $inventory->warehouse_id,
            $request->quantity,
            $request->direction,
            $request->unit_type ?? 'base',
            $user->id,
            $request->notes
        );
    } catch (ValidationException $e) {
        return response()->json([
            'message' => __('messages.validation_error'),
            'errors' => $e->errors(),
        ], 422);
    }
        return new InventoryResource($inventory->fresh());
    }
}
