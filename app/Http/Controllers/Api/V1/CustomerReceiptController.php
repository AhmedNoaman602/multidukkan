<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateReceiptRequest;
use App\Http\Resources\CustomerReceiptResource;
use App\Models\CustomerReceipt;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;

class CustomerReceiptController extends Controller
{
    public function __construct(protected PaymentService $payments) {}

    public function update(UpdateReceiptRequest $request, CustomerReceipt $receipt): JsonResponse
    {
        $this->authorize('update', $receipt);

        $receipt = $this->payments->editReceipt($receipt, $request->validated(), $request->user());

        return (new CustomerReceiptResource($receipt->load('payments.order')))
            ->additional(['message' => __('messages.payment_adjusted')])
            ->response()
            ->setStatusCode(200);
    }
}
