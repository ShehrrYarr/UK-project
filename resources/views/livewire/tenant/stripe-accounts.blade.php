<?php

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Shop, StripeAccount};
use App\Payments\{PaymentFailed, StripeGateway};
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\{Rule, ValidationException};
use Livewire\Volt\Component;

/** Part of Settings, so only the Super Admin gets here. Whoever changes this decides where the money goes. */
new class extends Component
{
    use InteractsWithUi;

    private const BLANK = ['name' => '', 'public_key' => '', 'secret_key' => '', 'webhook_secret' => ''];

    public ?int $editing = null;

    /** Only what was typed just now. Saved keys never come back to the browser. @var array<string, string> */
    public array $form = self::BLANK;

    /** Who uses the account in the form: 'all' branches of today, 'some' of them, or not chosen yet. */
    public string $use = '';

    /** The branches ticked for 'some'. @var array<int, int|string> */
    public array $picked = [];

    /** Account by shop, as chosen on the screen. Nothing changes before "Save branches". @var array<int, int|string> */
    public array $branches = [];

    public function mount(): void
    {
        $this->branches = Shop::pluck('stripe_account_id', 'id')->map(fn (?int $id) => $id ?? '')->all();
    }

    public function with(): array
    {
        return [
            'accounts' => StripeAccount::withCount(['shops', 'onlineOrders'])->orderBy('name')->get(),
            'shops' => Shop::orderBy('name')->get(['id', 'name', 'online_enabled', 'stripe_account_id']),
            'isDemo' => app(TenantContext::class)->tenant()->is_demo,
            'current' => $this->editing ? StripeAccount::find($this->editing) : null,
        ];
    }

    public function edit(?int $id = null): void
    {
        $account = $id ? StripeAccount::findOrFail($id) : null;
        $this->editing = $account?->id;
        $this->form = ['name' => $account->name ?? ''] + self::BLANK;
        $this->showBranchesOf($account);
        $this->openModal('stripe-account');
    }

    public function save(): void
    {
        $saved = $this->editing ? StripeAccount::findOrFail($this->editing) : null;
        $this->form = array_map(fn ($value) => trim((string) $value), $this->form);
        $required = $saved ? 'nullable' : 'required';
        $data = $this->validate([
            'form.name' => ['required', 'string', 'max:60', Rule::unique('stripe_accounts', 'name')->where('tenant_id', app(TenantContext::class)->tenantId())->ignore($saved?->id)],
            'form.public_key' => [$required, 'string', 'max:255', 'regex:/^pk_(test|live)_\w+$/'],
            'form.secret_key' => [$required, 'string', 'max:255', 'regex:/^(sk|rk)_(test|live)_\w+$/'],
            'form.webhook_secret' => ['nullable', 'string', 'max:255', 'regex:/^whsec_\S+$/'],
            'use' => 'required|in:all,some',
            'picked' => 'array',
            'picked.*' => Rule::in(Shop::pluck('id')->all()),
        ], [
            'use.required' => 'Choose who uses this account.', 'picked.*' => 'This branch does not exist any more. Reload the page.',
            'form.name.unique' => 'You already have an account with this name.',
            'form.public_key.regex' => 'This key starts with pk_test_ or pk_live_.', 'form.secret_key.regex' => 'This key starts with sk_test_ or sk_live_.',
            'form.webhook_secret.regex' => 'This secret starts with whsec_.',
        ], ['form.name' => 'name', 'form.public_key' => 'publishable key', 'form.secret_key' => 'secret key', 'form.webhook_secret' => 'signing secret'])['form'];

        $old = $saved?->credentials ?? [];
        $keys = array_filter(array_intersect_key($data, ['public_key' => 1, 'secret_key' => 1, 'webhook_secret' => 1])) + $old + ['webhook_secret' => ''];
        if (StripeGateway::isTestKey($keys['public_key']) !== StripeGateway::isTestKey($keys['secret_key'])) {
            $this->addError('form.secret_key', 'One key is for testing and the other is live. Use two keys of the same kind.');

            return;
        }
        // Anyone can log in to the demo. Asked before Stripe is, so that nobody can try out live keys here.
        if (app(TenantContext::class)->tenant()->is_demo && ! StripeGateway::isTestKey($keys['secret_key'])) {
            $this->addError('form.secret_key', 'The demo only takes test keys. They start with pk_test_ and sk_test_.');

            return;
        }
        $twin = StripeAccount::when($saved, fn ($query) => $query->whereKeyNot($saved->id))->get()->first(fn (StripeAccount $other) => $other->credentials['public_key'] === $keys['public_key']);
        if ($twin) {
            $this->addError('form.public_key', "You already saved this account as \"{$twin->name}\". Choose that one for your branches.");

            return;
        }
        if ($problem = $this->keyProblem($keys, $old, $saved)) {
            $this->addError('form.secret_key', $problem);

            return;
        }
        // A signing secret belongs to one webhook of one account, so it does not outlive a change to other keys.
        $lostWebhook = $saved && $old['public_key'] !== $keys['public_key'] && $data['webhook_secret'] === '' && $old['webhook_secret'] !== '';
        if ($lostWebhook) {
            $keys['webhook_secret'] = '';
        }

        $account = $saved ?? new StripeAccount;
        DB::transaction(function () use ($account, $saved, $data, $keys) {
            $shops = Shop::with('stripeAccount')->lockForUpdate()->get();
            $this->refuseTaken($shops, $saved);
            $account->fill(['name' => $data['name'], 'credentials' => $keys])->save();
            foreach ($shops as $shop) {
                $chosen = $this->isChosen($shop);
                if ($chosen || $shop->stripe_account_id === $account->id) {
                    $shop->update(['stripe_account_id' => $chosen ? $account->id : null]);
                    $this->branches[$shop->id] = $chosen ? $account->id : '';
                }
            }
        });
        $this->form = self::BLANK;
        if ($saved) {
            $this->closeModal('stripe-account');
            $this->toast($lostWebhook ? 'Saved. Add the signing secret that belongs to the new keys too.' : 'Account saved.', $lostWebhook ? 'warning' : 'success');

            return;
        }
        // The webhook address exists only now, so the next thing to do is on the same screen.
        $this->editing = $account->id;
        $this->form['name'] = $account->name;
        $this->showBranchesOf($account);
        $this->toast('Account saved. Add its webhook now, on the same screen.');
    }

    /** The keys stay, because orders already paid with them may still need a refund. */
    public function toggle(int $id): void
    {
        $account = StripeAccount::findOrFail($id);
        $account->update(['is_active' => ! $account->is_active]);
        $this->toast($account->is_active ? "{$account->name} is on." : "{$account->name} is off. Its branches take no cards online.");
    }

    public function delete(int $id): void
    {
        $account = StripeAccount::findOrFail($id);
        if ($account->shops()->withTrashed()->exists() || $account->onlineOrders()->exists()) {
            $this->toast('This account is still used by a branch or by past orders. Turn it off instead.', 'warning');

            return;
        }
        $account->delete();
        $this->branches = array_map(fn ($chosen) => (int) $chosen === $id ? '' : $chosen, $this->branches);
        $this->toast('Account deleted.');
    }

    /** Fills in the list only, so that the Super Admin sees it before saving. */
    public function useForAll(int $id): void
    {
        StripeAccount::findOrFail($id);
        $this->branches = array_fill_keys(Shop::pluck('id')->all(), $id);
    }

    public function saveBranches(): void
    {
        $known = StripeAccount::pluck('id')->all();
        $this->validate(['branches' => 'array', 'branches.*' => ['nullable', Rule::in($known)]], ['branches.*' => 'This account does not exist any more. Choose another one.']);
        DB::transaction(function () {
            foreach (Shop::lockForUpdate()->get() as $shop) {
                if (array_key_exists($shop->id, $this->branches)) {
                    $shop->update(['stripe_account_id' => (int) $this->branches[$shop->id] ?: null]);
                }
            }
        });
        $this->toast('Branches saved. New orders use these accounts.');
    }

    private function showBranchesOf(?StripeAccount $account): void
    {
        $shops = Shop::pluck('stripe_account_id', 'id');
        $mine = $account ? $shops->filter(fn (?int $id) => $id === $account->id)->keys()->all() : [];
        $this->picked = array_map('strval', $mine);
        // A new account is asked about, and one for every branch of today counts as "all".
        $this->use = match (true) {
            $account === null => '',
            $mine !== [] && count($mine) === $shops->count() => 'all',
            default => 'some',
        };
    }

    private function isChosen(Shop $shop): bool
    {
        return $this->use === 'all' || in_array($shop->id, array_map('intval', $this->picked), true);
    }

    /** A branch changes to another account only after it was taken off the first one. */
    private function refuseTaken(Collection $shops, ?StripeAccount $account): void
    {
        $taken = $shops->filter(fn (Shop $shop) => $this->isChosen($shop) && $shop->stripe_account_id !== null && $shop->stripe_account_id !== $account?->id);
        if ($taken->isNotEmpty()) {
            throw ValidationException::withMessages(['use' => $taken->map(fn (Shop $shop) => "{$shop->name} uses \"{$shop->stripeAccount->name}\".")->implode(' ').' Remove it there first.']);
        }
    }

    /** Why these keys cannot be saved, or null. */
    private function keyProblem(array $keys, array $old, ?StripeAccount $saved): ?string
    {
        $changed = $keys['public_key'] !== ($old['public_key'] ?? null) || $keys['secret_key'] !== ($old['secret_key'] ?? null);
        if (! $changed) {
            return null;
        }
        $gateway = new StripeGateway($keys['public_key'], $keys['secret_key']);
        try {
            $gateway->check();
        } catch (PaymentFailed $e) {
            return $e->getMessage();
        }
        // New keys of the same account can still finish these payments. Keys of another account, or of the other mode, cannot.
        $open = $saved?->openPayments()->latest('id')->value('payment_ref');
        if ($open === null) {
            return null;
        }
        try {
            $gateway->find($open);
        } catch (PaymentFailed) {
            return 'Some orders are still being paid with the old keys, and the new ones cannot finish them. Accept or reject those orders first. A payment that a customer never finished is dropped after 30 minutes.';
        }

        return null;
    }
}; ?>

