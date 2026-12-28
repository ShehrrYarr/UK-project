<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\KitchenService;
use App\Services\RefundService;
use App\Support\ShopPulse;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The kitchen screen app. The steps are the website's, in KitchenService. */
class KitchenController extends Controller
{
    /** Finished orders are only there to undo a mistake. */
    private const FINISHED = 8;

    public function __construct(private KitchenService $kitchen) {}

    public function orders(TenantContext $context): JsonResponse
    {
        [$finished, $open] = $this->kitchen->orders()->partition(fn (Order $order) => $order->status === OrderStatus::Completed);
        $orders = $open->concat($finished->sortByDesc('completed_at')->take(self::FINISHED))->concat($this->kitchen->cancelled());

        return response()->json([
            'now' => now()->toIso8601ZuluString('millisecond'), // the screen's own clock may be wrong
            'timezone' => tenant_timezone(),
            'brand' => ['name' => $context->tenant()->name, 'slug' => $context->tenant()->slug],
            'shop' => ['id' => $context->shopId(), 'name' => $context->shop()->name],
            'prep_minutes' => $context->shop()->prep_minutes,
            'pulse' => ShopPulse::url($context->shopId()),
            'orders' => $orders->map(fn (Order $order) => $this->describe($order))->values(),
        ])->header('Cache-Control', 'no-store');
    }

    public function move(Request $request, int $order): JsonResponse
    {
        $data = $request->validate(['from' => 'required|string|in:pending,preparing,ready,completed', 'by' => 'required|integer|in:1,-1']);

        return response()->json($this->describe($this->kitchen->move($order, $data['from'], (int) $data['by'])));
    }

    public function seen(int $order): JsonResponse
    {
        $this->kitchen->markCancelledSeen($order);

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> without prices, addresses or phone numbers, which a kitchen does not need */
    private function describe(Order $order): array
    {
        $refunded = $order->refunds->isEmpty() ? [] : RefundService::refundedQuantities($order);
        $parts = $order->items->whereNotNull('parent_id')->groupBy('parent_id');
        $online = $order->online;

        return [
            'id' => $order->id, 'order_no' => $order->order_no, 'status' => $order->status->value, 'type' => $order->typeLabel(),
            'placed_at' => $order->placed_at->toIso8601ZuluString(), 'completed_at' => $order->completed_at?->toIso8601ZuluString(),
            'cancel_reason' => $order->status === OrderStatus::Cancelled ? $order->cancel_reason : null,
            'unpaid' => $order->payment_status === PaymentStatus::Unpaid && $online?->payment_method !== 'card',
            'paper_ticket' => $order->synced_at !== null,
            'notes' => $order->kitchen_notes,
            'online' => $online ? ['name' => $online->customer_name, 'delivery' => $online->isDelivery(), 'due_at' => $online->due_at?->toIso8601ZuluString()] : null,
            'items' => $order->items->whereNull('parent_id')->map(fn (OrderItem $item) => $this->line($item) + [
                'refunded' => $refunded[$item->id] ?? 0,
                // How many of each part one meal has.
                'parts' => $parts->get($item->id, collect())->map(fn (OrderItem $part) => ['quantity' => intdiv($part->quantity, $item->quantity)] + $this->line($part))->values(),
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function line(OrderItem $item): array
    {
        return [
            'id' => $item->id, 'name' => $item->item_name, 'quantity' => $item->quantity, 'notes' => $item->notes, 'allergens' => $item->allergens_json ?? [],
            'modifiers' => array_map(fn (array $modifier) => ['name' => $modifier['name'], 'remove' => $modifier['action'] === 'remove'], $item->modifiers_json ?? []),
        ];
    }
}
