<?php

namespace App\Models;

class Integration extends TenantModel
{
    /** Never leaves the server, not even in an error report. */
    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'is_active' => 'boolean'];
    }

    public static function active(string $provider): ?self
    {
        return self::where('provider', $provider)->where('is_active', true)->first();
    }

    /** Enough of a saved key to recognise it. */
    public function masked(string $key): string
    {
        $value = $this->credentials[$key] ?? '';

        return $value === '' ? '' : '••••'.substr($value, -4);
    }
}
