<?php

use App\Auth\Login;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\{Layout, Title, Validate};
use Livewire\Volt\Component;

new #[Layout('layouts.auth')] #[Title('GOD Mode login')] class extends Component
{
    #[Validate('required|email')]
    public string $email = '';

    #[Validate('required')]
    public string $password = '';

    public bool $remember = false;

    public function mount(): void
    {
        if (Auth::guard('god')->check()) {
            $this->redirectRoute('god.dashboard');
        }
    }

    public function login(Login $login): void
    {
        $this->validate();
        $login->attempt('god', $this->email, $this->password, $this->remember);
        $this->redirectIntended(route('god.dashboard'));
    }
}; ?>

<x-ui.login-form :heading="config('app.name').' GOD Mode'" />
