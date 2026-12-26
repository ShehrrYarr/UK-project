<?php

namespace App\Console\Commands;

use App\Models\OnlineOrder;
use App\Models\Tenant;
use App\Services\OnlineOrderService;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class TendOnlineOrders extends Command
{
    protected $signature = 'online:tend';

    protected $description = 'Closes online orders nobody accepted or paid for, and finishes card payments that were interrupted';

    public function handle(TenantContext $context, OnlineOrderService $orders): int
    {
        $tenants = $context->withoutTenant(fn () => Tenant::whereKey(OnlineOrder::unfinished()->distinct()->pluck('tenant_id'))->get());
        foreach ($tenants as $tenant) {
            try {
                $context->runAs($tenant, fn () => $orders->tend());
            } catch (Throwable $e) {
                report($e); // one brand's problem must not hold up the others
            }
        }

        return self::SUCCESS;
    }
}
