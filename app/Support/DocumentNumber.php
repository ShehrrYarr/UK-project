<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\TenantModel;
use App\Tenancy\ShopScope;
use App\Tenancy\TenantContext;

/** Numbers such as PO-2026-0007, counted per tenant and year. Call inside a transaction. */
final class DocumentNumber
{
    /** @param  class-string<TenantModel>  $model */
    public static function next(string $model, string $column, string $prefix): string
    {
        // One number at a time per tenant.
        Tenant::whereKey(app(TenantContext::class)->tenantId())->lockForUpdate()->first();

        $start = $prefix.'-'.now(tenant_timezone())->format('Y').'-';
        $last = $model::withoutGlobalScope(ShopScope::class)->where($column, 'like', $start.'%')
            ->orderByRaw("length({$column}) desc")->orderByDesc($column)->lockForUpdate()->value($column);

        return $start.str_pad((string) ((int) substr($last ?? '', strlen($start)) + 1), 4, '0', STR_PAD_LEFT);
    }
}
