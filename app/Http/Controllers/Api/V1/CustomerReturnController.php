<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCustomerReturnRequest;
use App\Http\Resources\CustomerReturnPreviewResource;
use App\Http\Resources\CustomerReturnResource;
use App\Models\CustomerReturn;
use App\Models\Order;
use App\Services\CustomerReturnService;

class CustomerReturnController extends Controller
{
    public function __construct(protected CustomerReturnService $returns) {}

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
