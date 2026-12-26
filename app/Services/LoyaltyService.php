<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\PosException;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Support\Decimal;
use App\Support\LoyaltyRules;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class LoyaltyService
{
    public function __construct(private TenantContext $context) {}

    public function rules(): ?LoyaltyRules
    {
        return LoyaltyRules::of($this->context->tenant());
    }

    public function balance(Customer $customer): int
    {
        return (int) $customer->points()->usable()->sum('remaining');
    }

    /** Takes the points that expire first. Call it inside the transaction that stores the order. */
    public function spend(Customer $customer, OnlineOrder $online, int $points): void
    {
        Customer::lockForUpdate()->findOrFail($customer->id);
        $left = $points;
        foreach ($customer->points()->usable()->orderByRaw('expires_at is null')->orderBy('expires_at')->orderBy('id')->lockForUpdate()->get() as $lot) {
            $take = min($left, $lot->remaining);
            $lot->update(['remaining' => $lot->remaining - $take]);
            if (($left -= $take) === 0) {
                break;
            }
        }
        if ($left > 0) {
            throw new PosException('You no longer have that many points. Reload the page to see your balance.', 'menu_changed', 409);
        }
        LoyaltyEntry::create(['customer_id' => $customer->id, 'online_order_id' => $online->id, 'type' => 'spent', 'points' => -$points]);
    }

    /** Returns points spent on an order that did not go ahead. Safe to repeat. */
    public function giveBack(OnlineOrder $online): void
    {
        DB::transaction(function () use ($online) {
            $online = OnlineOrder::lockForUpdate()->findOrFail($online->id);
            if ($online->points_spent === 0 || $online->points_returned || $online->customer_id === null) {
                return;
            }
            $online->update(['points_returned' => true]);
            LoyaltyEntry::create(['customer_id' => $online->customer_id, 'online_order_id' => $online->id, 'type' => 'returned',
                'points' => $online->points_spent, 'remaining' => $online->points_spent, 'expires_at' => $this->expiry()]);
        });
    }

    /**
     * Makes an order's points match what was really paid: given once it is handed over and paid, and taken
     * back for whatever was refunded. Points that were already spent are not chased. Safe to repeat.
     */
    public function sync(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $online = OnlineOrder::lockForUpdate()->where('order_id', $order->id)->first();
            if (! $online || $online->customer_id === null) {
                return;
            }
            if ($order->status === OrderStatus::Cancelled || $order->payment_status === PaymentStatus::Refunded) {
                $this->giveBack($online);
            }
            $earned = LoyaltyEntry::where('online_order_id', $online->id)->where('type', 'earned')->lockForUpdate()->first();
            $due = $this->due($online, $order);
            if ($earned && $due < $earned->points) {
                $earned->update(['remaining' => max(0, $earned->remaining - ($earned->points - $due)), 'points' => $due]);
            } elseif (! $earned && $due > 0) {
                LoyaltyEntry::create(['customer_id' => $online->customer_id, 'online_order_id' => $online->id, 'type' => 'earned',
                    'points' => $due, 'remaining' => $due, 'expires_at' => $this->expiry()]);
            }
        });
    }

    /** Whole pounds spent on food, so not the delivery fee or the tip. */
    private function due(OnlineOrder $online, Order $order): int
    {
        if ($order->status !== OrderStatus::Completed || ! in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
            return 0;
        }
        $paid = Decimal::toPence($order->total_amount) - Decimal::toPence($online->delivery_fee) - Decimal::toPence((string) $order->refunds()->sum('amount'));

        return max(0, intdiv($paid, 100)) * (int) $online->points_rate;
    }

    private function expiry(): ?CarbonImmutable
    {
        $months = $this->rules()?->months;

        return $months ? now()->toImmutable()->addMonthsNoOverflow($months) : null;
    }
}
