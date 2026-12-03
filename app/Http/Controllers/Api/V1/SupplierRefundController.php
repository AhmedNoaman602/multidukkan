<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReverseSupplierRefundRequest;
use App\Http\Requests\StoreSupplierRefundRequest;
use App\Http\Resources\SupplierRefundResource;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierRefund;
use App\Services\LedgerService;
use App\Services\SupplierPaymentService;

class SupplierRefundController extends Controller
{
    public function __construct(
        protected SupplierPaymentService $supplierPayments,
        protected LedgerService $ledger,
    ) {}

    public function store(StoreSupplierRefundRequest $request, Supplier $supplier)
    {
        $this->authorize('create', SupplierPayment::class);

        $refund = $this->supplierPayments->receiveRefund($supplier, $request->validated(), $request->user());

        return (new SupplierRefundResource($refund))
            ->additional(['balance' => $this->ledger->getSupplierBalance($refund->tenant_id, $refund->supplier_id)])
            ->response()
            ->setStatusCode(201);
    }

    public function reverse(ReverseSupplierRefundRequest $request, SupplierRefund $supplierRefund)
    {
        $this->authorize('create', SupplierPayment::class);

        $refund = $this->supplierPayments->reverseRefund($supplierRefund, $request->validated('reason'), $request->user());

        return (new SupplierRefundResource($refund))
            ->additional(['balance' => $this->ledger->getSupplierBalance($refund->tenant_id, $refund->supplier_id)]);
    }
}
