<?php

namespace App\Tenancy;

use App\Models\Shop;
use App\Models\Tenant;
use Closure;

/**
 * Holds the tenant (and optionally the shop) the current request works for.
 * With no tenant set, tenant models refuse to run queries instead of returning
 * every tenant's rows.
 */
class TenantContext
{
    private ?Tenant $tenant = null;

    private ?Shop $shop = null;

    private bool $bypassed = false;

    public function set(Tenant $tenant, ?Shop $shop = null): void
    {
        $this->tenant = $tenant;
        $this->shop = null;
        $this->bypassed = false;

        if ($shop) {
            $this->setShop($shop);
        }
    }

    public function setShop(?Shop $shop): void
    {
        if ($shop && $shop->tenant_id !== $this->tenant?->id) {
            throw new CrossTenantAccess('The shop does not belong to the current tenant.');
        }

        $this->shop = $shop;
    }

    public function clear(): void
    {
        $this->tenant = null;
        $this->shop = null;
        $this->bypassed = false;
    }

    public function tenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function tenantId(): ?int
    {
        return $this->tenant?->id;
    }

    public function shop(): ?Shop
    {
        return $this->shop;
    }

    public function shopId(): ?int
    {
        return $this->shop?->id;
    }

    public function isBypassed(): bool
    {
        return $this->bypassed;
    }

    /** GOD Mode requests: see every tenant until the request ends. */
    public function bypass(): void
    {
        $this->clear();
        $this->bypassed = true;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAs(Tenant $tenant, Closure $callback, ?Shop $shop = null): mixed
    {
        return $this->restoring(function () use ($tenant, $callback, $shop) {
            $this->set($tenant, $shop);

            return $callback();
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withoutTenant(Closure $callback): mixed
    {
        return $this->restoring(function () use ($callback) {
            $this->bypass();

            return $callback();
        });
    }

    private function restoring(Closure $callback): mixed
    {
        $previous = [$this->tenant, $this->shop, $this->bypassed];

        try {
            return $callback();
        } finally {
            [$this->tenant, $this->shop, $this->bypassed] = $previous;
        }
    }
}
