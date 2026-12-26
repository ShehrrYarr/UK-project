<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class TenantProvisioner
{
    public function __construct(private TenantContext $context) {}

    /**
     * Creates a brand with its owner and the standard UK VAT rates.
     *
     * @param  array<string, mixed>  $tenant
     * @param  array{name: string, email: string, password: string}  $owner
     */
    public function create(array $tenant, array $owner): Tenant
    {
        return DB::transaction(function () use ($tenant, $owner) {
            $tenant = Tenant::create($tenant)->refresh();

            $this->context->runAs($tenant, function () use ($owner) {
                $user = new User($owner + ['is_active' => true]);
                $user->role = UserRole::SuperAdmin;
                $user->save();

                foreach ([['Standard VAT', '20', true], ['Reduced Rate', '5', false], ['Zero Rated', '0', false]] as [$name, $rate, $default]) {
                    TaxRate::create(['name' => $name, 'rate' => $rate, 'is_default' => $default]);
                }
            });

            return $tenant;
        });
    }
}
