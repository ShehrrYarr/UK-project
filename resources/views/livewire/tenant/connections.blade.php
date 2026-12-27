<?php

use App\Couriers\{CourierFailed, UberDirect};
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\Integration;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Component;

/** The brand's own accounts for deliveries and texts. Saved keys never come back to the browser. */
new class extends Component
{
    use InteractsWithUi;

    /** key => [label, example, rules, hidden] */
    private const UBER = [
        'customer_id' => ['Customer ID', 'From the Developers page', 'regex:/^[\w-]{10,60}$/', false],
        'client_id' => ['Client ID', '', 'regex:/^[\w-]{10,100}$/', false],
        'client_secret' => ['Client secret', '', 'regex:/^[\w-]{10,200}$/', true],
        'signing_key' => ['Webhook signing key', '', 'max:200', true],
    ];

    private const TWILIO = [
        'account_sid' => ['Account SID', 'AC...', 'regex:/^AC[0-9a-f]{32}$/i', false],
        'auth_token' => ['Auth token', '', 'regex:/^[0-9a-f]{32}$/i', true],
        'from' => ['Sender', '+447... or your brand name', 'regex:/^(\+[1-9]\d{6,14}|(?=.*[A-Za-z])[A-Za-z0-9 ]{1,11})$/', false],
    ];

    /** @var array<string, string> */
    public array $uber = ['customer_id' => '', 'client_id' => '', 'client_secret' => '', 'signing_key' => ''];

    /** @var array<string, string> */
    public array $twilio = ['account_sid' => '', 'auth_token' => '', 'from' => ''];

    public function with(TenantContext $context): array
    {
        return [
            'cards' => ['uber' => ['Uber Direct', self::UBER], 'twilio' => ['Twilio text messages', self::TWILIO]],
            'saved' => Integration::whereIn('provider', ['uber', 'twilio'])->get()->keyBy('provider'),
            'webhook' => $context->tenant()->address('uber/webhook'),
        ];
    }

    public function save(string $provider): void
    {
        abort_unless(in_array($provider, ['uber', 'twilio'], true), 404);
        if (app(TenantContext::class)->tenant()->is_demo) {
            $this->toast('Anyone can log in to the demo, so it does not store real keys. It uses test services instead.', 'info');

            return;
        }
        $fields = $provider === 'uber' ? self::UBER : self::TWILIO;
        $this->{$provider} = array_map(trim(...), array_intersect_key($this->{$provider}, $fields));
        $saved = Integration::where('provider', $provider)->first();
        $rules = $names = $messages = [];
        foreach ($fields as $key => [$label, , $rule]) {
            $rules["{$provider}.{$key}"] = [$saved || $key === 'signing_key' ? 'nullable' : 'required', 'string', $rule];
            $names["{$provider}.{$key}"] = strtolower($label);
            $messages["{$provider}.{$key}.regex"] = "This does not look like the {$label}. Copy it again.";
        }
        $this->validate($rules, $messages, $names);

        $keys = array_filter($this->{$provider}) + ($saved?->credentials ?? []) + array_fill_keys(array_keys($fields), '');
        $problem = $provider === 'uber' ? $this->uberProblem($keys) : $this->twilioProblem($keys);
        if ($problem) {
            $this->addError($provider.'.'.array_key_first($fields), $problem);

            return;
        }
        Integration::updateOrCreate(['provider' => $provider], ['credentials' => $keys, 'is_active' => true]);
        $this->reset($provider);
        $this->toast('Connected.');
    }

    /** The keys stay, because a delivery on its way still needs them. */
    public function toggle(string $provider): void
    {
        $integration = Integration::whereIn('provider', ['uber', 'twilio'])->where('provider', $provider)->firstOrFail();
        $integration->update(['is_active' => ! $integration->is_active]);
        $this->toast($integration->is_active ? 'Turned on.' : 'Turned off.');
    }

    private function uberProblem(array $keys): ?string
    {
        try {
            (new UberDirect($keys))->check();
        } catch (CourierFailed $e) {
            return $e->getMessage();
        }

        return null;
    }

    private function twilioProblem(array $keys): ?string
    {
        try {
            $response = Http::withBasicAuth($keys['account_sid'], $keys['auth_token'])->timeout(15)->get("https://api.twilio.com/2010-04-01/Accounts/{$keys['account_sid']}.json");
        } catch (ConnectionException) {
            return 'Twilio could not be reached. Try again shortly.';
        }

        return $response->successful() ? null : 'Twilio did not accept these keys.';
    }
}; ?>

<div class="row">
    @foreach ($cards as $provider => [$name, $fields])
        @php($account = $saved[$provider] ?? null)
        <div class="col-xl-6" wire:key="{{ $provider }}">
            <form class="card" wire:submit="save('{{ $provider }}')">
                <div class="card-header hstack justify-content-between">
                    <h5 class="card-title mb-0">{{ $name }} <x-ui.badge :color="$account?->is_active ? 'success' : 'secondary'">{{ $account ? ($account->is_active ? 'On' : 'Off') : 'Not connected' }}</x-ui.badge></h5>
                    @if ($account) <button type="button" class="btn btn-sm btn-light" wire:click="toggle('{{ $provider }}')">{{ $account->is_active ? 'Turn off' : 'Turn on' }}</button> @endif
                </div>
                <div class="card-body">
                    <p class="text-muted">
                        @if ($provider === 'uber') Staff can send a paid order with an Uber courier instead of your own driver. They see the price before booking, and Uber charges your own account. Find the keys in the Developers tab of your Uber Direct dashboard.
                        @else Customers get a text when their order is confirmed, ready or on its way, or cancelled. Twilio charges your own account for each text. Emails are always sent and are free. Find the keys at console.twilio.com. @endif
                    </p>
                    @foreach ($fields as $key => [$label, $example, , $hidden])
                        <x-ui.input col="mb-4" :label="$label" model="{{ $provider }}.{{ $key }}" :type="$hidden ? 'password' : 'text'" autocomplete="off" :placeholder="$account?->masked($key) ?: $example"
                            :hint="$key === 'signing_key' ? 'Recommended. Lets Uber tell you about each step at once. Without it the status is checked every minute.' : null" />
                    @endforeach
                    @if ($provider === 'uber')
                        <div class="mb-4"><label class="form-label" for="uber-webhook">Webhook address, for the event event.delivery_status</label><input id="uber-webhook" class="form-control" readonly value="{{ $webhook }}" x-on:focus="$event.target.select()"></div>
                    @endif
                    @if ($account) <p class="text-muted">Leave a field empty to keep its saved value.</p> @endif
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">{{ $account ? 'Save changes' : 'Connect' }}</button>
                </div>
            </form>
        </div>
    @endforeach
</div>
