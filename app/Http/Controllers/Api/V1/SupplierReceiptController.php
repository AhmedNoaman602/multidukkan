<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSupplierReceiptRequest;
use App\Http\Resources\SupplierReceiptResource;
use App\Models\SupplierReceipt;
use App\Services\SupplierPaymentService;
use Illuminate\Http\JsonResponse;

class SupplierReceiptController extends Controller
{
    private const DETAILS = [
        'payments.purchaseOrder:id,invoice_number',
        'replaces',
        'user:id,name',
    ];

    public function __construct(protected SupplierPaymentService $supplierPayments) {}

    public function update(UpdateSupplierReceiptRequest $request, SupplierReceipt $supplierReceipt): JsonResponse
    {
        $this->authorize('update', $supplierReceipt);

        $receipt = $this->supplierPayments->editReceipt($supplierReceipt, $request->validated(), $request->user());

        return (new SupplierReceiptResource($receipt->load(self::DETAILS)))
            ->additional(['message' => __('messages.payment_adjusted')])
            ->response()
            ->setStatusCode(200);
    }
}
