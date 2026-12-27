<?php

use App\Enums\UserRole;
use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\{Plan, Tenant, User};
use App\Exceptions\PosException;
use App\Services\{DemoBrand, TenantProvisioner};
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Title('Tenants')] class extends Component
{
    use InteractsWithUi, WithFileUploads, WithTable;

    #[Url(except: 'all')]
    public string $show = 'all';

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** @var array<string, string> */
    public array $owner = [];

    public $logo = null;

    public function mount(): void
    {
        $this->resetForm();
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    public function updatedFormName(string $value): void
    {
        if (! $this->editing) {
            $this->form['slug'] = Str::slug($value);
        }
    }

    public function with(): array
    {
        return [
            'tenants' => Tenant::with('plan')->withCount(['shops', 'users'])
                ->when($this->show === 'archived', fn ($q) => $q->onlyTrashed())
                ->when($this->show === 'active', fn ($q) => $q->where('is_active', true))
                ->when($this->show === 'suspended', fn ($q) => $q->where('is_active', false))
                ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q
                    ->where('name', 'like', $this->searchTerm())
                    ->orWhere('slug', 'like', $this->searchTerm())
                    ->orWhere('email', 'like', $this->searchTerm())))
                ->orderBy('name')->paginate(15),
            'plans' => Plan::where('is_active', true)->orWhere('id', $this->form['plan_id'] ?: 0)->orderBy('name')->pluck('name', 'id'),
        ];
    }

    public function create(): void
    {
        $this->resetForm();
        $this->openModal('tenant');
    }

    public function edit(int $id): void
    {
        $tenant = Tenant::findOrFail($id);
        $this->resetForm();
        $this->editing = $id;
        foreach (array_keys($this->form) as $key) {
            $this->form[$key] = $tenant->{$key} ?? '';
        }
        $owner = $this->ownerOf($id);
        $this->owner = ['name' => $owner?->name ?? '', 'email' => $owner?->email ?? '', 'password' => ''];
        $this->openModal('tenant');
    }

    public function save(TenantProvisioner $provisioner, TenantContext $context): void
    {
        // Accepts what people paste: https://www.BurgerKing.com/ becomes burgerking.com
        $this->form['domain'] = preg_replace('#^(https?://)?(www\.)?|[/?\#].*$#', '', Str::lower(trim($this->form['domain'])));
        $this->validate([
            'form.name' => 'required|string|max:255',
            'form.slug' => ['required', 'string', 'max:100', 'unique:tenants,slug,'.($this->editing ?? 'NULL'),
                fn ($attribute, $value, $fail) => Tenant::isValidSlug($value) ?: $fail('Use lower-case letters, numbers and single dashes. Some words, such as "god", are reserved.')],
            'form.domain' => ['nullable', 'max:255', 'regex:/^(?!\d+(\.\d+){3}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$/', 'unique:tenants,domain,'.($this->editing ?? 'NULL'),
                'not_in:'.parse_url((string) config('app.url'), PHP_URL_HOST)],
            'form.domain_live' => ['boolean', fn ($attribute, $value, $fail) => $value && ! $this->form['domain'] ? $fail('Enter the domain first.') : null],
            'form.plan_id' => 'nullable|exists:plans,id',
            'form.vat_number' => ['nullable', 'regex:/^(GB)?\s?(\d{3}\s?\d{4}\s?\d{2}(\s?\d{3})?)$/i'],
            'form.email' => 'nullable|email|max:255',
            'form.phone' => 'nullable|string|max:30',
            'form.address' => 'nullable|string|max:1000',
            'form.currency' => 'required|in:GBP',
            'form.is_active' => 'boolean',
            'logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'owner.name' => 'required|string|max:255',
            'owner.email' => 'required|email|max:255',
            'owner.password' => [$this->editing ? 'nullable' : 'required', Password::min(8)],
        ], ['form.vat_number.regex' => 'Enter a UK VAT number, such as GB 123 4567 89.', 'form.domain.regex' => 'Enter a domain name, such as burgerking.com.', 'form.domain.not_in' => 'That is the platform\'s own address.'], [
            'form.name' => 'business name', 'form.slug' => 'login address', 'form.email' => 'email', 'form.domain' => 'domain',
            'owner.name' => 'owner name', 'owner.email' => 'owner email', 'owner.password' => 'owner password',
        ]);

        $data = array_map(fn ($value) => $value === '' ? null : $value, $this->form);
        if ($this->logo) {
            $data['logo_path'] = $this->logo->store('logos', 'public');
        }

        if ($this->editing) {
            $tenant = Tenant::findOrFail($this->editing);
            $owner = $this->ownerOf($tenant->id);
            if ($owner && User::where('tenant_id', $tenant->id)->withTrashed()->where('email', $this->owner['email'])->whereKeyNot($owner->id)->exists()) {
                $this->addError('owner.email', 'Another user of this tenant already has that email.');

                return;
            }
            $tenant->update($data);
            $context->runAs($tenant, fn () => $owner?->update(array_filter($this->owner)));
        } else {
            $provisioner->create($data, $this->owner);
        }

        $this->closeModal('tenant');
        $this->toast('Tenant saved.');
    }

    /** Sets the demo brand up the first time. Afterwards it undoes whatever visitors changed. */
    public function resetDemo(DemoBrand $demo): void
    {
        try {
            $demo->reset();
            $this->toast('The demo is ready.');
        } catch (PosException $e) {
            $this->toast($e->getMessage(), 'error');
        }
    }

    public function toggle(int $id): void
    {
        $tenant = Tenant::findOrFail($id);
        $tenant->update(['is_active' => ! $tenant->is_active]);
        $this->toast($tenant->is_active ? "{$tenant->name} is active again." : "{$tenant->name} is suspended.");
    }

    public function archive(int $id): void
    {
        Tenant::findOrFail($id)->delete();
        $this->toast('Tenant deleted. You can restore it from the archived list.');
    }

    public function restore(int $id): void
    {
        Tenant::onlyTrashed()->findOrFail($id)->restore();
        $this->toast('Tenant restored.');
    }

    private function ownerOf(int $tenantId): ?User
    {
        return User::where('tenant_id', $tenantId)->where('role', UserRole::SuperAdmin)->orderBy('id')->first();
    }

    private function resetForm(): void
    {
        $this->editing = null;
        $this->logo = null;
        $this->form = [
            'name' => '', 'slug' => '', 'domain' => '', 'domain_live' => false, 'plan_id' => '', 'vat_number' => '', 'email' => '', 'phone' => '',
            'address' => '', 'currency' => 'GBP', 'is_active' => true,
        ];
        $this->owner = ['name' => '', 'email' => '', 'password' => ''];
    }
}; ?>

