<?php

namespace App\Http\Controllers\Api\Customer;

use App\Auth\Login;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerToken;
use App\Services\CustomerAccounts;
use App\Services\StoreCheckout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** A customer's account in the app. CustomerAccounts holds the rules, together with the website. */
class AccountController extends Controller
{
    use FindsShop;

    private const DEVICE = ['device_name' => 'nullable|string|max:100'];

    public function __construct(private CustomerAccounts $accounts, private StoreCheckout $checkout) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate($this->accounts->rules() + ['password' => CustomerAccounts::passwordRules()] + self::DEVICE, CustomerAccounts::messages());

        return $this->signedIn(Customer::create(Arr::except($data, 'device_name')), $data);
    }

    public function login(Request $request, Login $login): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:200'] + self::DEVICE);

        return $this->signedIn($login->check($data['email'], $data['password'], 'customer', []), $data);
    }

    /** Only this phone. */
    public function logout(Request $request): JsonResponse
    {
        $request->attributes->get('login')->delete();

        return response()->json(['ok' => true]);
    }

    public function forgot(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->accounts->sendReset($request->validate(['email' => 'required|email|max:255'])['email'])]);
    }

    public function show(): JsonResponse
    {
        return response()->json($this->describe($this->customer()));
    }

    public function update(Request $request): JsonResponse
    {
        $customer = $this->customer();
        $data = $request->validate($this->accounts->rules($customer) + ['current_password' => 'nullable|string|max:200'], CustomerAccounts::messages());
        $this->accounts->update($customer, Arr::except($data, 'current_password'), $data['current_password'] ?? '');

        return $this->show();
    }

    /** Signs out every other phone and browser. This phone gets a new token. */
    public function password(Request $request): JsonResponse
    {
        $data = $request->validate(['current_password' => 'required|string|max:200', 'password' => CustomerAccounts::passwordRules()]);
        $customer = $this->customer();
        $this->accounts->changePassword($customer, $data['current_password'], $data['password']);

        return response()->json(['token' => CustomerToken::issue($customer, $request->attributes->get('login')->device_name)]);
    }

    public function deleteAddress(int $address): JsonResponse
    {
        $this->customer()->addresses()->whereKey($address)->delete();

        return $this->show();
    }

    public function delete(Request $request): JsonResponse
    {
        $this->accounts->checkDelete($this->customer(), $request->validate(['current_password' => 'required|string|max:200'])['current_password']);
        $this->accounts->delete($this->customer());

        return response()->json(['ok' => true]);
    }

    private function signedIn(Customer $customer, array $data): JsonResponse
    {
        return response()->json(['token' => CustomerToken::issue($customer, $data['device_name'] ?? null)] + $this->describe($customer), 201);
    }

    /** @return array<string, mixed> */
    private function describe(Customer $customer): array
    {
        $points = $this->checkout->points($customer);
        $expiring = $points ? $customer->points()->usable()->whereNotNull('expires_at')->orderBy('expires_at')->first() : null;

        return [
            'customer' => $customer->only(['name', 'phone', 'email']),
            'points' => $points ? $points + ['worth' => intdiv($points['balance'], $points['step']) * $points['pence'],
                'expiring' => $expiring ? ['points' => $expiring->remaining, 'at' => $expiring->expires_at->toIso8601ZuluString()] : null] : null,
            'addresses' => $customer->addresses()->latest('updated_at')->get()->map(fn (CustomerAddress $address) => $address->only(['id', 'address_line1', 'address_line2', 'town', 'postcode', 'delivery_notes']))->all(),
        ];
    }
}
