<?php

namespace App\Services;

use App\Mail\PasswordReset;
use App\Models\Customer;
use App\Models\KioskOrder;
use App\Support\DemoLogins;
use App\Support\ResetToken;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Customer accounts of the current brand, for the website and the customer app. */
class CustomerAccounts
{
    public const PHONE = 'regex:/^\+?[0-9 ()-]{10,20}$/';

    public const PHONE_HINT = 'Enter a phone number we can call, such as 07700 900123.';

    public function __construct(private TenantContext $context) {}

    /** @return array<string, mixed> validation rules for a person's details */
    public function rules(?Customer $customer = null): array
    {
        return [
            'name' => 'required|string|max:100', 'phone' => ['required', self::PHONE],
            'email' => ['required', 'email', 'max:255', Rule::unique('customers')->where('tenant_id', $this->context->tenantId())->ignore($customer)],
        ];
    }

    /** @return array<int, mixed> */
    public static function passwordRules(): array
    {
        return ['required', 'string', 'max:200', Password::min(8)];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['phone.regex' => self::PHONE_HINT, 'email.unique' => 'That email address already has an account. Log in, or reset your password.'];
    }

    /**
     * The email address is what resets the password, so changing it needs the password.
     *
     * @param  array<string, mixed>  $details  validated with rules()
     */
    public function update(Customer $customer, array $details, string $password): void
    {
        if (Str::lower($details['email']) !== Str::lower($customer->email)) {
            $this->checkPassword($customer, $password);
            $this->refuseForDemo($customer, 'email');
        }
        $customer->update($details);
    }

    public function changePassword(Customer $customer, string $current, string $new): void
    {
        $this->checkPassword($customer, $current);
        $this->refuseForDemo($customer, 'password');
        $this->setPassword($customer, $new);
    }

    /** Ends every other login, in browsers and in the app. */
    public function setPassword(Customer $customer, string $password): void
    {
        DB::transaction(function () use ($customer, $password) {
            $customer->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $customer->tokens()->delete();
        });
    }

    /** What to tell the person is the same whether or not the address has an account. */
    public function sendReset(string $email): string
    {
        $tenant = $this->context->tenant();
        if ($tenant->is_demo) {
            return 'The demo sends no emails. The demo page shows a login you can use.';
        }
        if ($customer = Customer::where('email', $email)->first()) {
            $link = $tenant->address('account/reset/'.ResetToken::make($customer));
            defer(fn () => rescue(fn () => Mail::to($customer->email)->send(new PasswordReset($tenant, $customer->name, $link))));
        }

        return 'If that address has an account, a link to choose a new password is on its way. It works for one hour.';
    }

    /** Whether this person may delete the account. Call it before logging them out. */
    public function checkDelete(Customer $customer, string $password): void
    {
        $this->checkPassword($customer, $password);
        $this->refuseForDemo($customer, 'current_password');
    }

    /** Orders stay, because the shop must keep its sales records, but no longer point to a person's account. */
    public function delete(Customer $customer): void
    {
        DB::transaction(function () use ($customer) {
            $customer->orders()->update(['customer_id' => null]);
            KioskOrder::where('customer_id', $customer->id)->update(['customer_id' => null]);
            $customer->delete(); // addresses, points and app logins go with it
        });
    }

    private function checkPassword(Customer $customer, string $password): void
    {
        if (! Hash::check($password, $customer->password)) {
            throw ValidationException::withMessages(['current_password' => 'That is not your current password.']);
        }
    }

    private function refuseForDemo(Customer $customer, string $field): void
    {
        if (DemoLogins::isLocked($customer)) {
            throw ValidationException::withMessages([$field => 'Visitors share this demo account, so this stays as it is. Create your own account to try it.']);
        }
    }
}
