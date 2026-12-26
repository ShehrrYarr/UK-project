<?php

namespace App\Auth;

use App\Enums\UserRole;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps the two logins apart: the GOD guard only ever finds GOD users, and the
 * tenant guard only finds users of the tenant in the URL. A brand's login page
 * therefore cannot authenticate another brand's account, even with the same email.
 */
class ScopedUserProvider extends EloquentUserProvider
{
    public function __construct(Hasher $hasher, string $model, bool $god)
    {
        parent::__construct($hasher, $model);

        $this->withQuery(function (Builder $query) use ($god) {
            $query->withoutGlobalScope(TenantScope::class);

            if ($god) {
                $query->whereNull('tenant_id')->where('role', UserRole::God->value);

                return;
            }

            $query->whereNotNull('tenant_id')->where('role', '!=', UserRole::God->value);

            if ($tenantId = app(TenantContext::class)->tenantId()) {
                $query->where('tenant_id', $tenantId);
            }
        });
    }
}
