<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CashSheetRequest;
use App\Http\Requests\ListCashSheetsRequest;
use App\Http\Resources\CashSheetResource;
use App\Models\CashSheet;
use App\Models\Payment;
use App\Services\CashSheetService;
use App\Support\LocalDateRange;

class CashSheetController extends Controller
{
    public function __construct(protected CashSheetService $sheets) {}

    public function index(ListCashSheetsRequest $request)
    {
        $this->authorize('viewAny', CashSheet::class);

        $user = auth()->user();

        $sheets = CashSheet::query()
            ->when($user->store_id, fn ($q) => $q->where('store_id', $user->store_id))
            ->tap(fn ($q) => LocalDateRange::applyCalendarDate($q, $request, 'sheet_date', LocalDateRange::businessTimezone()))
            ->with('user:id,name')
            ->withCount('lines')
            ->orderByDesc('sheet_date')
            ->orderByDesc('id')
            ->paginate(10);

        return response()->json([
            'data' => CashSheetResource::collection($sheets)->resolve(),
            'meta' => [
                'current_page' => $sheets->currentPage(),
                'last_page'    => $sheets->lastPage(),
                'total'        => $sheets->total(),
            ],
        ]);
    }

    public function show(CashSheet $cashSheet)
    {
        $this->authorize('view', $cashSheet);

        return new CashSheetResource($cashSheet->load([
            'user:id,name',
            'lines.customer:id,name',
            'lines.payments.order:id,invoice_number,deleted_at',
            'lines.receipt.payments.order:id,invoice_number,deleted_at',
            'lines.receipt.replaces',
            'lines.receipt.user:id,name,role',
        ]));
    }

    public function store(CashSheetRequest $request)
    {
        $this->authorize('create', Payment::class);

        $sheet = $this->sheets->create($request->validated(), auth()->user());

        return (new CashSheetResource($sheet))->response()->setStatusCode(201);
    }
}
