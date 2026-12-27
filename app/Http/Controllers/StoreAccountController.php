<?php

namespace App\Http\Controllers;

use App\Auth\Login;
use App\Exceptions\PostcodeLookupFailed;
use App\Http\Controllers\Concerns\ServesStorefront;
use App\Mail\PasswordReset;
use App\Models\Customer;
use App\Models\Shop;
use App\Services\DeliveryQuoter;
use App\Services\LoyaltyService;
use App\Support\CurrentCustomer;
use App\Support\DemoLogins;
use App\Support\ResetToken;
use App\Support\StoreVisit;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Customer accounts: optional, and separate for every brand. */
class StoreAccountController extends Controller
{
    use ServesStorefront;

    public function __construct(private TenantContext $context, private CurrentCustomer $current) {}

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
        $data = $request->validate($this->details() + ['password' => ['required', 'string', 'max:200', Password::min(8)]], $this->messages());
        $this->current->login(Customer::create($data), $request->boolean('remember'));

        return $this->onwards($request);
    }

    public function logout(): RedirectResponse
    {
        $this->current->logout();

        return redirect()->route('store.home');
    }

    /** Says the same whether or not the address has an account. */
    public function sendReset(Request $request): RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        $email = $request->validate(['email' => 'required|email|max:255'])['email'];
        $tenant = $this->context->tenant();
        if ($tenant->is_demo) {
            return back()->with('done', 'The demo sends no emails. The demo page shows a login you can use.');
        }
        if ($customer = Customer::where('email', $email)->first()) {
            $link = $tenant->address('account/reset/'.ResetToken::make($customer));
            defer(fn () => rescue(fn () => Mail::to($customer->email)->send(new PasswordReset($tenant, $customer->name, $link))));
        }

        return back()->with('done', 'If that address has an account, a link to choose a new password is on its way. It works for one hour.');
    }

    public function resetForm(string $token): Response
    {
        abort_unless($this->isOpen(), 404);

        return $this->view('store.account.reset', ['token' => $token, 'valid' => ResetToken::customer($token) !== null]);
    }

    public function reset(Request $request, string $token): RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        $password = $request->validate(['password' => ['required', 'string', 'max:200', Password::min(8)]])['password'];
        if (! $customer = ResetToken::customer($token)) {
            return back(); // the page explains that the link has run out
        }
        $this->changePassword($customer, $password);

        return redirect()->route('store.account')->with('done', 'Your new password is saved.');
    }

    public function update(Request $request): RedirectResponse
    {
        $customer = $this->customer();
        $data = $request->validateWithBag('details', $this->details($customer) + ['current_password' => 'nullable|string|max:200'], $this->messages());
        // The email address is what resets the password, so changing it needs the password.
        if (Str::lower($data['email']) !== Str::lower($customer->email)) {
            $this->checkPassword($customer, $data['current_password'] ?? '', 'details');
            $this->refuseForDemo($customer, 'email', 'details');
        }
        $customer->update(Arr::except($data, 'current_password'));

        return back()->with('done', 'Your details are saved.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $customer = $this->customer();
        $data = $request->validateWithBag('password', ['current_password' => 'required|string|max:200', 'password' => ['required', 'string', 'max:200', Password::min(8)]]);
        $this->checkPassword($customer, $data['current_password'], 'password');
        $this->refuseForDemo($customer, 'password', 'password');
        $this->changePassword($customer, $data['password']);

        return redirect()->route('store.account')->with('done', 'Your new password is saved. Other devices are logged out.');
    }

    public function deleteAddress(int $address): RedirectResponse
    {
        $this->customer()->addresses()->whereKey($address)->delete();

        return back()->with('done', 'Address removed.');
    }

    /** Orders stay, because the shop must keep its sales records, but no longer point to a person's account. */
    public function delete(Request $request): RedirectResponse
    {
        $customer = $this->customer();
        $this->checkPassword($customer, (string) $request->input('current_password'), 'delete');
        $this->refuseForDemo($customer, 'current_password', 'delete');
        $this->current->logout();
        DB::transaction(function () use ($customer) {
            $customer->orders()->update(['customer_id' => null]);
            $customer->delete(); // addresses and points go with it
        });

        return redirect()->route('store.home');
    }

    /** Puts an old order back in the basket, at the shop it came from. */
    public function again(StoreVisit $visit, DeliveryQuoter $quoter, string $token): RedirectResponse
    {
        $online = $this->customer()->orders()->where('token', $token)->firstOrFail();
        $shop = Shop::with(['hours', 'deliveryAreas'])->find($online->shop_id);
        if ($shop?->id !== $visit->shop()?->id || $visit->service() !== $online->service) {
            $quote = null;
            if ($online->isDelivery() && $shop?->offers('delivery')) {
                try {
                    $quote = $quoter->quote($shop, $online->postcode);
                } catch (PostcodeLookupFailed) {
                    // Collection still works below.
                }
            }
            if ($quote) {
                $visit->choose($shop, 'delivery', $quote['postcode'], ['fee' => $quote['fee'], 'min_order' => $quote['min_order']]);
            } elseif ($shop?->offers('collection')) {
                $visit->choose($shop, 'collection', $online->postcode, null);
            } else {
                return back()->with('problem', 'That shop is not taking online orders any more.');
            }
        }
        session(['store-refill' => ['shop_id' => $online->shop_id, 'items' => $online->cart]]);

        return redirect()->route('store.menu');
    }

    private function customer(): Customer
    {
        abort_unless($this->isOpen(), 404);

        return $this->current->get() ?? abort(redirect()->route('store.login'));
    }

    private function changePassword(Customer $customer, string $password): void
    {
        $customer->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save(); // ends every other login
        $this->current->login($customer, false);
    }

    private function checkPassword(Customer $customer, string $password, string $bag): void
    {
        if (! Hash::check($password, $customer->password)) {
            throw ValidationException::withMessages(['current_password' => 'That is not your current password.'])->errorBag($bag);
        }
    }

    private function refuseForDemo(Customer $customer, string $field, string $bag): void
    {
        if (DemoLogins::isLocked($customer)) {
            throw ValidationException::withMessages([$field => 'Visitors share this demo account, so this stays as it is. Create your own account to try it.'])->errorBag($bag);
        }
    }

    /** @return array<string, mixed> */
    private function details(?Customer $customer = null): array
    {
        return [
            'name' => 'required|string|max:100', 'phone' => ['required', 'regex:/^\+?[0-9 ()-]{10,20}$/'],
            'email' => ['required', 'email', 'max:255', Rule::unique('customers')->where('tenant_id', $this->context->tenantId())->ignore($customer)],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return ['phone.regex' => 'Enter a phone number we can call, such as 07700 900123.', 'email.unique' => 'That email address already has an account. Log in, or reset your password.'];
    }

    private function onwards(Request $request): RedirectResponse
    {
        return redirect()->route($request->input('next') === 'checkout' ? 'store.checkout' : 'store.account');
    }

    /** @param  array<string, mixed>  $data */
    private function view(string $view, array $data = []): Response
    {
        return $this->private(response()->view($view, ['s' => $this->storePage()] + $data));
    }
}
