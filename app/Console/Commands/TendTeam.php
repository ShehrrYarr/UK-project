<?php

namespace App\Console\Commands;

use App\Models\StaffNotice;
use App\Models\Tenant;
use App\Services\Team\StaffTasks;
use App\Services\Team\TimeClock;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class TendTeam extends Command
{
    private const NOTICE_DAYS = 60;

    protected $signature = 'team:tend {--tidy : Delete old task photos and notices instead}';

    protected $description = 'Reminds people to clock out, and closes attendance that nobody closed';

    public function handle(TenantContext $context, TimeClock $clock, StaffTasks $tasks): int
    {
        foreach ($context->withoutTenant(fn () => Tenant::where('is_active', true)->get()) as $tenant) {
            try {
                $context->runAs($tenant, function () use ($clock, $tasks) {
                    if ($this->option('tidy')) {
                        $tasks->deleteOldPhotos();
                        StaffNotice::where('created_at', '<', now()->subDays(self::NOTICE_DAYS))->delete();
                    } else {
                        $clock->tend();
                    }
                });
            } catch (Throwable $e) {
                report($e); // one brand's problem must not hold up the others
            }
        }

        return self::SUCCESS;
    }
}
