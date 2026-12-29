<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\PosException;
use App\Models\Customer;
use App\Models\KioskOrder;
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
    public function spend(Customer $customer, OnlineOrder|KioskOrder $checkout, int $points): void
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
            throw new PosException('You no longer have that many points. Check your basket again.', 'menu_changed', 409);
        }
        LoyaltyEntry::create($this->entry($checkout) + ['customer_id' => $customer->id, 'type' => 'spent', 'points' => -$points]);
    }

    /** Returns points spent on an order that did not go ahead. Safe to repeat. */
    public function giveBack(OnlineOrder|KioskOrder $checkout): void
    {
        DB::transaction(function () use ($checkout) {
            $checkout = $checkout::lockForUpdate()->findOrFail($checkout->id);
            if ($checkout->points_spent === 0 || $checkout->points_returned || $checkout->customer_id === null) {
                return;
            }
            $checkout->update(['points_returned' => true]);
            LoyaltyEntry::create($this->entry($checkout) + ['customer_id' => $checkout->customer_id, 'type' => 'returned',
                'points' => $checkout->points_spent, 'remaining' => $checkout->points_spent, 'expires_at' => $this->expiry()]);
        });
    }

    /**
     * Makes an order's points match what was really paid: given once it is handed over and paid, and taken
     * back for whatever was refunded. Points that were already spent are not chased. Safe to repeat.
     */
    public function sync(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $source = $order->order_source === OrderSource::Kiosk ? KioskOrder::class : OnlineOrder::class;
            $checkout = $source::lockForUpdate()->where('order_id', $order->id)->first();
            if (! $checkout || $checkout->customer_id === null) {
                return;
            }
            if ($order->status === OrderStatus::Cancelled || $order->payment_status === PaymentStatus::Refunded) {
                $this->giveBack($checkout);
            }
            $earned = LoyaltyEntry::where($this->entry($checkout))->where('type', 'earned')->lockForUpdate()->first();
            $due = $this->due($checkout, $order);
            if ($earned && $due < $earned->points) {
                $earned->update(['remaining' => max(0, $earned->remaining - ($earned->points - $due)), 'points' => $due]);
            } elseif (! $earned && $due > 0) {
                LoyaltyEntry::create($this->entry($checkout) + ['customer_id' => $checkout->customer_id, 'type' => 'earned',
                    'points' => $due, 'remaining' => $due, 'expires_at' => $this->expiry()]);
            }
        });
    }

    /** Whole pounds spent on food, so not the delivery fee or the tip. */
    private function due(OnlineOrder|KioskOrder $checkout, Order $order): int
    {
        if ($order->status !== OrderStatus::Completed || ! in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
            return 0;
        }
        $paid = Decimal::toPence($order->total_amount) - ($checkout instanceof OnlineOrder ? Decimal::toPence($checkout->delivery_fee) : 0) - Decimal::toPence((string) $order->refunds()->sum('amount'));

        return max(0, intdiv($paid, 100)) * (int) $checkout->points_rate;
    }

    /** @return array<string, int> which checkout an entry belongs to */
    private function entry(OnlineOrder|KioskOrder $checkout): array
    {
        return [$checkout instanceof KioskOrder ? 'kiosk_order_id' : 'online_order_id' => $checkout->id];
    }

    private function expiry(): ?CarbonImmutable
    {
        $months = $this->rules()?->months;

        return $months ? now()->toImmutable()->addMonthsNoOverflow($months) : null;
    }
}
