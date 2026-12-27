<?php

namespace App\Http\Controllers;

use App\Enums\OnlineOrderState;
use App\Models\OnlineOrder;
use App\Models\Shop;
use App\Services\OnlineOrderService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/** The new order popup, which follows shop staff to every page. */
class OrderAlertsController extends Controller
{
    /** An automatically accepted order nobody confirmed stops ringing by then. */
    private const FORGET_AFTER_HOURS = 12;

    public function __construct(private TenantContext $context, private OnlineOrderService $orders) {}

    public function index(): JsonResponse
    {
        $shops = $this->shops();
        $waiting = OnlineOrder::with('order')->whereIn('shop_id', $shops->keys())
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('state', OnlineOrderState::Placed)->where('accept_by', '>', now()))
                ->orWhere(fn (Builder $q) => $q->inProgress()->whereNull('seen_at')->where('accepted_at', '>', now()->subHours(self::FORGET_AFTER_HOURS))))
            ->orderByRaw('state = ? desc', [OnlineOrderState::Placed->value])->orderBy('accept_by')->limit(50)->get();

        return response()->json([
            // The till can be open for days, or come from the offline copy, so its own token may be old.
            'csrf' => csrf_token(),
            'orders' => $waiting->map(fn (OnlineOrder $online) => $this->describe($online, $shops->count() > 1 ? $shops[$online->shop_id]->name : null)),
        ]);
    }

    public function accept(Request $request, int $id): JsonResponse
    {
        $minutes = $request->validate(['minutes' => 'required|integer|min:5|max:240'])['minutes'];
        [$message, $type] = $this->orders->accept($this->find($id), Auth::guard('web')->user(), (int) $minutes)->acceptedMessage();

        return response()->json(['message' => $message, 'type' => $type]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $this->orders->reject($this->find($id), $request->validate(['reason' => 'required|string|max:200'])['reason']);

        return response()->json(['message' => OnlineOrder::REJECTED_MESSAGE, 'type' => 'success']);
    }

    /** Someone tapped OK on an automatically accepted order. It stops ringing on every screen. */
    public function seen(int $id): JsonResponse
    {
        $online = $this->find($id);
        if ($online->state === OnlineOrderState::Accepted && $online->seen_at === null) {
            $online->update(['seen_at' => now()]);
        }

        return response()->json(['message' => null]);
    }

    /** @return Collection<int, Shop> the shops this person works in, by id */
    private function shops(): Collection
    {
        return Auth::guard('web')->user()->accessibleShops()->keyBy('id');
    }

    private function find(int $id): OnlineOrder
    {
        $shops = $this->shops();
        $online = OnlineOrder::whereIn('shop_id', $shops->keys())->findOrFail($id);
        $this->context->setShop($shops[$online->shop_id]);

        return $online;
    }

    /** @return array<string, mixed> */
    private function describe(OnlineOrder $online, ?string $shop): array
    {
        return [
            'id' => $online->id,
            'shop' => $shop,
            'service' => $online->isDelivery() ? 'Delivery' : 'Pickup',
            'name' => $online->customer_name,
            'phone' => $online->customer_phone,
            'address' => $online->isDelivery() ? $online->address() : null,
            'notes' => $online->notes,
            'lines' => array_map(fn (array $line) => [
                'text' => "{$line['quantity']} x {$line['name']}",
                'details' => [
                    ...array_column($line['modifiers'], 'name'),
                    ...array_map(fn (array $part) => "{$part['quantity']} x {$part['name']}".($part['modifiers'] ? ': '.implode(', ', array_column($part['modifiers'], 'name')) : ''), $line['components']),
                ],
                'notes' => $line['notes'],
            ], $online->priced['lines']),
            'payment' => $online->payment_method === 'card' ? ($online->order ? 'Card' : 'Card approved') : 'Pays in person',
            'total' => money($online->total_amount),
            'minutes' => $online->minutes,
            // Seconds, because the screen's own clock may be wrong.
            'seconds_left' => $online->state === OnlineOrderState::Placed ? (int) now()->diffInSeconds($online->accept_by) : null,
            'number' => $online->order?->order_no,
            'due' => $online->order ? local_time($online->due_at, 'H:i') : null,
        ];
    }
}
