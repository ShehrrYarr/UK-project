<?php

use App\Auth\Login;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\{Layout, Title, Validate};
use Livewire\Volt\Component;

new #[Layout('layouts.auth')] #[Title('Log in')] class extends Component
{
    #[Validate('required|email')]
    public string $email = '';

    #[Validate('required')]
    public string $password = '';

    public bool $remember = false;

    public function mount(): void
    {
        if (Auth::guard('web')->check()) {
            $this->redirectRoute('tenant.home');
        }
    }

    public function login(Login $login): void
    {
        $this->validate();
        $login->attempt('web', $this->email, $this->password, $this->remember);
        session()->forget('impersonating');

        // Only return to a page of this same tenant.
        $home = route('tenant.home');
        $intended = session()->pull('url.intended', $home);
        $this->redirect(str_starts_with($intended, Str::beforeLast($home, 'home')) ? $intended : $home);
    }

    public function with(TenantContext $context): array
    {
        return ['tenant' => $context->tenant()];
    }
}; ?>

<x-ui.login-form :heading="$tenant->name" :logo="$tenant->logoUrl()" />
