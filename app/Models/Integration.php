<?php

namespace App\Models;

use App\Tenancy\TenantContext;

class Integration extends TenantModel
{
    /** Never leaves the server, not even in an error report. */
    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'is_active' => 'boolean'];
    }

    /** Never for the demo brand, which anyone can log in to. */
    public static function active(string $provider): ?self
    {
        return app(TenantContext::class)->tenant()?->is_demo ? null : self::where('provider', $provider)->where('is_active', true)->first();
    }

    /** Enough of a saved key to recognise it. */
    public function masked(string $key): string
    {
        $value = $this->credentials[$key] ?? '';

        return $value === '' ? '' : '••••'.substr($value, -4);
    }
}
