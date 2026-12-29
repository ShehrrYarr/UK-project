<?php

namespace App\Support;

use App\Models\MenuItem;
use App\Models\OnlineOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** An online order as the customer app shows it. Money is whole pence, times are UTC. */
final class OrderForApp
{
    /**
     * A row in the list of someone's orders.
     *
     * @param  Collection<int, OnlineOrder>  $orders  with shop, order, driver and review loaded
     * @return list<array<string, mixed>>
     */
    public static function list(Collection $orders): array
    {
        $photos = self::photos($orders);

        return $orders->map(fn (OnlineOrder $online) => self::summary(new TrackedOrder($online), $photos))->values()->all();
    }

    /** @return array<string, mixed> everything on the page of one order */
    public static function full(TrackedOrder $tracked): array
    {
        $online = $tracked->online;
        $photos = self::photos(collect([$online]));
        $shop = $online->shop;

        return [
            'key' => $tracked->key(), 'check_seconds' => self::checkSeconds($tracked),
            'detail' => $tracked->detail(), 'steps' => array_map(fn (array $step) => ['name' => $step[0], 'reached' => $step[1]], $tracked->steps()),
            'due_at' => $online->due_at?->toIso8601ZuluString(), 'payment' => $tracked->payment(),
            'shop' => ['id' => $shop->id, 'name' => $shop->name, 'address' => $shop->address, 'postcode' => $shop->postcode, 'phone' => $shop->phone, 'lat' => $shop->latitude, 'lng' => $shop->longitude],
            'delivery' => $online->isDelivery() ? ['address' => $online->address(), 'notes' => $online->delivery_notes, 'driver' => $tracked->courierName(), 'map_url' => $tracked->stage() === 'out' ? $online->courier_url : null] : null,
            'name' => $online->customer_name, 'notes' => $online->notes,
            'lines' => array_map(fn (array $line) => [
                'item_id' => $line['item_id'], 'name' => $line['name'], 'quantity' => $line['quantity'], 'amount' => $line['amount'], 'image' => $photos[$line['item_id']] ?? null,
                'extras' => self::extras($line), 'notes' => $line['notes'], 'allergens' => TrackedOrder::allergens($line),
            ], $online->priced['lines']),
            'subtotal' => $online->priced['subtotal'], 'discount' => $online->priced['discount'], 'discount_name' => $online->priced['discount_name'],
            'fees' => array_map(fn (array $fee) => ['name' => $fee['name'], 'amount' => $fee['gross']], $online->priced['fees']),
            'tip' => Decimal::toPence($online->tip_amount), 'vat' => $online->priced['vat'],
            'rating' => $online->review?->rating,
        ] + self::summary($tracked, $photos);
    }

    /** How long the app waits before it asks again, or null once nothing will change. Decided here, so it can be changed without a new app. */
    public static function checkSeconds(TrackedOrder $tracked): ?int
    {
        return match (true) {
            $tracked->isFinished() => null,
            in_array($tracked->stage(), ['awaiting_payment', 'placed'], true) => 8,
            default => 15,
        };
    }

    /**
     * @param  array<int, string>  $photos
     * @return array<string, mixed>
     */
    private static function summary(TrackedOrder $tracked, array $photos): array
    {
        $online = $tracked->online;
        $lines = collect($online->priced['lines']);

        return [
            'token' => $online->token, 'order_no' => $online->order?->order_no, 'service' => $online->service, 'placed_at' => $online->placed_at?->toIso8601ZuluString(),
            'stage' => $tracked->stage(), 'headline' => $tracked->headline(), 'finished' => $tracked->isFinished(), 'can_review' => $tracked->canBeReviewed(),
            'shop' => ['id' => $online->shop->id, 'name' => $online->shop->name],
            'summary' => $lines->map(fn (array $line) => "{$line['quantity']} x {$line['name']}")->join(', '), 'dishes' => $lines->sum('quantity'),
            'image' => $lines->map(fn (array $line) => $photos[$line['item_id']] ?? null)->filter()->first(),
            'total' => $online->chargePence(),
        ];
    }

    /** @return list<string> the chosen extras, and for a meal its dishes */
    private static function extras(array $line): array
    {
        return [...array_column($line['modifiers'], 'name'), ...array_map(fn (array $part) => $part['name'].($part['modifiers'] ? ' ('.implode(', ', array_column($part['modifiers'], 'name')).')' : ''), $line['components'])];
    }

    /** @return array<int, string> the photo of every dish in these orders, also when it is no longer sold */
    private static function photos(Collection $orders): array
    {
        $ids = $orders->flatMap(fn (OnlineOrder $online) => array_column($online->priced['lines'], 'item_id'))->unique();

        return MenuItem::withTrashed()->whereIn('id', $ids)->whereNotNull('image_path')->pluck('image_path', 'id')
            ->map(fn (string $path) => asset('storage/'.Str::ltrim($path, '/')))->all();
    }
}
