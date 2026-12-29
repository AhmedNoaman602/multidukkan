<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListReceiptsRequest;
use App\Http\Requests\UpdateSupplierReceiptRequest;
use App\Http\Resources\SupplierReceiptResource;
use App\Models\Supplier;
use App\Models\SupplierReceipt;
use App\Services\SupplierPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupplierReceiptController extends Controller
{
    public function __construct(protected SupplierPaymentService $supplierPayments) {}

    public function index(ListReceiptsRequest $request, Supplier $supplier): JsonResponse
    {
        $this->authorize('view', $supplier);

        $search   = $request->validated('search');
        $amount   = strtr($search ?? '', [',' => '', '٬' => '', '٫' => '.']);
        $byNumber = fn ($purchase) => $purchase->withTrashed()->where('invoice_number', 'like', "%{$search}%");

        $receipts = SupplierReceipt::where('supplier_id', $supplier->id)
            ->when(filled($search), fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('payments.purchaseOrder', $byNumber)
                ->orWhereHas('cancelledPayments.purchaseOrder', $byNumber)
                ->when(is_numeric($amount), fn ($a) => $a->orWhere('amount', $amount))))
            ->with($this->details())
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(10);

        return response()->json([
            'data' => SupplierReceiptResource::collection($receipts)->resolve(),
            'meta' => [
                'current_page' => $receipts->currentPage(),
                'last_page'    => $receipts->lastPage(),
                'total'        => $receipts->total(),
            ],
        ]);
    }

    public function update(UpdateSupplierReceiptRequest $request, SupplierReceipt $supplierReceipt): JsonResponse
    {
        $this->authorize('update', $supplierReceipt);

        $receipt = $this->supplierPayments->editReceipt($supplierReceipt, $request->validated(), $request->user());

        return (new SupplierReceiptResource($receipt->load($this->details())))
            ->additional(['message' => __('messages.payment_adjusted')])
            ->response()
            ->setStatusCode(200);
    }

    public function destroy(Request $request, SupplierReceipt $supplierReceipt): JsonResponse
    {
        $this->authorize('delete', $supplierReceipt);

        $receipt = $this->supplierPayments->cancelReceipt($supplierReceipt, $request->user());

        return (new SupplierReceiptResource($receipt->load($this->details())))
            ->additional(['message' => __('messages.supplier_payment_cancelled')])
            ->response()
            ->setStatusCode(200);
    }

    /** A purchase can be cancelled once its payments are, and its number must still show. */
    private function details(): array
    {
        return [
            'payments.purchaseOrder:id,invoice_number',
            'cancelledPayments.purchaseOrder' => fn ($purchase) => $purchase->withTrashed()->select('id', 'invoice_number'),
            'sheetLine.sheet:id,sheet_date',
            'replaces',
            'user:id,name',
        ];
    }
}
