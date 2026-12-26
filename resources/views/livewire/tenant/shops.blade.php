<?php

use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\{Shop, Till};
use App\Exceptions\PostcodeLookupFailed;
use App\Services\PostcodeLookup;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Shops')] class extends Component
{
    use InteractsWithUi, WithTable;

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = ['name' => '', 'code' => '', 'address' => '', 'postcode' => '', 'phone' => '', 'is_active' => true];

    public function with(TenantContext $context): array
    {
        return [
            'shops' => Shop::withCount(['users', 'menuItems', 'tills'])
                ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $this->searchTerm())
                    ->orWhere('code', 'like', $this->searchTerm())->orWhere('postcode', 'like', $this->searchTerm())))
                ->orderBy('name')->paginate(15),
            'limit' => $context->tenant()->plan?->max_shops,
        ];
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form');
        if ($id) {
            $shop = Shop::findOrFail($id);
            foreach (array_keys($this->form) as $key) {
                $this->form[$key] = $shop->{$key} ?? '';
            }
        }
        $this->openModal('shop');
    }

    public function save(TenantContext $context, PostcodeLookup $postcodes): void
    {
        $this->form['code'] = strtoupper(trim($this->form['code']));
        $this->form['postcode'] = strtoupper(trim($this->form['postcode']));
        $this->validate([
            'form.name' => 'required|string|max:255',
            'form.code' => ['required', 'alpha_dash', 'max:20', Rule::unique('shops', 'code')->where('tenant_id', $context->tenantId())->ignore($this->editing)],
            'form.address' => 'nullable|string|max:1000',
            'form.postcode' => ['nullable', 'regex:/^[A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2}$/'],
            'form.phone' => 'nullable|string|max:30',
            'form.is_active' => 'boolean',
        ], ['form.postcode.regex' => 'Enter a full UK postcode, such as NW1 8AB.'], ['form.name' => 'name', 'form.code' => 'code']);

        if (! $this->editing && ! $context->tenant()->canAddShop()) {
            $this->addError('form.name', 'Your plan does not allow any more shops.');

            return;
        }

        $data = array_map(fn ($value) => $value === '' ? null : $value, $this->form);
        $shop = $this->editing ? Shop::findOrFail($this->editing) : null;
        if ($data['postcode'] && ($shop?->postcode !== $data['postcode'] || $shop->latitude === null)) {
            try {
                $place = $postcodes->find($data['postcode']);
                if ($place === null) {
                    $this->addError('form.postcode', 'That postcode does not exist.');

                    return;
                }
                $data += ['latitude' => $place['lat'], 'longitude' => $place['lng']];
            } catch (PostcodeLookupFailed) {
                // The shop is still saved; its location can be set later under Online ordering.
                $data += ['latitude' => null, 'longitude' => null];
            }
        }
        DB::transaction(function () use ($data) {
            if ($this->editing) {
                Shop::findOrFail($this->editing)->update($data);
            } else {
                $shop = Shop::create($data);
                Till::create(['shop_id' => $shop->id, 'name' => 'Till 1', 'code' => 'T1']);
            }
        });
        $this->closeModal('shop');
        $this->toast('Shop saved.');
    }
}; ?>

<div>
    <x-ui.header title="Shops" parent="Business">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New shop</button>
    </x-ui.header>

    <x-ui.table :title="$limit ? 'Shops ('.$shops->total().' of '.$limit.')' : 'Shops'" :rows="$shops" search="Search shops">
        <x-slot:head><th>Shop</th><th>Code</th><th>Postcode</th><th>Staff</th><th>Menu items</th><th>Tills</th><th>Status</th><th></th></x-slot:head>
        @foreach ($shops as $shop)
            <tr wire:key="{{ $shop->id }}">
                <td class="fw-medium">{{ $shop->name }}</td>
                <td>{{ $shop->code }}</td>
                <td>{{ $shop->postcode ?? '-' }}</td>
                <td>{{ $shop->users_count }}</td>
                <td>{{ $shop->menu_items_count }}</td>
                <td>{{ $shop->tills_count }}</td>
                <td><x-ui.status :active="$shop->is_active" /></td>
                <td class="text-end">
                    @if ($shop->is_active)
                        <a href="{{ route('shop.dashboard', ['shop' => $shop->id]) }}" class="btn btn-sm btn-light-primary">Open</a>
                    @endif
                    <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $shop->id }})" />
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="shop" :title="$editing ? 'Edit shop' : 'New shop'" submit="save">
        <x-ui.input label="Name" model="form.name" required />
        <div class="row">
            <x-ui.input col="col-sm-6 mb-4" label="Code" model="form.code" required placeholder="CAM" />
            <x-ui.input col="col-sm-6 mb-4" label="Phone" model="form.phone" />
        </div>
        <x-ui.textarea label="Address" model="form.address" hint="Printed on VAT receipts." />
        <x-ui.input label="Postcode" model="form.postcode" placeholder="NW1 8AB" hint="Also sets the shop's location for customers ordering online." />
        <x-ui.switch label="Active" model="form.is_active" hint="Staff cannot open an inactive shop." />
    </x-ui.modal>
</div>
