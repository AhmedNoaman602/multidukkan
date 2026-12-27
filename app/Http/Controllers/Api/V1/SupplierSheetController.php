<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SupplierSheetRequest;
use App\Http\Resources\SupplierSheetResource;
use App\Services\SupplierSheetService;
use Illuminate\Http\JsonResponse;

class SupplierSheetController extends Controller
{
    private const DETAILS = [
        'user:id,name',
        'lines.receipt.supplier:id,name',
        'lines.receipt.payments.purchaseOrder:id,invoice_number',
        'lines.receipt.replaces',
        'lines.receipt.user:id,name',
    ];

    public function __construct(protected SupplierSheetService $sheets) {}

    public function store(SupplierSheetRequest $request): JsonResponse
    {
        $sheet = $this->sheets->create($request->validated(), $request->user());

        return (new SupplierSheetResource($sheet->load(self::DETAILS)))->response()->setStatusCode(201);
    }
}
