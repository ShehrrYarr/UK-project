<?php

namespace App\Console\Commands;

use App\Models\OnlineOrder;
use App\Models\Tenant;
use App\Services\DeliveryService;
use App\Services\OnlineOrderService;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class TendOnlineOrders extends Command
{
    protected $signature = 'online:tend';

    protected $description = 'Closes online orders nobody accepted or paid for, finishes interrupted card payments and checks on couriers';

    public function handle(TenantContext $context, OnlineOrderService $orders, DeliveryService $deliveries): int
    {
        $tenants = $context->withoutTenant(fn () => Tenant::whereKey(OnlineOrder::unfinished()->distinct()->pluck('tenant_id'))->get());
        foreach ($tenants as $tenant) {
            try {
                $context->runAs($tenant, function () use ($orders, $deliveries) {
                    $orders->tend();
                    $deliveries->tend();
                });
            } catch (Throwable $e) {
                report($e); // one brand's problem must not hold up the others
            }
        }

        return self::SUCCESS;
    }
}
