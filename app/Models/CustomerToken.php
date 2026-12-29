<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A phone on which a customer is signed in to one brand's app. */
class CustomerToken extends TenantModel
{
    /** A phone that was not used for this long has to sign in again. */
    private const IDLE_DAYS = 180;

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Only the hash is stored, so the token cannot be read back. */
    public static function issue(Customer $customer, ?string $device): string
    {
        self::where('customer_id', $customer->id)->where('last_used_at', '<', now()->subDays(self::IDLE_DAYS))->delete();
        $token = Str::random(64);
        self::create(['customer_id' => $customer->id, 'token_hash' => hash('sha256', $token), 'device_name' => $device, 'last_used_at' => now()]);

        return $token;
    }

    /** Only ever finds customers of the brand in the address, because the brand is set before this runs. */
    public static function findByToken(string $token): ?self
    {
        return self::with('customer')->where('token_hash', hash('sha256', $token))->where('last_used_at', '>', now()->subDays(self::IDLE_DAYS))->first();
    }

    public function used(): void
    {
        if ($this->last_used_at->lt(now()->subHour())) {
            $this->update(['last_used_at' => now()]);
        }
    }
}
