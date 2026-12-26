<?php

use App\Support\Decimal;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;

// Loaded by AppServiceProvider. Short formatting helpers for Blade views.

if (! function_exists('money')) {
    /** "£12.50" */
    function money(string|int|null $pounds): string
    {
        return Decimal::gbp($pounds ?? '0');
    }
}

if (! function_exists('livewire_scripts')) {
    /** Livewire builds its own addresses from the domain root, so add the subfolder when the app runs in one. */
    function livewire_scripts(): string
    {
        $base = request()->getBaseUrl();

        return $base === '' ? FrontendAssets::scripts() : str_replace(['src="/', 'data-update-uri="/'], ["src=\"{$base}/", "data-update-uri=\"{$base}/"], FrontendAssets::scripts());
    }
}

if (! function_exists('qty')) {
    /** "150" or "0.15": a quantity without trailing zeros */
    function qty(string|int|null $quantity): string
    {
        $value = (string) ($quantity ?? '0');

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}

if (! function_exists('local_time')) {
    /** A stored UTC time, shown in the tenant's timezone. */
    function local_time(?CarbonInterface $time, string $format = 'd/m/Y H:i'): string
    {
        return $time?->copy()->setTimezone(tenant_timezone())->format($format) ?? '-';
    }
}

if (! function_exists('tenant_timezone')) {
    function tenant_timezone(): string
    {
        return app(TenantContext::class)->tenant()?->timezone ?? 'Europe/London';
    }
}
