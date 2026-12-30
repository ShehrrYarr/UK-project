<?php

namespace App\Support;

use App\Enums\OnlineOrderState;
use App\Models\OnlineOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** What the new order popup shows, on the website and in the till app. */
final class OnlineOrderAlerts
{
    /** An automatically accepted order nobody confirmed stops ringing by then. */
    private const FORGET_AFTER_HOURS = 12;

    /**
     * Orders that need an answer, and automatic ones nobody has noticed yet.
     *
     * @param  iterable<int>  $shopIds
     * @return Collection<int, OnlineOrder>
     */
    public static function waiting(iterable $shopIds): Collection
    {
        return OnlineOrder::with('order')->whereIn('shop_id', $shopIds)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('state', OnlineOrderState::Placed)->where('accept_by', '>', now()))
                ->orWhere(fn (Builder $q) => $q->inProgress()->whereNull('seen_at')->where('accepted_at', '>', now()->subHours(self::FORGET_AFTER_HOURS))))
            ->orderByRaw('state = ? desc', [OnlineOrderState::Placed->value])->orderBy('accept_by')->limit(50)->get();
    }

    /** @return array<string, mixed> */
    public static function describe(OnlineOrder $online, ?string $shop = null): array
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
            // The whole time the shop has, for a countdown bar.
            'seconds_total' => $online->order || $online->accept_by === null ? null : (int) $online->placed_at->diffInSeconds($online->accept_by),
            'number' => $online->order?->order_no,
            'due' => $online->order ? local_time($online->due_at, 'H:i') : null,
        ];
    }
}
