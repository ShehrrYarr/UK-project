<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ServesStorefront;
use App\Support\CurrentCustomer;
use App\Support\KioskSignIn;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/** Opened on a customer's phone by the QR code on a kiosk. */
class StoreKioskController extends Controller
{
    use ServesStorefront;

    public function __construct(private TenantContext $context, private CurrentCustomer $current) {}

    public function show(string $code): Response|RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        $visit = KioskSignIn::open($this->context->tenant()->id, $code);
        if ($visit && ! $this->current->get()) {
            session(['kiosk-code' => $code]); // StoreAccountController brings them back here

            return redirect()->route('store.login', ['next' => 'kiosk']);
        }

        return $this->page($visit, false);
    }

    public function confirm(string $code): Response|RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        if (! $customer = $this->current->get()) {
            return redirect()->route('store.kiosk', ['code' => $code]);
        }
        $visit = KioskSignIn::open($this->context->tenant()->id, $code);
        $done = $visit && KioskSignIn::confirm($this->context->tenant()->id, $code, $customer);
        session()->forget('kiosk-code');

        return $this->page($done ? $visit : null, $done);
    }

    private function page(?array $visit, bool $done): Response
    {
        return $this->private(response()->view('store.account.kiosk', ['s' => $this->storePage(), 'visit' => $visit, 'done' => $done, 'customer' => $this->current->get()]));
    }
}
