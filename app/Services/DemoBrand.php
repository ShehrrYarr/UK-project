<?php

namespace App\Services;

use App\Exceptions\PosException;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\DemoStorefrontSeeder;
use Database\Seeders\DemoTeamSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Sets up the brand visitors try out, or puts it back to how it started. No other brand is touched. */
class DemoBrand
{
    public const SLUG = 'burger-craft-uk';

    public function __construct(private TenantContext $context) {}

    public function exists(): bool
    {
        return Tenant::withTrashed()->where('is_demo', true)->exists();
    }

    public function reset(): void
    {
        $lock = Cache::lock('demo-reset', 600);
        if (! $lock->get()) {
            throw new PosException('The demo is already being reset. Give it a minute.', 'demo_busy', 409);
        }
        // It takes longer than an ordinary page, and must not stop halfway if the browser is closed.
        set_time_limit(600);
        ignore_user_abort(true);
        $mailer = config('mail.default');
        $clock = Carbon::getTestNow();

        try {
            // If anything goes wrong the old demo is still there.
            $old = $this->context->withoutTenant(fn () => DB::transaction(function () {
                $old = Tenant::withTrashed()->where('is_demo', true)->lockForUpdate()->get();
                if (Tenant::withTrashed()->where('slug', self::SLUG)->where('is_demo', false)->exists()) {
                    throw new PosException('A real brand already uses the address /'.self::SLUG.', so the demo cannot be set up there.', 'demo_address');
                }
                $old->each(fn (Tenant $tenant) => $this->erase($tenant));
                foreach ([DemoSeeder::class, DemoStorefrontSeeder::class, DemoOrdersSeeder::class, DemoTeamSeeder::class] as $seeder) {
                    app($seeder)->setContainer(app())->__invoke();
                }

                return $old;
            }));
            foreach ($old as $tenant) {
                Storage::disk('public')->deleteDirectory("menu/{$tenant->id}");
                Storage::disk('public')->deleteDirectory("storefront/{$tenant->id}");
                Storage::disk('public')->deleteDirectory("tv/{$tenant->id}");
                Storage::disk('local')->deleteDirectory("team/{$tenant->id}");
                if ($tenant->logo_path) {
                    Storage::disk('public')->delete($tenant->logo_path);
                }
            }
        } finally {
            Carbon::setTestNow($clock);
            config(['mail.default' => $mailer]);
            $lock->release();
        }
    }

    /** Every table of a brand has its tenant_id, so nothing else can match. */
    private function erase(Tenant $tenant): void
    {
        $tables = DB::table('information_schema.columns')->where('table_schema', DB::getDatabaseName())->where('column_name', 'tenant_id')
            ->selectRaw('table_name as name')->pluck('name'); // MySQL 8 returns the bare column name in capitals
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($tables as $table) {
                DB::table($table)->where('tenant_id', $tenant->id)->delete();
            }
            DB::table('tenants')->where('id', $tenant->id)->where('is_demo', true)->delete();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
