<?php

namespace App\Tenancy;

use LogicException;

class MissingTenantContext extends LogicException
{
    public static function for(string $model): self
    {
        return new self("No tenant is set while using [{$model}]. Set one with TenantContext::runAs(), or use TenantContext::withoutTenant() for platform-wide work.");
    }
}
