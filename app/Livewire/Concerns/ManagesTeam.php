<?php

namespace App\Livewire\Concerns;

use App\Exceptions\PosException;
use App\Models\Shop;
use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Auth;

/** For the attendance pages. The rules are in App\Services\Team, shared with the staff app. */
trait ManagesTeam
{
    use InteractsWithUi;

    protected function me(): User
    {
        return Auth::guard('web')->user();
    }

    protected function shop(): Shop
    {
        return app(TenantContext::class)->shop();
    }

    /** Shows why something cannot be done. True when it was done. */
    protected function attempt(Closure $do, ?string $done = null, ?string $modal = null): bool
    {
        try {
            $do();
        } catch (PosException $e) {
            $this->toast($e->getMessage(), 'error');

            return false;
        }
        if ($modal) {
            $this->closeModal($modal);
        }
        if ($done) {
            $this->toast($done);
        }

        return true;
    }
}
