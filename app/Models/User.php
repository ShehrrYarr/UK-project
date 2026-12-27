<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Models\Concerns\BelongsToTenant;
use App\Support\DemoLogins;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BelongsToTenant, HasFactory, Notifiable, SoftDeletes;

    public const PIN_ITERATIONS = 100000;

    // role, tenant_id and the PIN are left out so a form can never grant them by accident.
    protected $fillable = ['name', 'email', 'password', 'is_active'];

    protected $hidden = ['password', 'pin_code', 'pin_offline', 'remember_token'];

    protected static function booted(): void
    {
        static::updating(DemoLogins::protect(...));
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'pin_code' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * Sets the till PIN. Cashiers also get a separate verifier that tills keep for
     * offline use. Managers do not, because their PIN approves refunds and a short
     * PIN could be guessed from anything stored on a till.
     */
    public function setPin(string $pin): void
    {
        $this->pin_code = $pin;
        $this->pin_offline = null;

        if ($this->role === UserRole::Cashier) {
            $salt = bin2hex(random_bytes(16));
            $this->pin_offline = $salt.':'.hash_pbkdf2('sha256', $pin, $salt, self::PIN_ITERATIONS, 64);
        }
    }

    public function shops(): BelongsToMany
    {
        return $this->belongsToMany(Shop::class, 'shop_user')->withTimestamps();
    }

    /** @return Collection<int, Shop> active shops this user may open */
    public function accessibleShops(): Collection
    {
        $query = $this->role === UserRole::SuperAdmin ? Shop::query() : $this->shops();

        return $query->where('shops.is_active', true)->orderBy('shops.name')->get();
    }

    public function assignToShop(Shop $shop): void
    {
        $this->shops()->syncWithoutDetaching([$shop->id => ['tenant_id' => $this->tenant_id]]);
    }

    public function canAccessShop(Shop $shop): bool
    {
        if ($this->tenant_id === null || $shop->tenant_id !== $this->tenant_id) {
            return false;
        }

        return $this->role === UserRole::SuperAdmin
            || $this->shops()->whereKey($shop->id)->exists();
    }
}