<div>
    <x-ui.header title="Tenants" parent="Platform">
        @if (app(DemoBrand::class)->exists())
            <button type="button" class="btn btn-light-warning" wire:loading.attr="disabled" wire:target="resetDemo" x-on:click="$confirm('Everything visitors changed in the demo brand is lost. Your real brands are not touched. This can take a minute.', () => $wire.resetDemo(), { button: 'Reset demo', title: 'Reset the demo?' })"><i class="ri-restart-line me-1"></i><span wire:loading.remove wire:target="resetDemo">Reset demo</span><span wire:loading wire:target="resetDemo">Resetting...</span></button>
        @else
            <button type="button" class="btn btn-light" wire:click="resetDemo" wire:loading.attr="disabled" wire:target="resetDemo"><i class="ri-flask-line me-1"></i><span wire:loading.remove wire:target="resetDemo">Set up demo brand</span><span wire:loading wire:target="resetDemo">Setting up...</span></button>
        @endif
        <button type="button" class="btn btn-primary" wire:click="create"><i class="ri-add-line me-1"></i>New tenant</button>
    </x-ui.header>

    <x-ui.table title="Tenants" :rows="$tenants" search="Search tenants" empty="No tenants match.">
        <x-slot:filters>
            <select wire:model.live="show" class="form-select form-select-sm w-auto" aria-label="Filter">
                <option value="all">All</option>
                <option value="active">Active</option>
                <option value="suspended">Suspended</option>
                <option value="archived">Archived</option>
            </select>
        </x-slot:filters>
        <x-slot:head><th>Business</th><th>Login</th><th>Plan</th><th>Shops</th><th>Users</th><th>Status</th><th></th></x-slot:head>
        @foreach ($tenants as $tenant)
            <tr wire:key="{{ $tenant->id }}">
                <td>
                    <div class="fw-medium">{{ $tenant->name }} @if ($tenant->is_demo) <x-ui.badge color="warning">Demo</x-ui.badge> @endif</div>
                    <div class="text-muted fs-12">{{ $tenant->vat_number ? 'VAT '.$tenant->vat_number : 'No VAT number' }}</div>
                </td>
                <td>
                    <a href="{{ url($tenant->slug.'/login') }}" target="_blank">/{{ $tenant->slug }}/login</a>
                    @if ($tenant->domain) <div class="text-muted fs-12">{{ $tenant->domain }}{{ $tenant->domain_live ? '' : ' (not live yet)' }}</div> @endif
                </td>
                <td>{{ $tenant->plan?->name ?? 'Unlimited' }}</td>
                <td>{{ $tenant->shops_count }}{{ $tenant->plan?->max_shops ? ' / '.$tenant->plan->max_shops : '' }}</td>
                <td>{{ $tenant->users_count }}{{ $tenant->plan?->max_users ? ' / '.$tenant->plan->max_users : '' }}</td>
                <td>
                    @if ($tenant->trashed())
                        <x-ui.badge>Archived</x-ui.badge>
                    @else
                        <x-ui.badge :color="$tenant->is_active ? 'success' : 'danger'">{{ $tenant->is_active ? 'Active' : 'Suspended' }}</x-ui.badge>
                    @endif
                </td>
                <td class="text-end">
                    @if ($tenant->trashed())
                        <x-ui.action icon="ri-arrow-go-back-line" label="Restore" wire:click="restore({{ $tenant->id }})" />
                    @else
                        <form method="POST" action="{{ route('god.impersonate', $tenant->id) }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-light-primary icon-btn-sm" aria-label="Log in as this tenant" x-data x-tooltip="Log in as this tenant" @disabled(! $tenant->is_active)><i class="ri-login-box-line"></i></button>
                        </form>
                        <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $tenant->id }})" />
                        @if ($tenant->is_active)
                            <x-ui.action icon="ri-pause-circle-line" color="warning" label="Suspend" x-on:click="$confirm('Nobody at this tenant will be able to log in or sell.', () => $wire.toggle({{ $tenant->id }}), { button: 'Suspend' })" />
                        @else
                            <x-ui.action icon="ri-play-circle-line" color="success" label="Activate" wire:click="toggle({{ $tenant->id }})" />
                        @endif
                        <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('The tenant is archived with its records, and you can restore it later.', () => $wire.archive({{ $tenant->id }}), { button: 'Delete' })" />
                    @endif
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="tenant" size="lg" :title="$editing ? 'Edit tenant' : 'New tenant'" submit="save">
        <div class="row">
            <x-ui.input col="col-md-6 mb-4" label="Business name" model="form.name" live required />
            <x-ui.input col="col-md-6 mb-4" label="Login address" model="form.slug" prefix="/" suffix="/login" required
                :hint="$editing ? 'Changing this breaks bookmarks to the old address.' : null" />
            <x-ui.input col="col-md-6 mb-4" label="Own domain" model="form.domain" placeholder="burgerking.com" hint="Point the domain's DNS at this server and add its HTTPS certificate first." />
            <div class="col-md-6 pt-md-7"><x-ui.switch label="Domain is live" model="form.domain_live" hint="Sends everyone from the login address above to the domain." /></div>
            <x-ui.input col="col-md-6 mb-4" label="VAT number" model="form.vat_number" placeholder="GB 123 4567 89" />
            <x-ui.select col="col-md-6 mb-4" label="Plan" model="form.plan_id" :options="$plans" placeholder="Unlimited" />
            <x-ui.input col="col-md-6 mb-4" label="Contact email" model="form.email" type="email" />
            <x-ui.input col="col-md-6 mb-4" label="Phone" model="form.phone" />
            <x-ui.textarea col="col-12 mb-4" label="Registered address" model="form.address" />
            <x-ui.select col="col-md-6 mb-4" label="Currency" model="form.currency" :options="['GBP' => 'GBP (£)']" />
            <x-ui.field col="col-md-6 mb-4" label="Logo" model="logo" for="logo" hint="JPG, PNG or WebP, up to 2 MB.">
                <input type="file" id="logo" wire:model="logo" accept="image/jpeg,image/png,image/webp" class="form-control">
            </x-ui.field>
        </div>
        <h6 class="mb-3">Owner (Super Admin)</h6>
        <div class="row">
            <x-ui.input col="col-md-4 mb-4" label="Name" model="owner.name" required />
            <x-ui.input col="col-md-4 mb-4" label="Email" model="owner.email" type="email" required />
            <x-ui.input col="col-md-4 mb-4" label="Password" model="owner.password" type="password" autocomplete="new-password" :required="! $editing"
                :hint="$editing ? 'Leave empty to keep the current one.' : 'At least 8 characters.'" />
        </div>
        <x-ui.switch label="Active" model="form.is_active" />
    </x-ui.modal>
</div>
