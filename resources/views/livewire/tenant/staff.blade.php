<?php

use App\Enums\UserRole;
use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\{Shop, Tenant, User};
use App\Services\StaffPin;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Validation\{Rule, ValidationException};
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Staff')] class extends Component
{
    use InteractsWithUi, WithTable;

    #[Url(except: '')]
    public string $role = '';

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = ['name' => '', 'email' => '', 'role' => 'cashier', 'shops' => [], 'password' => '', 'pin' => '', 'is_active' => true];

    public function updatedRole(): void
    {
        $this->resetPage();
    }

    public function with(TenantContext $context): array
    {
        return [
            'users' => User::with('shops')
                ->when($this->role !== '', fn ($q) => $q->where('role', $this->role))
                ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $this->searchTerm())->orWhere('email', 'like', $this->searchTerm())))
                ->orderBy('name')->paginate(15),
            'roles' => $this->roles(),
            'shopOptions' => Shop::orderBy('name')->pluck('name', 'id'),
            'limit' => $context->tenant()->plan?->max_users,
        ];
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form');
        if ($id) {
            $user = User::with('shops')->findOrFail($id);
            $this->form = ['name' => $user->name, 'email' => $user->email, 'role' => $user->role->value,
                'shops' => $user->shops->pluck('id')->map(fn ($id) => (string) $id)->all(), 'password' => '', 'pin' => '', 'is_active' => $user->is_active];
        }
        $this->openModal('staff');
    }

    public function save(TenantContext $context): void
    {
        $user = $this->editing ? User::findOrFail($this->editing) : new User;
        $role = UserRole::tryFrom($this->form['role']);
        $needsPin = in_array($role, [UserRole::Cashier, UserRole::ShopAdmin], true)
            && ($user->pin_code === null || $user->role !== $role);

        $this->validate([
            'form.name' => 'required|string|max:255',
            'form.email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->where('tenant_id', $context->tenantId())->ignore($user->id)],
            'form.role' => ['required', Rule::in(array_keys($this->roles()))],
            'form.shops' => [Rule::requiredIf($role?->isShopLevel() ?? true), 'array'],
            'form.shops.*' => [Rule::exists('shops', 'id')->where('tenant_id', $context->tenantId())],
            'form.password' => [$this->editing ? 'nullable' : 'required', Password::min(8)],
            'form.pin' => [$needsPin ? 'required' : 'nullable', 'digits_between:4,6'],
            'form.is_active' => 'boolean',
        ], ['form.shops.required' => 'Choose at least one shop.', 'form.pin.required' => 'Set a PIN for this role.'], [
            'form.name' => 'name', 'form.email' => 'email', 'form.password' => 'password', 'form.pin' => 'PIN',
        ]);

        if (! $this->editing && ! $context->tenant()->canAddUser()) {
            $this->addError('form.name', 'Your plan does not allow any more users.');

            return;
        }

        if ($user->is(Auth::guard('web')->user()) && ($role !== UserRole::SuperAdmin || ! $this->form['is_active'])) {
            $this->addError('form.role', 'You cannot remove your own access.');

            return;
        }

        DB::transaction(function () use ($user, $role, $context) {
            $shops = $role->isShopLevel() ? array_map(intval(...), $this->form['shops']) : [];
            // One at a time, so two people saved at once cannot get the same PIN.
            Tenant::lockForUpdate()->findOrFail($context->tenantId());
            if ($this->form['is_active'] && app(StaffPin::class)->isTaken($user, $role, $shops, $this->form['pin'] ?: null, $context->tenantId())) {
                throw ValidationException::withMessages(['form.pin' => 'Someone at this branch already has this PIN. Choose another one.']);
            }
            $user->fill(['name' => $this->form['name'], 'email' => $this->form['email'], 'is_active' => $this->form['is_active']]);
            $user->role = $role;
            if ($this->form['password'] !== '') {
                $user->password = $this->form['password'];
            }
            if ($this->form['pin'] !== '') {
                $user->setPin($this->form['pin']);
            }
            $user->save();
            $user->shops()->sync(array_fill_keys($shops, ['tenant_id' => $user->tenant_id]));
        });

        $this->closeModal('staff');
        $this->toast('Staff member saved.');
    }

    /** @return array<string, string> */
    private function roles(): array
    {
        return collect([UserRole::SuperAdmin, UserRole::ShopAdmin, UserRole::Cashier, UserRole::Kitchen, UserRole::Driver, UserRole::Staff])
            ->mapWithKeys(fn (UserRole $role) => [$role->value => $role->label()])->all();
    }
}; ?>

<div>
    <x-ui.header title="Staff" parent="Business">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New staff member</button>
    </x-ui.header>

    <x-ui.table :title="$limit ? 'Staff (limit '.$limit.')' : 'Staff'" :rows="$users" search="Search staff">
        <x-slot:filters>
            <select wire:model.live="role" class="form-select form-select-sm w-auto" aria-label="Role">
                <option value="">All roles</option>
                @foreach ($roles as $value => $label) <option value="{{ $value }}">{{ $label }}</option> @endforeach
            </select>
        </x-slot:filters>
        <x-slot:head><th>Name</th><th>Email</th><th>Role</th><th>Shops</th><th>PIN</th><th>Status</th><th></th></x-slot:head>
        @foreach ($users as $user)
            <tr wire:key="{{ $user->id }}">
                <td class="fw-medium">{{ $user->name }}</td>
                <td>{{ $user->email }}</td>
                <td><x-ui.badge color="info">{{ $user->role->label() }}</x-ui.badge></td>
                <td class="text-wrap">{{ $user->role->isShopLevel() ? ($user->shops->pluck('name')->join(', ') ?: 'None') : 'All shops' }}</td>
                <td>{{ $user->pin_code ? 'Set' : '-' }}</td>
                <td><x-ui.status :active="$user->is_active" /></td>
                <td class="text-end"><x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $user->id }})" /></td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="staff" size="lg" :title="$editing ? 'Edit staff member' : 'New staff member'" submit="save">
        <div class="row">
            <x-ui.input col="col-md-6 mb-4" label="Name" model="form.name" required />
            <x-ui.input col="col-md-6 mb-4" label="Email" model="form.email" type="email" required />
            <x-ui.select col="col-md-6 mb-4" label="Role" model="form.role" :options="$roles" live required
                :hint="$form['role'] === 'staff' ? 'For people who use no till or kitchen screen. They only use the attendance app.' : null" />
            <x-ui.input col="col-md-6 mb-4" label="Till PIN" model="form.pin" type="password" inputmode="numeric" maxlength="6" autocomplete="off"
                :hint="$editing ? 'Leave empty to keep the current PIN.' : '4 to 6 digits, different for everyone at a branch. Needed by cashiers and Shop Admins.'" />
            @if ($form['role'] !== 'super_admin')
                <x-ui.choices col="col-12 mb-4" label="Shops" model="form.shops" :options="$shopOptions" multiple required />
            @endif
            <x-ui.input col="col-md-6 mb-4" label="Password" model="form.password" type="password" autocomplete="new-password" :required="! $editing"
                :hint="$editing ? 'Leave empty to keep the current one.' : 'At least 8 characters.'" />
        </div>
        <x-ui.switch label="Active" model="form.is_active" hint="Inactive staff cannot log in or use the till." />
    </x-ui.modal>
</div>
