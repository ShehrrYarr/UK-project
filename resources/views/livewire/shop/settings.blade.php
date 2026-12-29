<?php

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Device, Shift, Till};
use App\Support\QrCode;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Tills and settings')] class extends Component
{
    use InteractsWithUi;

    /** @var array<string, mixed> */
    public array $settings = [];

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $till = ['name' => '', 'code' => '', 'is_active' => true];

    public function mount(TenantContext $context): void
    {
        $this->settings = $context->shop()->only(['prices_include_vat', 'allow_pay_later', 'block_out_of_stock', 'receipt_footer', 'prep_minutes']);
        $this->settings['receipt_footer'] ??= '';
    }

    public function with(TenantContext $context): array
    {
        return ['link' => rtrim($context->tenant()->address(), '/'), 'screens' => $this->devices($context, 'kitchen')->orderBy('name')->get(), 'kiosks' => $this->devices($context, 'kiosk')->orderBy('name')->get(), 'tills' => Till::orderBy('code')->get(), 'devices' => Device::signedIn()->get()->keyBy('uuid'), 'openTills' => Shift::where('status', 'open')->pluck('till_id')->all()];
    }

    public function saveSettings(TenantContext $context): void
    {
        $data = $this->validate([
            'settings.prices_include_vat' => 'boolean',
            'settings.allow_pay_later' => 'boolean',
            'settings.block_out_of_stock' => 'boolean',
            'settings.receipt_footer' => 'nullable|string|max:255',
            'settings.prep_minutes' => 'required|integer|between:1,240',
        ], [], ['settings.prep_minutes' => 'preparation time'])['settings'];
        $context->shop()->update($data);
        $this->toast('Settings saved.');
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('till');
        $this->till = $id ? Till::findOrFail($id)->only(['name', 'code', 'is_active']) : ['code' => 'T'.(Till::count() + 1)] + $this->till;
        $this->openModal('till');
    }

    public function saveTill(TenantContext $context): void
    {
        $this->till['code'] = strtoupper(trim($this->till['code']));
        $this->validate([
            'till.name' => 'required|string|max:100',
            'till.code' => ['required', 'alpha_num:ascii', 'max:5', Rule::unique('tills', 'code')->where('shop_id', $context->shopId())->ignore($this->editing)],
            'till.is_active' => 'boolean',
        ], [], ['till.name' => 'name', 'till.code' => 'code']);

        if ($this->editing && Shift::where('status', 'open')->where('till_id', $this->editing)->exists()) {
            $current = Till::findOrFail($this->editing);
            if ($current->code !== $this->till['code'] || ! $this->till['is_active']) {
                $this->addError('till.code', 'Close the shift on this till first.');

                return;
            }
        }
        ($this->editing ? Till::findOrFail($this->editing) : new Till)->fill($this->till)->save();
        $this->closeModal('till');
        $this->toast('Till saved.');
    }

    /** Lets another computer or tablet take this till over. */
    public function unlink(int $id): void
    {
        Till::findOrFail($id)->update(['device_id' => null]);
        $this->toast('The till can now be opened on another device.');
    }

    /** Signs a Fryline Kitchen device out, for example one that was lost. */
    public function disconnect(TenantContext $context, int $id): void
    {
        $this->devices($context, 'kitchen')->findOrFail($id)->update(['revoked_at' => now()]);
        $this->toast('The kitchen screen is disconnected.');
    }

    public function disconnectKiosk(TenantContext $context, int $id): void
    {
        $this->devices($context, 'kiosk')->findOrFail($id)->update(['revoked_at' => now()]);
        $this->toast('The kiosk is disconnected.');
    }

    /** A paused kiosk sends customers to the counter. */
    public function pauseKiosk(TenantContext $context, int $id, bool $paused): void
    {
        $this->devices($context, 'kiosk')->findOrFail($id)->update(['paused_at' => $paused ? now() : null]);
        $this->toast($paused ? 'The kiosk is paused.' : 'The kiosk takes orders again.');
    }

    /** Devices belong to a brand, so the shop has to be named here. */
    private function devices(TenantContext $context, string $app): Builder
    {
        return Device::signedIn()->where('app', $app)->where('shop_id', $context->shopId());
    }
}; ?>

