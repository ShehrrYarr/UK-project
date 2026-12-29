<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/** Someone who orders online from one brand. Staff are App\Models\User. */
class Customer extends Authenticatable
{
    use BelongsToTenant;

    protected $fillable = ['name', 'phone', 'email', 'password'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(OnlineOrder::class);
    }

    /** The phones this person is signed in on. */
    public function tokens(): HasMany
    {
        return $this->hasMany(CustomerToken::class);
    }

    public function points(): HasMany
    {
        return $this->hasMany(LoyaltyEntry::class);
    }
}
