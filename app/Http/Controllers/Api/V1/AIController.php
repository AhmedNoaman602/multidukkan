<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\AI\AIService;
use Illuminate\Http\JsonResponse;

class AIController extends Controller
{
    public function __construct(protected AIService $ai) {}

public function insights(): JsonResponse
{
    $user = auth()->user();

    $orders = \App\Models\Order::where('tenant_id', $user->tenant_id)
        ->sales()
        ->where('created_at', '>=', now()->subDays(30))
        ->with('items')
        ->get();

    if ($orders->isEmpty()) {
        return response()->json([
            'no_data' => true,
            'message' => __('messages.no_sales_data'),
        ]);
}

    $productSales = [];
    foreach ($orders as $order) {
        foreach ($order->items as $item) {
            $name = $item->product_name;
            if (!isset($productSales[$name])) {
                $productSales[$name] = [
                    'product'       => $name,
                    'total_quantity' => 0,
                    'total_revenue'  => 0,
                    'order_count'    => 0,
                ];
            }
            $productSales[$name]['total_quantity'] += $item->baseQuantity();
            $productSales[$name]['total_revenue']  += $item->unit_price * $item->quantity;
            $productSales[$name]['order_count']    += 1;
        }
    }

    $salesData = [
        'period'         => __('messages.ai_period_last_30_days'),
        'total_orders'   => $orders->count(),
        'total_revenue'  => round($orders->sum('total'), 2),
        'products'       => array_values($productSales),
    ];

try {
    $insights = $this->ai->generateInsights($salesData, $user->tenant->name ?? __('messages.ai_shop_owner_fallback'));
} catch (\RuntimeException $e) {
    return response()->json(['message' => $e->getMessage()], 503);
}

return response()->json($insights);
}

public function chat(Request $request): JsonResponse
{
    $validated = $request->validate([
        'message'           => 'required|string|max:500',
        'history'           => 'nullable|array',
        'history.*.role'    => 'required|in:user,assistant',
        'history.*.content' => 'required|string',
    ]);

    $user = auth()->user();

    $lowStockKeywords = ['منخفض', 'قليل', 'نفذ', 'مخزون قليل', 'low stock'];

    $isLowStockQuestion = collect($lowStockKeywords)
        ->some(fn($keyword) => str_contains($validated['message'], $keyword));

    if ($isLowStockQuestion) {
        $products = \App\Models\Product::where('tenant_id', $user->tenant_id)
            ->with('inventories')
            ->get();

        $lowStock = $products->filter(
            fn($p) => $p->inventories->some(fn($inv) => $inv->quantity <= $inv->threshold)
        );

        $reply = $lowStock->isEmpty()
            ? __('messages.ai_no_low_stock')
            : __('messages.ai_low_stock_header') . "\n" . $lowStock->map(
                fn($p) => __('messages.ai_low_stock_item', [
                    'name'      => $p->name,
                    'quantity'  => $p->inventories->sum('quantity'),
                    'threshold' => $p->inventories->min('threshold'),
                ])
            )->join("\n");

        return response()->json([
            'reply'   => $reply,
            'history' => array_merge($validated['history'] ?? [], [
                ['role' => 'user',      'content' => $validated['message']],
                ['role' => 'assistant', 'content' => $reply],
            ]),
        ]);
    }

    try {
        $reply = $this->ai->chat(
            message:  $validated['message'],
            history:  $validated['history'] ?? [],
            tenantId: $user->tenant_id,
        );
    } catch (\RuntimeException $e) {
        return response()->json(['message' => $e->getMessage()], 503);
    }

    return response()->json([
        'reply'   => $reply,
        'history' => array_merge($validated['history'] ?? [], [
            ['role' => 'user',      'content' => $validated['message']],
            ['role' => 'assistant', 'content' => $reply],
        ]),
    ]);
}
}
