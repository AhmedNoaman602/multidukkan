<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Customer;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\CustomerLookupResource;
use App\Services\LedgerService;
use App\Http\Requests\LookupRequest;
use App\Http\Requests\RefundCustomerRequest;
use App\Http\Requests\StoreCustomerRequest;
use App\Http\Requests\UpdateCustomerRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class CustomerController extends Controller
{
    /**
     * Display a listing of the resource.
     */

    public function __construct(protected LedgerService $ledgerService) {}

 public function index(Request $request)
{
    $this->authorize('viewAny', Customer::class);

    $user = auth()->user();

    $query = Customer::where('tenant_id', $user->tenant_id)
        ->where('is_walk_in', false)
        ->when($request->search, fn($q) => $q
            ->where(function ($q) use ($request) {
                $q->where('name', 'like', "%{$request->search}%")
                  ->orWhere('phone', 'like', "%{$request->search}%")
                  ->orWhere('code', 'like', "%{$request->search}%")
                  ->orWhere('area', 'like', "%{$request->search}%");
            })
        )
        ->orderBySearchMatch($request->search)
        ->orderByRaw("CASE WHEN code LIKE 'C-%' THEN 0 ELSE 1 END ASC")
        ->orderByRaw("CAST(SUBSTRING(code, 3) AS UNSIGNED) ASC");

   
    $allFilteredIds = (clone $query)->pluck('id')->toArray();
    $allBalances = $this->ledgerService->getBalancesForCustomers($user->tenant_id, $allFilteredIds);
    $totalOutstanding = array_sum(array_filter($allBalances, fn($balance) => $balance > 0));

    $customers = $query->paginate(15);

   $customers->getCollection()->transform(function ($customer) use ($allBalances) {
    $customer->balance = $allBalances[$customer->id] ?? 0;
    return $customer;
});

    return response()->json([
        'data' => CustomerResource::collection($customers)->resolve(),
        'meta' => [
            'current_page' => $customers->currentPage(),
            'last_page'    => $customers->lastPage(),
            'total'        => $customers->total(),
        ],
        'stats' => [
            'total_customers'   => $customers->total(),
            'total_outstanding' => round($totalOutstanding,2),
        ],
    ]);
}

    // Pickers search here a page at a time (MUL2-53); no balances, so typing stays cheap.
    public function lookup(LookupRequest $request)
    {
        $this->authorize('viewAny', Customer::class);

        $search = $request->validated('search');

        $customers = Customer::where('tenant_id', auth()->user()->tenant_id)
            ->where('is_walk_in', false)
            ->when($search, fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('code', 'like', "%{$search}%")
                ->orWhere('area', 'like', "%{$search}%")
            ))
            ->orderBySearchMatch($search)
            ->orderByRaw("CASE WHEN code LIKE 'C-%' THEN 0 ELSE 1 END ASC")
            ->orderByRaw("CAST(SUBSTRING(code, 3) AS UNSIGNED) ASC")
            ->orderBy('id')
            ->paginate(20, ['id', 'code', 'name', 'phone', 'area', 'price_tier']);

        return response()->json([
            'data' => CustomerLookupResource::collection($customers)->resolve(),
            'meta' => [
                'current_page' => $customers->currentPage(),
                'last_page'    => $customers->lastPage(),
                'total'        => $customers->total(),
            ],
        ]);
    }

    private function generateCustomerCode(int $tenantId): string
{
    $last = Customer::where('tenant_id', $tenantId)
        ->whereNotNull('code')
        ->where('code', 'like', 'C-%')
        ->orderByRaw('CAST(SUBSTRING(code, 3) AS UNSIGNED) DESC')
        ->value('code');

    $lastNumber = $last ? (int) substr($last, 2) : 0;
    $next = str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);

    return "C-{$next}";
}

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreCustomerRequest $request)
    {
        $this->authorize('create', Customer::class);

        $user = auth()->user();

        $validated = $request->validated();

        $customer = Customer::create([
            'tenant_id'           => $user->tenant_id,
            'created_by_store_id' => $user->store_id,
            'name'                => $validated['name'],
            'phone'               => $validated['phone'] ?? null,
            'address'             => $validated['address'] ?? null,
            'price_tier'          => $validated['price_tier'] ?? 'default',
            'area'                => $validated['area'] ?? null,
            'code' => $validated['code'] ?? $this->generateCustomerCode($user->tenant_id),
        ]);

        return (new CustomerResource($customer))
                ->response()
                ->setStatusCode(201);    
    }

    /**
     * Display the specified resource.
     */
    public function show(Customer $customer)
    {
        $this->authorize('view', $customer);
        
        if ($customer->tenant_id !== auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }

        return new CustomerResource($customer);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateCustomerRequest $request, Customer $customer)
    {
        $this->authorize('update', $customer);

        if ($customer->tenant_id !== auth()->user()->tenant_id) {
            return response()->json(['message' => __('messages.unauthorized')], 403);
        }

        $validated = $request->validated();

        $customer->update($validated);
        return new CustomerResource($customer);
    }

    /**
     * Remove the specified resource from storage.
     */
   public function destroy(Customer $customer)
{
    $this->authorize('delete', $customer);

    if ($customer->tenant_id !== auth()->user()->tenant_id) {
        return response()->json(['message' => __('messages.unauthorized')], 403);
    }

    try {
        DB::transaction(fn () => $customer->delete());
        return response()->json(['message' => __('messages.customer_deleted')]);
    } catch (ValidationException $e) {
        return response()->json(['message' => $e->errors()['customer'][0]],422);
    }
}

    public function refund(RefundCustomerRequest $request, Customer $customer)
{
    $this->authorize('update', $customer);

    if ($customer->tenant_id !== auth()->user()->tenant_id) {
        return response()->json(['message' => __('messages.unauthorized')], 403);
    }

    $validated = $request->validated();

    $entry = $this->ledgerService->issueRefund([
        'tenant_id'   => $customer->tenant_id,
        'customer_id' => $customer->id,
        'store_id'    => auth()->user()->store_id,
        'amount'      => $validated['amount'],
        'method'      => $validated['method'],
        'notes'       => $validated['notes'] ?? null,
        'order_id'    => $validated['order_id'] ?? null,
        'payment_id_target'  => $validated['payment_id_target'] ?? null,
        'user_id'     => auth()->id(),

    ]);

    $newBalance = $this->ledgerService->getBalance(
        $customer->tenant_id,
        $customer->id
    );

    return response()->json([
        'message'         => __('messages.refund_issued'),
        'refunded_amount' => $validated['amount'],
        'new_balance'     => $newBalance,
        'entry_id'        => $entry->id,
    ]);
}
}
