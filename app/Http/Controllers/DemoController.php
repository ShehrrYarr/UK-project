<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Shop;
use App\Support\CurrentCustomer;
use App\Support\DemoLogins;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** The platform's own front page: what the system does, and the demo brand anyone can log in to. */
class DemoController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function page(): View
    {
        $number = preg_replace('/\D/', '', (string) config('services.whatsapp.number'));

        return view('landing.page', [
            'demo' => DemoLogins::tenant(),
            'whatsapp' => $number === '' ? null : "https://wa.me/{$number}?text=".rawurlencode(config('services.whatsapp.message')),
        ]);
    }

    /** Logs a visitor in with one click. Only the demo brand's listed logins can be opened this way. */
    public function login(string $role, CurrentCustomer $customers): RedirectResponse
    {
        abort_unless($tenant = DemoLogins::tenant(), 404);
        [$person, $shop] = $this->context->runAs($tenant, fn () => [DemoLogins::find($role), Shop::where('code', 'CAM')->first()]);
        if (! $person) {
            return redirect()->to(url('/').'#demo')->with('demo-problem', 'That login is not available right now. Please try another one.');
        }

        if ($person instanceof Customer) {
            $customers->login($person, false);

            return redirect()->to(url($tenant->slug.($shop ? "/menu/{$shop->id}" : '')));
        }
        Auth::guard('web')->login($person);
        session()->regenerate();
        session()->forget('impersonating');

        return redirect()->to(url("{$tenant->slug}/home"));
    }
}
