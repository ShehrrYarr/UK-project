<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /** Demo data with well-known passwords. A live server uses "php artisan usfms:owner" instead. */
    public function run(TenantContext $context): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The demo data has public passwords, so it cannot be added to a live server. Use "php artisan usfms:owner".');
        }

        $context->withoutTenant(function () {
            User::factory()->role(UserRole::God)->create([
                'name' => 'Platform Owner',
                'email' => 'god@platform.co.uk',
            ]);
        });

        $this->call([DemoSeeder::class, DemoStorefrontSeeder::class, DemoOrdersSeeder::class, DemoTeamSeeder::class]);
    }
}
