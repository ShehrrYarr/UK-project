<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(TenantContext $context): void
    {
        $context->withoutTenant(function () {
            User::factory()->role(UserRole::God)->create([
                'name' => 'Platform Owner',
                'email' => 'god@platform.co.uk',
            ]);
        });

        $this->call([DemoSeeder::class, DemoStorefrontSeeder::class]);
    }
}
