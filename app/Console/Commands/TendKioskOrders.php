<?php

namespace App\Console\Commands;

use App\Models\KioskOrder;
use App\Models\Tenant;
use App\Services\KioskOrderService;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class TendKioskOrders extends Command
{
    protected $signature = 'kiosk:tend';

    protected $description = 'Closes kiosk orders nobody paid for and finishes interrupted card payments';

    public function handle(TenantContext $context, KioskOrderService $orders): int
    {
        $late = KioskOrder::whereIn('state', [KioskOrder::PAYING, KioskOrder::WAITING])->where('expires_at', '<', now());
        foreach ($context->withoutTenant(fn () => Tenant::whereKey($late->distinct()->pluck('tenant_id'))->get()) as $tenant) {
            try {
                $context->runAs($tenant, fn () => $orders->tend());
            } catch (Throwable $e) {
                report($e); // one brand's problem must not hold up the others
            }
        }

        return self::SUCCESS;
    }
}