<div>
    <div class="card">
        <div class="card-header hstack justify-content-between">
            <h5 class="card-title mb-0">Stripe accounts</h5>
            <button type="button" class="btn btn-sm btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>Add account</button>
        </div>
        <div class="card-body">
            <p class="text-muted">Customers pay online with a card, Apple Pay or Google Pay, and the money goes straight to the Stripe account of the branch they order from. A card is only reserved when the customer orders. It is charged when the shop accepts, and released if the shop rejects the order or does not answer in time.</p>
            @if ($isDemo) <p class="text-warning">This is the demo: it only takes Stripe test keys, and everyone who logs in can change this page. Resetting the demo removes the accounts.</p> @endif
            @if ($accounts->isEmpty())
                <p class="mb-0">No account yet. Add your first one to take cards online.</p>
            @else
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr><th>Account</th><th>Publishable key</th><th>Webhook</th><th>Branches</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($accounts as $account)
                                <tr wire:key="account-{{ $account->id }}">
                                    <td class="fw-medium">{{ $account->name }} @if ($account->usesTestKeys()) <x-ui.badge color="warning">Test keys</x-ui.badge> @endif</td>
                                    <td>{{ $account->masked('public_key') }}</td>
                                    <td>{{ $account->credentials['webhook_secret'] ? 'Added' : 'Not added' }}</td>
                                    <td>
                                        @php($names = $shops->where('stripe_account_id', $account->id)->pluck('name'))
                                        @if ($names->isEmpty()) <span class="text-muted">None</span> @elseif ($names->count() === $shops->count()) All branches @else {{ $names->implode(', ') }} @endif
                                    </td>
                                    <td><x-ui.badge :color="$account->is_active ? 'success' : 'secondary'">{{ $account->is_active ? 'On' : 'Off' }}</x-ui.badge></td>
                                    <td class="text-end text-nowrap">
                                        <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $account->id }})" />
                                        <x-ui.action :icon="$account->is_active ? 'ri-pause-line' : 'ri-play-line'" color="warning" :label="$account->is_active ? 'Turn off' : 'Turn on'" wire:click="toggle({{ $account->id }})" />
                                        @if (! $account->shops_count && ! $account->online_orders_count) <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" wire:click="delete({{ $account->id }})" wire:confirm="Delete {{ $account->name }}?" /> @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    @if ($accounts->isNotEmpty())
        <form class="card" wire:submit="saveBranches">
            <div class="card-header hstack justify-content-between flex-wrap gap-2">
                <h5 class="card-title mb-0">Which account does each branch use?</h5>
                <div class="hstack flex-wrap gap-2">
                    @foreach ($accounts as $account) <button type="button" class="btn btn-sm btn-light" wire:key="all-{{ $account->id }}" wire:click="useForAll({{ $account->id }})">Use {{ $account->name }} for all</button> @endforeach
                </div>
            </div>
            <div class="card-body">
                @foreach ($shops as $shop)
                    @php($chosen = $accounts->firstWhere('id', (int) ($branches[$shop->id] ?? 0)))
                    <div class="row align-items-center g-2 mb-3" wire:key="branch-{{ $shop->id }}">
                        <label class="col-sm-5 fw-medium" for="f-branches-{{ $shop->id }}">{{ $shop->name }}
                            @if (! $shop->online_enabled) <span class="text-muted fw-normal d-block fs-13">Online ordering is off</span>
                            @elseif (! $chosen) <span class="text-warning fw-normal d-block fs-13">Customers cannot pay by card online</span>
                            @elseif (! $chosen->is_active) <span class="text-warning fw-normal d-block fs-13">This account is off, so no card payments</span>
                            @elseif ($chosen->usesTestKeys()) <span class="text-warning fw-normal d-block fs-13">Test keys: no real money is taken</span> @endif</label>
                        <x-ui.select col="col-sm-7" model="branches.{{ $shop->id }}" live placeholder="No card payments online" :options="$accounts->pluck('name', 'id')" />
                    </div>
                @endforeach
                <p class="text-muted">Orders already placed stay with the account they were paid to, also for refunds.</p>
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="saveBranches">Save branches</button>
            </div>
        </form>
    @endif

    <x-ui.modal id="stripe-account" :title="$current ? 'Edit '.$current->name : 'Add a Stripe account'" submit="save" size="lg">
        <x-ui.input label="Name" model="form.name" placeholder="Main" hint="Only you see this." maxlength="60" required />
        <x-ui.input label="Publishable key" model="form.public_key" autocomplete="off" :placeholder="$current?->masked('public_key') ?: 'pk_live_...'" :required="! $current" />
        <x-ui.input label="Secret key" model="form.secret_key" type="password" autocomplete="off" :placeholder="$current?->masked('secret_key') ?: 'sk_live_...'" :required="! $current"
            :hint="$current ? 'Leave a key empty to keep the saved one. After a change from test to live keys, or to another Stripe account, older card orders can only be refunded in Stripe itself.' : 'In Stripe: Developers, then API keys. Keys for testing start with pk_test_ and sk_test_.'" />
        <fieldset class="mb-4">
            @php($others = $shops->filter(fn ($shop) => $shop->stripe_account_id && $shop->stripe_account_id !== $current?->id))
            <legend class="form-label fs-14">Who uses this account? <span class="text-danger">*</span></legend>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="use" id="use-all" value="all" wire:model.live="use" @disabled($others->isNotEmpty())>
                <label class="form-check-label" for="use-all">All branches</label>
                <div class="form-text mt-0">{{ $others->isEmpty() ? 'Every branch you have now. A branch that you open later takes no cards until you add it.' : 'Not possible while a branch uses another account.' }}</div>
            </div>
            <div class="form-check mt-2">
                <input class="form-check-input" type="radio" name="use" id="use-some" value="some" wire:model.live="use">
                <label class="form-check-label" for="use-some">Only some branches</label>
            </div>
            @if ($use === 'some')
                <div class="border rounded p-3 mt-2 ms-4">
                    @foreach ($shops as $shop)
                        @php($other = $others->contains('id', $shop->id) ? $accounts->firstWhere('id', $shop->stripe_account_id) : null)
                        <div class="form-check" wire:key="pick-{{ $shop->id }}">
                            <input class="form-check-input" type="checkbox" id="pick-{{ $shop->id }}" value="{{ $shop->id }}" wire:model="picked" @disabled($other)>
                            <label class="form-check-label" for="pick-{{ $shop->id }}">{{ $shop->name }} @if ($other) <span class="text-muted">uses "{{ $other->name }}". Remove it there first.</span> @endif</label>
                        </div>
                    @endforeach
                </div>
                <div class="form-text ms-4">Tick one or more. A branch without an account takes no cards online.</div>
            @endif
            @error('use') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
            @error('picked.*') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
        </fieldset>
        @if ($current)
            <div class="mb-4">
                <label class="form-label" for="webhook-address">Webhook address</label>
                <input id="webhook-address" class="form-control" readonly value="{{ $current->webhookAddress() }}" x-data x-on:focus="$event.target.select()">
                <div class="form-text">In Stripe: Developers, then Webhooks. Add this address with the event <code>payment_intent.amount_capturable_updated</code> and the payload style "Snapshot". Every account has its own address.</div>
            </div>
            <x-ui.input label="Webhook signing secret" model="form.webhook_secret" type="password" autocomplete="off" :placeholder="$current->masked('webhook_secret') ?: 'whsec_...'" hint="Recommended. It makes sure an order arrives even if the customer closes the page while paying." />
        @else
            <p class="text-muted mb-0">The webhook comes next: you get its address once the account is saved.</p>
        @endif
        @if ($errors->hasAny(['form.*', 'use', 'picked.*'])) <p class="text-danger mt-3 mb-0" role="alert">Not saved yet. Please check the marked fields above.</p> @endif
    </x-ui.modal>
</div>
