<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerStatementRequest;
use App\Http\Requests\SupplierStatementRequest;
use App\Http\Resources\CustomerStatementResource;
use App\Http\Resources\SupplierStatementResource;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use App\Models\Customer;
use App\Services\CustomerStatementService;
use App\Services\SupplierStatementService;
use App\Services\LedgerService;
use Illuminate\Support\Facades\Auth;
use App\Models\Supplier;
use App\Models\Order;
use App\Models\Payment;

class LedgerEntryController extends Controller
{
     public function __construct(protected LedgerService $ledger) {}

    public function balance(Customer $customer)
    {
        $this->authorize('view', $customer);
        
        $balance = $this->ledger->getBalance($customer->tenant_id, $customer->id);

        return response()->json([
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'balance'     => $balance,
            'status'      => $balance > 0 ? 'owes' : ($balance < 0 ? 'credit' : 'settled'),
        ], 200);
    }

    public function statement(CustomerStatementRequest $request, Customer $customer, CustomerStatementService $statements)
    {
        $period = $request->validated();

        return new CustomerStatementResource(
            ['customer' => $customer] + $statements->forCustomer($customer->tenant_id, $customer->id, $period['from'], $period['to'])
        );
    }

    public function supplierStatement(SupplierStatementRequest $request, Supplier $supplier, SupplierStatementService $statements)
    {
        $period = $request->validated();

        return new SupplierStatementResource(
            ['supplier' => $supplier] + $statements->forSupplier($supplier->tenant_id, $supplier->id, $period['from'], $period['to'])
        );
    }

    public function supplierBalance(Supplier $supplier)
{
    $this->authorize('view', $supplier);

    $balance = $this->ledger->getSupplierBalance($supplier->tenant_id, $supplier->id);

    return response()->json([
        'supplier_id'   => $supplier->id,
        'supplier_name' => $supplier->name,
        'balance'       => $balance,
        'status' => $balance > 0 ? 'owes' : 'settled',
    ]);
}

    public function history(Customer $customer)
    {
        $this->authorize('view', $customer);
        
        $history = $this->ledger->getHistory($customer->tenant_id, $customer->id);
        $balance = $this->ledger->getBalance($customer->tenant_id, $customer->id);
        return response()->json([
            'customer_id'   => $customer->id,
            'customer_name' => $customer->name,
            'status'        => $balance > 0 ? 'owes' : ($balance < 0 ? 'credit' : 'settled'),
            'history' => $history->items(),
            'meta'    => $this->pageMeta($history),
            'balance' => $balance,
        ], 200);
    }

    public function supplierHistory(Supplier $supplier)
{
    $this->authorize('view', $supplier);

    $history = $this->ledger->getHistory($supplier->tenant_id, null, $supplier->id);
    $balance = $this->ledger->getSupplierBalance($supplier->tenant_id, $supplier->id);

    return response()->json([
        'supplier_id'   => $supplier->id,
        'supplier_name' => $supplier->name,
        'balance'       => $balance,
        'status' => $balance > 0 ? 'owes' : 'settled',
        'history'       => $history->items(),
        'meta'          => $this->pageMeta($history),
    ]);
}

    private function pageMeta(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page'    => $page->lastPage(),
            'total'        => $page->total(),
        ];
    }

public function summary(Customer $customer)
{
    $this->authorize('view', $customer);

    $user       = auth()->user();
    $tenantId   = $user->tenant_id;
    $balance    = $this->ledger->getBalance($tenantId, $customer->id);

    $orders = $customer->orders()
    ->with('payments')
    ->orderByDesc('order_date')
    ->orderByDesc('id')
    ->get();

$sales         = $orders->reject(fn ($o) => $o->isOpening());
$totalOrdered  = $sales->sum('total');
$unpaidOrders = $orders->filter(fn ($o) => $o->settledAmount() < $o->total)->count();
$lost         = $this->ledger->lostToCorrections($tenantId, $customer->id);


    $payments = Payment::where('customer_id', $customer->id)
        ->whereHas('order', fn($q) => $q->where('tenant_id', $tenantId))
        ->with('order:id,invoice_number')
        ->orderByDesc('paid_at')
        ->get()
        ->map(fn($p) => [
            'id'             => $p->id,
            'amount'         => $p->amount,
            'refunded_amount'=> $p->refunded_amount ?? 0,
            'net_amount'     => $p->amount - ($p->refunded_amount ?? 0),
            'method'         => $p->method,
            'payment_reference'  => $p->payment_reference, 
            'paid_at'        => $p->paid_at,
            'invoice_number' => $p->order?->invoice_number ?? '—',
            'order_id'       => $p->order_id,
            'is_auto_reversible' => (bool) $p->is_auto_reversible,
            'counts_as_cash'     => (bool) $p->counts_as_cash,
        ]);

    return response()->json([
        'customer_id'   => $customer->id,
        'customer_name' => $customer->name,
        'balance'       => $balance,
        'status'        => $balance > 0 ? 'owes' : ($balance < 0 ? 'credit' : 'settled'),
        'stats' => [
            'total_orders'  => $sales->count(),
            'unpaid_orders' => $unpaidOrders,
            'total_ordered'   => round($totalOrdered, 2),
        ],
        'orders' => $orders->map(function ($o) use ($user, $lost) {
    $total = $o->total;
    $paid            = $o->settledAmount();
    $amountRemaining = max(0, round($total - $paid, 2));

    return [
        'id'               => $o->id,
        'invoice_number'   => $o->invoice_number,
        'kind'             => $o->kind,
        'total'            => $total,
        'paid'             => round(min($paid, $total), 2),
        'amount_remaining' => $amountRemaining,
        'status'           => $amountRemaining > 0 ? 'unpaid' : 'paid',
        'unpaid_after_correction' => $amountRemaining > 0 && round($paid + ($lost[$o->id] ?? 0), 2) >= $total,
        'can_view'         => $user->can('view', $o),
        'order_date'       => $o->order_date,
        'refundable'       => $o->cashReceived(),
    ];
})->values(),
        'payments' => $payments,
    ]);
}
}
