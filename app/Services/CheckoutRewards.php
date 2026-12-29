<?php

namespace App\Services;

use App\Exceptions\PosException;
use App\Models\Customer;
use App\Models\PromoCode;
use Closure;

/** Promo codes and points in a customer's checkout, for online orders and the kiosk. */
class CheckoutRewards
{
    /** Discounts never take an order below this. */
    public const KEEP_PENCE = 100;

    public function __construct(private LoyaltyService $loyalty) {}

    /**
     * What a whole checkout costs, with the promo code and points in it.
     *
     * @param  array<string, mixed>  $data  when known: promo, points, email, phone
     * @param  bool  $lock  inside the transaction that stores the order, so the last use of a code cannot be taken twice
     * @param  Closure(array{name: string, pence: int}|null): array<string, mixed>  $price  prices the basket with this much off
     * @return array{array<string, mixed>, ?PromoCode, int} the prices, the promo code and the points
     */
    public function apply(array $data, ?Customer $customer, bool $lock, Closure $price): array
    {
        $promo = null;
        if ($data['promo'] ?? null) {
            $promo = PromoCode::when($lock, fn ($query) => $query->lockForUpdate())->firstWhere('code', PromoCode::normalise($data['promo']));
        }
        $points = $customer ? (int) ($data['points'] ?? 0) : 0;
        $priced = $price(null);
        if (($data['promo'] ?? null) || $points > 0) {
            $problem = ($data['promo'] ?? null) ? ($promo ? $promo->problem($priced['subtotal'], $customer, $data['email'] ?? null, $data['phone'] ?? null) : 'That promo code does not exist.') : null;
            if ($problem) {
                throw new PosException($problem, 'promo');
            }
            $priced = $price($this->discount($priced['subtotal'], $promo, $points));
        }

        return [$priced, $promo, $points];
    }

    /** The most points someone can use on this order: whole steps, and at least £1 stays to be paid. */
    public function usablePoints(int $subtotal, ?PromoCode $promo, int $balance): int
    {
        $rules = $this->loyalty->rules();
        if (! $rules || $rules->pence < 1) {
            return 0;
        }
        $limit = max(0, $subtotal - self::KEEP_PENCE);

        return min(intdiv($balance, $rules->points), intdiv($limit - ($promo ? min($limit, $promo->amount($subtotal)) : 0), $rules->pence)) * $rules->points;
    }

    /**
     * Promo code and points together. At least £1 always stays to be paid. checkout.js does the same sum.
     *
     * @return array{name: string, pence: int}
     */
    private function discount(int $subtotal, ?PromoCode $promo, int $points): array
    {
        $limit = max(0, $subtotal - self::KEEP_PENCE);
        $off = $promo ? min($limit, $promo->amount($subtotal)) : 0;
        $rules = $points > 0 ? $this->loyalty->rules() : null;
        if ($points > 0) {
            if (! $rules || $points % $rules->points !== 0 || $rules->worth($points) > $limit - $off) {
                throw new PosException('Your points cannot be used like this any more. Check your basket to see what changed.', 'menu_changed', 409);
            }
            $off += $rules->worth($points);
        }

        return ['name' => implode(' and ', array_filter([$promo?->code, $points > 0 ? "{$points} points" : null])), 'pence' => $off];
    }
}
