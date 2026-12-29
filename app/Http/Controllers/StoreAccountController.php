<?php

namespace App\Http\Controllers;

use App\Auth\Login;
use App\Http\Controllers\Concerns\ServesStorefront;
use App\Models\Customer;
use App\Models\Shop;
use App\Services\CustomerAccounts;
use App\Services\LoyaltyService;
use App\Support\CurrentCustomer;
use App\Support\ResetToken;
use App\Support\StoreVisit;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Customer accounts: optional, and separate for every brand. */
class StoreAccountController extends Controller
{
    use ServesStorefront;

    public function __construct(private CustomerAccounts $accounts, private CurrentCustomer $current) {}

    public function show(LoyaltyService $loyalty): Response|RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        if (! $customer = $this->current->get()) {
            return redirect()->route('store.login');
        }

        return $this->view('store.account.show', [
            'customer' => $customer, 'rules' => $loyalty->rules(), 'balance' => $loyalty->balance($customer),
            'expiring' => $customer->points()->usable()->whereNotNull('expires_at')->orderBy('expires_at')->first(),
            'orders' => $customer->orders()->with(['shop', 'order', 'driver', 'review'])->whereNotNull('placed_at')->latest('placed_at')->limit(20)->get(),
            'addresses' => $customer->addresses()->latest('updated_at')->get(),
        ]);
    }

    /** @param  string  $form  login | register | forgot */
    public function form(string $form): Response|RedirectResponse
    {
        abort_unless($this->isOpen(), 404);

        return $this->current->get() ? redirect()->route('store.account') : $this->view("store.account.{$form}");
    }

    public function login(Request $request, Login $login): RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        $data = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:200']);
        $login->attempt('customer', $data['email'], $data['password'], $request->boolean('remember'), []);
        $this->current->login(Auth::guard('customer')->user(), $request->boolean('remember'));

        return $this->onwards($request);
    }

    public function register(Request $request): RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        $data = $request->validate($this->accounts->rules() + ['password' => CustomerAccounts::passwordRules()], CustomerAccounts::messages());
        $this->current->login(Customer::create($data), $request->boolean('remember'));

        return $this->onwards($request);
    }

    public function logout(): RedirectResponse
    {
        $this->current->logout();

        return redirect()->route('store.home');
    }

    public function sendReset(Request $request): RedirectResponse
    {
        abort_unless($this->isOpen(), 404);

        return back()->with('done', $this->accounts->sendReset($request->validate(['email' => 'required|email|max:255'])['email']));
    }

    public function resetForm(string $token): Response
    {
        abort_unless($this->isOpen(), 404);

        return $this->view('store.account.reset', ['token' => $token, 'valid' => ResetToken::customer($token) !== null]);
    }

    public function reset(Request $request, string $token): RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        $password = $request->validate(['password' => CustomerAccounts::passwordRules()])['password'];
        if (! $customer = ResetToken::customer($token)) {
            return back(); // the page explains that the link has run out
        }
        $this->accounts->setPassword($customer, $password);
        $this->current->login($customer, false);

        return redirect()->route('store.account')->with('done', 'Your new password is saved.');
    }

    public function update(Request $request): RedirectResponse
    {
        $customer = $this->customer();
        $data = $request->validateWithBag('details', $this->accounts->rules($customer) + ['current_password' => 'nullable|string|max:200'], CustomerAccounts::messages());
        $this->inBag('details', fn () => $this->accounts->update($customer, Arr::except($data, 'current_password'), $data['current_password'] ?? ''));

        return back()->with('done', 'Your details are saved.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $customer = $this->customer();
        $data = $request->validateWithBag('password', ['current_password' => 'required|string|max:200', 'password' => CustomerAccounts::passwordRules()]);
        $this->inBag('password', fn () => $this->accounts->changePassword($customer, $data['current_password'], $data['password']));
        $this->current->login($customer, false);

        return redirect()->route('store.account')->with('done', 'Your new password is saved. Other devices are logged out.');
    }

    public function deleteAddress(int $address): RedirectResponse
    {
        $this->customer()->addresses()->whereKey($address)->delete();

        return back()->with('done', 'Address removed.');
    }

    public function delete(Request $request): RedirectResponse
    {
        $customer = $this->customer();
        $this->inBag('delete', fn () => $this->accounts->checkDelete($customer, (string) $request->input('current_password')));
        $this->current->logout();
        $this->accounts->delete($customer);

        return redirect()->route('store.home');
    }

    /** Puts an old order back in the basket, at the shop it came from. */
    public function again(StoreVisit $visit, string $token): RedirectResponse
    {
        $online = $this->customer()->orders()->where('token', $token)->firstOrFail();
        $shop = Shop::with(['hours', 'deliveryAreas'])->find($online->shop_id);
        if (! $shop?->offersAny()) {
            return back()->with('problem', 'That shop is not taking online orders any more.');
        }
        $visit->choose($shop, $online->postcode);
        session(['store-refill' => ['shop_id' => $online->shop_id, 'items' => $online->cart]]);

        return redirect()->route('store.menu');
    }

    private function customer(): Customer
    {
        abort_unless($this->isOpen(), 404);

        return $this->current->get() ?? abort(redirect()->route('store.login'));
    }

    /** Each form on the account page shows only its own mistakes. */
    private function inBag(string $bag, Closure $try): void
    {
        try {
            $try();
        } catch (ValidationException $e) {
            throw $e->errorBag($bag);
        }
    }

    private function onwards(Request $request): RedirectResponse
    {
        if ($request->input('next') === 'kiosk' && $code = session('kiosk-code')) {
            return redirect()->route('store.kiosk', ['code' => $code]);
        }

        return redirect()->route($request->input('next') === 'checkout' ? 'store.checkout' : 'store.account');
    }

    /** @param  array<string, mixed>  $data */
    private function view(string $view, array $data = []): Response
    {
        return $this->private(response()->view($view, ['s' => $this->storePage()] + $data));
    }
}
