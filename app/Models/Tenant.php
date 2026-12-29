<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;

class Tenant extends Model
{
    use SoftDeletes;

    /** First URL segments the platform uses itself. */
    public const RESERVED_SLUGS = [
        '_template', 'admin', 'api', 'assets', 'build', 'css', 'demo', 'fonts', 'god', 'images', 'js',
        'livewire', 'login', 'logout', 'public', 'storage', 'tv', 'ufms', 'up', 'vendor',
    ];

    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(function (Tenant $tenant) {
            if ($tenant->isDirty('slug') && ! self::isValidSlug($tenant->slug)) {
                throw new InvalidArgumentException("[{$tenant->slug}] is reserved or not a valid tenant slug.");
            }
        });
    }

    public function canAddShop(): bool
    {
        $limit = $this->plan?->max_shops;

        return $limit === null || Shop::count() < $limit;
    }

    public function canAddUser(): bool
    {
        $limit = $this->plan?->max_users;

        return $limit === null || User::count() < $limit;
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path ? asset('storage/'.$this->logo_path) : null;
    }

    /** Pretend card payments and couriers: during development, and for the demo brand everywhere. */
    public function usesTestServices(): bool
    {
        return $this->is_demo || app()->environment('local', 'testing');
    }

    /** Tenants without a plan are unlimited. */
    public function hasOnlineOrdering(): bool
    {
        return $this->plan === null || $this->plan->online_ordering;
    }

    /** The brand's public address: its own domain once that is live, otherwise /slug on the platform. */
    public function address(string $path = ''): string
    {
        $path = trim($path, '/');
        if (! $this->domain || ! $this->domain_live) {
            return rtrim(config('app.url'), '/')."/{$this->slug}".($path === '' ? '' : "/{$path}");
        }
        // A local test domain has no certificate and shares the development server's port.
        $root = app()->isLocal() && str_ends_with($this->domain, '.localhost')
            ? 'http://'.$this->domain.':'.(parse_url((string) config('app.url'), PHP_URL_PORT) ?: 80)
            : 'https://'.$this->domain;

        return $root.'/'.$path;
    }

    public static function isValidSlug(string $slug): bool
    {
        return preg_match(self::SLUG_PATTERN, $slug) === 1 && ! in_array($slug, self::RESERVED_SLUGS, true);
    }

    protected function casts(): array
    {
        return [
            'domain_live' => 'boolean',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
            'loyalty' => 'array',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function shops(): HasMany
    {
        return $this->hasMany(Shop::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
