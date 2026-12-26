<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListReceiptsRequest;
use App\Http\Requests\UpdateReceiptRequest;
use App\Http\Resources\CustomerReceiptResource;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;

class CustomerReceiptController extends Controller
{
    private const DETAILS = [
        'payments.order:id,invoice_number,deleted_at',
        'cashSheetLine.cashSheet',
        'replaces',
        'user:id,name,role',
    ];

    public function __construct(protected PaymentService $payments) {}

    public function index(ListReceiptsRequest $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);

        $search = $request->validated('search');
        $amount = strtr($search ?? '', [',' => '', '٬' => '', '٫' => '.']);

        $receipts = CustomerReceipt::where('customer_id', $customer->id)
            ->when(filled($search), fn ($q) => $q->where(fn ($w) => $w
                ->where('payment_reference', 'like', "%{$search}%")
                ->orWhereHas('payments.order', fn ($o) => $o->where('invoice_number', 'like', "%{$search}%"))
                ->when(is_numeric($amount), fn ($a) => $a->orWhere('amount', $amount))))
            ->with(self::DETAILS)
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(10);

        return response()->json([
            'data' => CustomerReceiptResource::collection($receipts)->resolve(),
            'meta' => [
                'current_page' => $receipts->currentPage(),
                'last_page'    => $receipts->lastPage(),
                'total'        => $receipts->total(),
            ],
        ]);
    }

    public function update(UpdateReceiptRequest $request, CustomerReceipt $receipt): JsonResponse
    {
        $this->authorize('update', $receipt);

        $receipt = $this->payments->editReceipt($receipt, $request->validated(), $request->user());

        return (new CustomerReceiptResource($receipt->load(self::DETAILS)))
            ->additional(['message' => __('messages.payment_adjusted')])
            ->response()
            ->setStatusCode(200);
    }
}
