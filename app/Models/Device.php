<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A tablet, phone or TV that runs one of our apps for a shop. Staff on it use their PIN. */
class Device extends TenantModel
{
    /** The apps that can sign in, and who may set each one up. */
    public const APPS = [
        'pos' => [UserRole::SuperAdmin, UserRole::ShopAdmin],
        'kitchen' => [UserRole::SuperAdmin, UserRole::ShopAdmin],
        'kiosk' => [UserRole::SuperAdmin, UserRole::ShopAdmin],
        self::TEAM => [UserRole::SuperAdmin, UserRole::ShopAdmin, UserRole::Cashier, UserRole::Kitchen, UserRole::Driver, UserRole::Staff],
    ];

    /** The staff app. It belongs to a person and not to a shop, so it needs no setting up. */
    public const TEAM = 'team';

    /** Not in the list above, because a TV is connected with a code (TvPairing) and never with a password. */
    public const TV = 'tv';

    /** Time to choose a shop after signing in. */
    private const SETUP_MINUTES = 60;

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'paused_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** What it shows, if it is a TV. */
    public function tvScreen(): BelongsTo
    {
        return $this->belongsTo(TvScreen::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeSignedIn(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    /**
     * Signs a device in and ends its previous sign-in. Only the hash is stored, so the token cannot be read back.
     *
     * @return array{self, string} the device and its token
     */
    public static function signIn(User $user, string $app, string $uuid, string $name): array
    {
        self::revoke($uuid);
        $token = Str::random(64);
        $device = self::create(['user_id' => $user->id, 'app' => $app, 'uuid' => $uuid, 'name' => $name, 'token_hash' => hash('sha256', $token)]);

        return [$device, $token];
    }

    public static function revoke(string $uuid): void
    {
        self::signedIn()->where('uuid', $uuid)->update(['revoked_at' => now()]);
    }

    /** For a new password, another phone or a lost one. */
    public static function endTeamSignIns(int $userId, ?string $except = null): void
    {
        self::signedIn()->where('app', self::TEAM)->where('user_id', $userId)->when($except, fn (Builder $query) => $query->where('uuid', '!=', $except))->update(['revoked_at' => now()]);
    }

    /** The token alone decides the brand, so it is looked up before a brand is known. */
    public static function findByToken(string $token): ?self
    {
        return app(TenantContext::class)->withoutTenant(fn () => self::signedIn()->with(['tenant', 'shop', 'user'])
            ->where('token_hash', hash('sha256', $token))
            ->where(fn (Builder $query) => $query->whereNotNull('shop_id')->orWhere('app', self::TEAM)->orWhere('created_at', '>', now()->subMinutes(self::SETUP_MINUTES)))
            ->first());
    }

    /**
     * The person who signed it in must still be allowed to. A TV only shows what every customer in the shop can see,
     * so it does not go dark when a manager leaves.
     */
    public function isTrusted(): bool
    {
        if ($this->app === self::TV) {
            return true;
        }

        return $this->user !== null && $this->user->is_active && in_array($this->user->role, self::APPS[$this->app] ?? [], true);
    }

    public function mayUseShop(): bool
    {
        return $this->shop !== null && $this->shop->is_active && ($this->app === self::TV || $this->user->canAccessShop($this->shop));
    }

    public function seen(?string $version): void
    {
        $version = $version === null ? $this->app_version : mb_substr($version, 0, 20);
        if ($version !== $this->app_version || $this->last_seen_at === null || $this->last_seen_at->lt(now()->subMinute())) {
            $this->update(['last_seen_at' => now(), 'app_version' => $version]);
        }
    }
}
