<?php

namespace App\Support;

use App\Models\Tenant;

/** A brand's loyalty scheme, kept on the tenant. Points belong to the brand, so every shop honours them. */
final class LoyaltyRules
{
    public const DEFAULTS = ['enabled' => false, 'per_pound' => 1, 'points' => 100, 'value' => '5.00', 'months' => 12];

    private function __construct(
        /** Points earned for each whole £1. */
        public readonly int $perPound,
        /** Points are spent in steps of this many... */
        public readonly int $points,
        /** ...and each step takes this many pence off. */
        public readonly int $pence,
        /** Months until points expire, or null for never. */
        public readonly ?int $months,
    ) {}

    /** Null when the brand has no scheme. */
    public static function of(Tenant $tenant): ?self
    {
        $rules = ($tenant->loyalty ?? []) + self::DEFAULTS;

        return $rules['enabled'] ? new self((int) $rules['per_pound'], (int) $rules['points'], Decimal::toPence($rules['value']), $rules['months'] ? (int) $rules['months'] : null) : null;
    }

    /** What a number of points is worth, in pence. */
    public function worth(int $points): int
    {
        return intdiv($points, $this->points) * $this->pence;
    }
}
