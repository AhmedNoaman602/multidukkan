<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CashSheetRequest;
use App\Http\Resources\CashSheetResource;
use App\Models\Payment;
use App\Services\CashSheetService;

class CashSheetController extends Controller
{
    public function __construct(protected CashSheetService $sheets) {}

    public function store(CashSheetRequest $request)
    {
        $this->authorize('create', Payment::class);

        $sheet = $this->sheets->create($request->validated(), auth()->user());

        return (new CashSheetResource($sheet))->response()->setStatusCode(201);
    }
}
