<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSupplierReturnRequest;
use App\Http\Resources\SupplierReturnPreviewResource;
use App\Http\Resources\SupplierReturnResource;
use App\Models\PurchaseOrder;
use App\Models\SupplierReturn;
use App\Services\SupplierReturnService;

class SupplierReturnController extends Controller
{
    public function __construct(protected SupplierReturnService $supplierReturns) {}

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

        return new SupplierReturnResource($supplierReturn->load('items.product', 'purchaseOrder'));
    }
}