<div>
    <x-ui.header title="Tills and settings" parent="Set up" />
    <div class="row">
        <div class="col-xl-5">
            <form class="card" wire:submit="saveSettings">
                <div class="card-header"><h5 class="card-title mb-0">Selling</h5></div>
                <div class="card-body">
                    <x-ui.switch label="Menu prices include VAT" model="settings.prices_include_vat" hint="Turn off to add VAT on top at the till." />
                    <x-ui.switch label="Allow pay later for Eat-In" model="settings.allow_pay_later" hint="Sends the order to the kitchen before it is paid." />
                    <x-ui.switch label="Block sales when ingredients run out" model="settings.block_out_of_stock" hint="When off, the sale goes through and stock can go below zero. Offline sales are never blocked." />
                    <x-ui.input label="Preparation time" model="settings.prep_minutes" suffix="minutes" inputmode="numeric" hint="Kitchen timers turn amber at half of this and red once it has passed." required />
                    <x-ui.input label="Receipt message" model="settings.receipt_footer" />
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Save</button>
                </div>
            </form>
            <div class="card" x-data="{ copied: false }">
                <div class="card-header"><h5 class="card-title mb-0">Store link for the apps</h5></div>
                <div class="card-body d-flex flex-wrap align-items-center gap-4">
                    <div class="border rounded" style="width: 170px">{!! QrCode::svg($link, 'QR code with the store link') !!}</div>
                    <div class="flex-grow-1" style="flex-basis: 220px">
                        <p class="text-muted">The Fryline apps ask for this link the first time they are opened. Scan the code or type the link, then a Shop Admin signs in.</p>
                        <div class="input-group">
                            <input type="text" class="form-control" value="{{ $link }}" aria-label="Store link" readonly x-ref="link" x-on:focus="$el.select()">
                            <button type="button" class="btn btn-light" x-on:click="$refs.link.select(); (navigator.clipboard?.writeText($refs.link.value) ?? Promise.reject()).catch(() => document.execCommand('copy')).then(() => { copied = true; setTimeout(() => copied = false, 2000) })" x-text="copied ? 'Copied' : 'Copy'">Copy</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-7">
            <x-ui.table title="Tills" :rows="$tills">
                <x-slot:filters><button type="button" class="btn btn-sm btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New till</button></x-slot:filters>
                <x-slot:head><th>Name</th><th>Code</th><th>Shift</th><th>Device</th><th>Status</th><th></th></x-slot:head>
                @foreach ($tills as $row)
                    <tr wire:key="{{ $row->id }}">
                        <td class="fw-medium">{{ $row->name }}</td>
                        <td>{{ $row->code }}</td>
                        <td>{{ in_array($row->id, $openTills, true) ? 'Open' : 'Closed' }}</td>
                        <td>
                            @if ($device = $devices->get($row->device_id))
                                {{ $device->name }}<div class="text-muted fs-12">Fryline POS{{ $device->app_version ? " {$device->app_version}" : '' }}, last seen {{ local_time($device->last_seen_at) }}</div>
                            @else
                                {{ $row->device_id ? 'Linked' : 'Not linked' }}
                            @endif
                        </td>
                        <td><x-ui.status :active="$row->is_active" /></td>
                        <td class="text-end">
                            @if ($row->device_id)
                                <x-ui.action icon="ri-link-unlink" color="warning" label="Unlink device" x-on:click="$confirm('Only unlink a till whose device is lost or replaced. Sales not yet sent stay on that device until it is linked again.', () => $wire.unlink({{ $row->id }}), { button: 'Unlink' })" />
                            @endif
                            <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $row->id }})" />
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            <x-ui.table title="Kitchen screens" :rows="$screens" empty="No device uses the Fryline Kitchen app in this shop.">
                <x-slot:head><th>Device</th><th>Last seen</th><th></th></x-slot:head>
                @foreach ($screens as $screen)
                    <tr wire:key="screen-{{ $screen->id }}">
                        <td class="fw-medium">{{ $screen->name }}<div class="text-muted fs-12 fw-normal">Fryline Kitchen{{ $screen->app_version ? " {$screen->app_version}" : '' }}</div></td>
                        <td>{{ local_time($screen->last_seen_at) }}</td>
                        <td class="text-end"><x-ui.action icon="ri-link-unlink" color="warning" label="Disconnect" x-on:click="$confirm('This device stops showing orders at once. A manager has to sign it in again to use it.', () => $wire.disconnect({{ $screen->id }}), { button: 'Disconnect' })" /></td>
                    </tr>
                @endforeach
            </x-ui.table>
            <x-ui.table title="Kiosks" :rows="$kiosks" empty="No device uses the Kiosk app in this shop.">
                <x-slot:head><th>Device</th><th>Last seen</th><th>Status</th><th></th></x-slot:head>
                @foreach ($kiosks as $kiosk)
                    <tr wire:key="kiosk-{{ $kiosk->id }}">
                        <td class="fw-medium">{{ $kiosk->name }}<div class="text-muted fs-12 fw-normal">Kiosk{{ $kiosk->app_version ? " {$kiosk->app_version}" : '' }}</div></td>
                        <td>{{ local_time($kiosk->last_seen_at) }}</td>
                        <td>@if ($kiosk->paused_at) <x-ui.badge color="warning">Paused</x-ui.badge> @elseif ($openTills) <x-ui.badge color="success">Open</x-ui.badge> @else <x-ui.badge color="secondary">Opens with a shift</x-ui.badge> @endif</td>
                        <td class="text-end">
                            @if ($kiosk->paused_at)
                                <x-ui.action icon="ri-play-line" color="success" label="Take orders again" wire:click="pauseKiosk({{ $kiosk->id }}, false)" />
                            @else
                                <x-ui.action icon="ri-pause-line" label="Pause" wire:click="pauseKiosk({{ $kiosk->id }}, true)" />
                            @endif
                            <x-ui.action icon="ri-link-unlink" color="warning" label="Disconnect" x-on:click="$confirm('This kiosk stops taking orders at once. A manager has to sign it in again to use it.', () => $wire.disconnectKiosk({{ $kiosk->id }}), { button: 'Disconnect' })" />
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            <p class="text-muted fs-12">Kiosks take orders while a till shift is open. An order that is paid at the counter goes to the kitchen once the till has taken the money, and is cancelled by itself after {{ \App\Services\KioskOrderService::COUNTER_MINUTES }} minutes.</p>
        </div>
    </div>
    <x-ui.modal id="till" :title="$editing ? 'Edit till' : 'New till'" submit="saveTill">
        <x-ui.input label="Name" model="till.name" placeholder="Front counter" required />
        <x-ui.input label="Code" model="till.code" hint="Starts every order number from this till, such as T1-0042." required />
        <x-ui.switch label="Active" model="till.is_active" />
    </x-ui.modal>
</div>
