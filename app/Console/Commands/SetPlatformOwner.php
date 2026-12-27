<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/** The first login of a new server, and the way back in when that password is lost. */
class SetPlatformOwner extends Command
{
    protected $signature = 'usfms:owner';

    protected $description = 'Create the platform owner for /god/login, or give an existing one a new password';

    public function handle(TenantContext $context): int
    {
        $email = text('Email address', required: true, validate: ['email' => 'required|email|max:255']);
        $owner = $context->withoutTenant(fn () => User::where('role', UserRole::God)->where('email', $email)->first());
        $name = $owner?->name ?? text('Name', required: true, validate: ['name' => 'required|string|max:100']);
        $new = password($owner ? "New password for {$owner->name}" : 'Password', required: true, hint: 'At least 12 characters.',
            validate: fn (string $value) => Validator::make(['password' => $value], ['password' => Password::min(12)])->errors()->first() ?: null);
        if (password('The same password again', required: true) !== $new) {
            $this->components->error('The passwords are not the same. Nothing was changed.');

            return self::FAILURE;
        }

        $context->withoutTenant(function () use ($owner, $name, $email, $new) {
            $user = $owner ?? new User(['name' => $name, 'email' => $email]);
            $user->role = UserRole::God;
            $user->fill(['password' => $new, 'is_active' => true])->save();
        });
        $this->components->info(($owner ? 'New password saved. ' : 'Owner created. ').'Log in at '.url('god/login'));

        return self::SUCCESS;
    }
}
