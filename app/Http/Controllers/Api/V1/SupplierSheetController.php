<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListCashSheetsRequest;
use App\Http\Requests\SupplierSheetRequest;
use App\Http\Resources\SupplierSheetResource;
use App\Models\SupplierSheet;
use App\Services\SupplierSheetService;
use App\Support\LocalDateRange;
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

    public function index(ListCashSheetsRequest $request): JsonResponse
    {
        $this->authorize('viewAny', SupplierSheet::class);

        $sheets = SupplierSheet::query()
            ->tap(fn ($q) => LocalDateRange::applyCalendarDate($q, $request, 'sheet_date', LocalDateRange::businessTimezone()))
            ->with('user:id,name')
            ->withCount('lines')
            ->orderByDesc('sheet_date')
            ->orderByDesc('id')
            ->paginate(10);

        return response()->json([
            'data' => SupplierSheetResource::collection($sheets)->resolve(),
            'meta' => [
                'current_page' => $sheets->currentPage(),
                'last_page'    => $sheets->lastPage(),
                'total'        => $sheets->total(),
            ],
        ]);
    }

    public function show(SupplierSheet $supplierSheet): SupplierSheetResource
    {
        $this->authorize('view', $supplierSheet);

        return new SupplierSheetResource($supplierSheet->load(self::DETAILS));
    }

    public function store(SupplierSheetRequest $request): JsonResponse
    {
        $sheet = $this->sheets->create($request->validated(), $request->user());

        return (new SupplierSheetResource($sheet->load(self::DETAILS)))->response()->setStatusCode(201);
    }
}
