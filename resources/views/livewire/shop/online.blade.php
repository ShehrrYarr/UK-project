<?php

use App\Exceptions\PostcodeLookupFailed;
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{DeliveryArea, Shop, ShopHours};
use App\Services\{PostcodeLookup, StoreCheckout};
use App\Support\Postcode;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Online ordering')] class extends Component
{
    use InteractsWithUi;

    public const DAYS = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private const SETTINGS = ['online_enabled', 'collection_enabled', 'delivery_enabled', 'pay_on_collection', 'pay_on_delivery', 'auto_accept', 'accept_minutes', 'delivery_minutes', 'delivery_by'];

    #[Url(except: 'general')]
    public string $tab = 'general';

    /** @var array<string, mixed> */
    public array $settings = [];

    /** @var array<string, mixed> */
    public array $place = ['address' => '', 'postcode' => '', 'latitude' => null, 'longitude' => null];

    /** @var array<int, array<string, array{open: bool, opens: string, closes: string}>> */
    public array $hours = [];

    public string $closed_date = '';

    public ?int $editing = null;

    /** @var array<string, string> */
    public array $area = ['max_miles' => '', 'postcode' => '', 'fee' => '', 'min_order' => ''];

    public function mount(TenantContext $context): void
    {
        abort_unless($context->tenant()->hasOnlineOrdering(), 404);
        $shop = $context->shop();
        $this->settings = $shop->only(self::SETTINGS);
        $this->place = array_map(fn ($value) => $value ?? '', $shop->only(['address', 'postcode'])) + $shop->only(['latitude', 'longitude']);

        $saved = $shop->hours->keyBy(fn (ShopHours $row) => $row->weekday.$row->service);
        foreach (array_keys(self::DAYS) as $day) {
            foreach (['collection', 'delivery'] as $service) {
                $row = $saved[$day.$service] ?? null;
                $this->hours[$day][$service] = ['open' => $row !== null, 'opens' => substr($row->opens ?? '11:00', 0, 5), 'closes' => substr($row->closes ?? '22:00', 0, 5)];
            }
        }
    }

    public function with(TenantContext $context): array
    {
        $shop = $context->shop();

        return [
            'shop' => $shop, 'cards' => app(StoreCheckout::class)->payments($shop),
            'areas' => DeliveryArea::where('type', $this->settings['delivery_by'])->orderBy('max_miles')->orderBy('postcode')->get(),
            'missing' => $this->missing($shop),
            'closedDates' => collect($shop->closed_dates)->filter(fn ($date) => $date >= now(tenant_timezone())->toDateString())->sort()->values(),
        ];
    }

    /** @return list<string> what still stops customers from ordering */
    private function missing(Shop $shop): array
    {
        $shop->load('hours', 'deliveryAreas');
        $missing = $shop->latitude === null ? ['Set the shop\'s location.'] : [];
        foreach (['collection', 'delivery'] as $service) {
            if ($shop->{"{$service}_enabled"} && $shop->hours->where('service', $service)->isEmpty()) {
                $missing[] = "Add {$service} hours.";
            }
        }
        if ($shop->delivery_enabled && $shop->deliveryAreas->where('type', $shop->delivery_by)->isEmpty()) {
            $missing[] = 'Add at least one delivery area.';
        }

        return $missing;
    }

    public function saveSettings(TenantContext $context): void
    {
        $data = $this->validate([
            'settings.online_enabled' => 'boolean', 'settings.collection_enabled' => 'boolean', 'settings.delivery_enabled' => 'boolean',
            'settings.pay_on_collection' => 'boolean', 'settings.pay_on_delivery' => 'boolean', 'settings.auto_accept' => 'boolean',
            'settings.accept_minutes' => 'required|integer|between:2,60', 'settings.delivery_minutes' => 'required|integer|between:5,180',
            'settings.delivery_by' => 'required|in:distance,postcode',
        ], [], ['settings.accept_minutes' => 'time to accept an order', 'settings.delivery_minutes' => 'delivery time'])['settings'];
        $context->shop()->update($data);
        $this->toast('Settings saved.');
    }

    /** Changing how areas are set takes effect at once, so the list below always matches what customers get. */
    public function updatedSettingsDeliveryBy(string $value, TenantContext $context): void
    {
        $this->validateOnly('settings.delivery_by', ['settings.delivery_by' => 'required|in:distance,postcode']);
        $context->shop()->update(['delivery_by' => $value]);
    }

    public function pause(int $minutes, TenantContext $context): void
    {
        abort_unless(in_array($minutes, [0, 30, 60, 1440], true), 422);
        $until = match ($minutes) {
            0 => null,
            1440 => now(tenant_timezone())->addDay()->startOfDay()->utc(),
            default => now()->addMinutes($minutes),
        };
        $context->shop()->update(['online_paused_until' => $until]);
        $this->toast($until ? 'Online orders are paused.' : 'Online orders are on again.');
    }

    public function findPostcode(PostcodeLookup $postcodes): void
    {
        $this->resetErrorBag();
        try {
            $found = $postcodes->find($this->place['postcode']);
        } catch (PostcodeLookupFailed) {
            $this->addError('place.postcode', 'The postcode service is not answering. Place the pin on the map instead.');

            return;
        }
        if ($found === null) {
            $this->addError('place.postcode', 'That postcode does not exist.');

            return;
        }
        $this->place['postcode'] = $found['postcode'];
        $this->place['longitude'] = $found['lng'];
        $this->place['latitude'] = $found['lat'];
    }

    public function savePlace(TenantContext $context): void
    {
        $this->place['postcode'] = Postcode::normalise($this->place['postcode']) ?? $this->place['postcode'];
        $data = $this->validate([
            'place.address' => 'required|string|max:1000', 'place.postcode' => ['required', 'regex:'.Postcode::PATTERN],
            // Roughly the UK, so a pin dropped in the wrong country is caught.
            'place.latitude' => 'required|numeric|between:49,61', 'place.longitude' => 'required|numeric|between:-9,2.5',
        ], ['place.postcode.regex' => 'Enter a full UK postcode, such as NW1 8AB.', 'place.latitude.*' => 'Place the pin on the shop, in the UK.', 'place.longitude.*' => 'Place the pin on the shop, in the UK.'],
            ['place.address' => 'address', 'place.postcode' => 'postcode'])['place'];
        $context->shop()->update($data);
        $this->toast('Location saved.');
    }

    public function copyHours(): void
    {
        foreach ($this->hours as $day => $row) {
            $this->hours[$day]['delivery'] = $row['collection'];
        }
    }

    public function saveHours(TenantContext $context): void
    {
        $this->validate([
            'hours' => 'required|array:1,2,3,4,5,6,7', 'hours.*' => 'array:collection,delivery', 'hours.*.*.open' => 'boolean',
            'hours.*.*.opens' => 'required|date_format:H:i', 'hours.*.*.closes' => 'required|date_format:H:i',
        ], ['hours.*' => 'Enter an opening and a closing time.']);
        DB::transaction(function () {
            ShopHours::query()->delete();
            foreach ($this->hours as $day => $services) {
                foreach ($services as $service => $row) {
                    if ($row['open']) {
                        ShopHours::create(['service' => $service, 'weekday' => $day, 'opens' => $row['opens'], 'closes' => $row['closes']]);
                    }
                }
            }
        });
        $this->toast('Hours saved.');
    }

    public function addClosedDate(TenantContext $context): void
    {
        $this->validate(['closed_date' => 'required|date_format:Y-m-d|after_or_equal:'.now(tenant_timezone())->toDateString()], ['closed_date.*' => 'Choose today or a later date.']);
        $context->shop()->update(['closed_dates' => collect($context->shop()->closed_dates)->push($this->closed_date)->unique()->sort()->values()->all()]);
        $this->reset('closed_date');
    }

    public function removeClosedDate(string $date, TenantContext $context): void
    {
        $context->shop()->update(['closed_dates' => collect($context->shop()->closed_dates)->reject($date)->values()->all()]);
    }

    public function editArea(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('area');
        if ($id) {
            $this->area = array_map(fn ($value) => (string) $value, DeliveryArea::findOrFail($id)->only(array_keys($this->area)));
        }
        $this->openModal('area');
    }

    public function saveArea(TenantContext $context): void
    {
        $type = $context->shop()->delivery_by;
        $byDistance = $type === 'distance';
        if (! $byDistance) {
            $this->area['postcode'] = Postcode::normaliseArea($this->area['postcode']) ?? $this->area['postcode'];
        }
        $unique = fn (string $column) => Rule::unique('delivery_areas', $column)->where('shop_id', $context->shopId())->where('type', $type)->ignore($this->editing);
        $this->validate([
            'area.max_miles' => $byDistance ? ['required', 'numeric', 'decimal:0,1', 'between:0.1,50', $unique('max_miles')] : 'nullable',
            'area.postcode' => $byDistance ? 'nullable' : ['required', 'regex:/^[A-Z]{1,2}\d[A-Z\d]?( \d)?$/', $unique('postcode')],
            'area.fee' => 'required|numeric|decimal:0,2|between:0,100', 'area.min_order' => 'nullable|numeric|decimal:0,2|between:0,1000',
        ], ['area.postcode.regex' => 'Enter the first part of a postcode, such as NW1, or NW1 8 for a smaller area.', 'area.*.unique' => 'This area is already in the list.'],
            ['area.max_miles' => 'distance', 'area.postcode' => 'postcode', 'area.fee' => 'delivery fee', 'area.min_order' => 'minimum order']);

        ($this->editing ? DeliveryArea::findOrFail($this->editing) : new DeliveryArea(['type' => $type]))->fill([
            'max_miles' => $byDistance ? $this->area['max_miles'] : null, 'postcode' => $byDistance ? null : $this->area['postcode'],
            'fee' => $this->area['fee'], 'min_order' => $this->area['min_order'] ?: '0',
        ])->save();
        $this->closeModal('area');
        $this->toast('Delivery area saved.');
    }

    public function deleteArea(int $id): void
    {
        DeliveryArea::findOrFail($id)->delete();
        $this->toast('Delivery area removed.');
    }
}; ?>

<div>
    <x-ui.header title="Online ordering" parent="Set up">
        @if ($shop->online_enabled)
            @if ($shop->isPaused())
                <x-ui.badge color="warning" class="fs-12">Paused until {{ local_time($shop->online_paused_until, 'H:i') }}</x-ui.badge>
                <button type="button" class="btn btn-success" wire:click="pause(0)">Take orders again</button>
            @else
                <div class="dropdown">
                    <button type="button" class="btn btn-warning dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="ri-pause-circle-line me-1"></i>Pause orders</button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <button type="button" class="dropdown-item" wire:click="pause(30)">For 30 minutes</button>
                        <button type="button" class="dropdown-item" wire:click="pause(60)">For 1 hour</button>
                        <button type="button" class="dropdown-item" wire:click="pause(1440)">For the rest of today</button>
                    </div>
                </div>
            @endif
        @endif
    </x-ui.header>

    @if ($missing)
        <div class="alert alert-warning"><strong>Before customers can order here:</strong> {{ implode(' ', $missing) }}</div>
    @endif

    <ul class="nav nav-tabs mb-4">
        @foreach (['general' => 'General', 'location' => 'Location', 'hours' => 'Opening hours', 'delivery' => 'Delivery areas'] as $key => $label)
            <li class="nav-item"><button type="button" class="nav-link {{ $tab === $key ? 'active' : '' }}" wire:click="$set('tab', '{{ $key }}')">{{ $label }}</button></li>
        @endforeach
    </ul>

    @if ($tab === 'general')
        <form class="card" wire:submit="saveSettings" wire:key="general">
            <div class="card-body">
                <div class="row">
                    <div class="col-lg-6">
                        <h6 class="mb-4">What customers can order</h6>
                        <x-ui.switch label="Take online orders" model="settings.online_enabled" />
                        <x-ui.switch label="Pickup" model="settings.collection_enabled" />
                        <x-ui.switch label="Delivery" model="settings.delivery_enabled" />
                        <h6 class="mb-4 mt-6">Card payments online</h6>
                        <p class="mb-4"><x-ui.badge :color="$cards['gateway'] ? ($cards['test_mode'] ? 'warning' : 'success') : 'secondary'">{{ $cards['gateway'] ? ($cards['test_mode'] ? 'Test payments' : 'On') : 'Off' }}</x-ui.badge>
                            <span class="form-text d-block">{{ $cards['gateway'] ? ($cards['test_mode'] ? 'No real money is taken yet.' : 'Customers can pay by card, Apple Pay or Google Pay.') : 'Customers of this shop cannot pay by card online.' }} The Super Admin sets this up in Settings.</span></p>
                        <h6 class="mb-4 mt-6">Paying in person</h6>
                        <x-ui.switch label="Pay at pickup" model="settings.pay_on_collection" />
                        <x-ui.switch label="Pay the driver" model="settings.pay_on_delivery" />
                    </div>
                    <div class="col-lg-6">
                        <h6 class="mb-4">New orders</h6>
                        <x-ui.switch label="Accept orders automatically" model="settings.auto_accept" hint="Orders go straight to the kitchen screen. When off, staff accept or reject each one." live />
                        @unless ($settings['auto_accept'])
                            <x-ui.input label="Time to accept an order" model="settings.accept_minutes" suffix="minutes" inputmode="numeric" hint="After this the order is rejected and any card payment is released." required />
                        @endunless
                        <x-ui.input label="Extra time for delivery" model="settings.delivery_minutes" suffix="minutes" inputmode="numeric" hint="Added to this shop's preparation time of {{ $shop->prep_minutes }} minutes when telling customers how long it takes." required />
                    </div>
                </div>
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Save</button>
            </div>
        </form>
    @elseif ($tab === 'location')
        <form class="card" wire:submit="savePlace" wire:key="location">
            <div class="card-body row">
                <div class="col-lg-4">
                    <x-ui.textarea label="Address" model="place.address" required />
                    <x-ui.field label="Postcode" model="place.postcode" required>
                        <div class="input-group">
                            <input type="text" id="f-place-postcode" wire:model="place.postcode" class="form-control" autocomplete="postal-code">
                            <button type="button" class="btn btn-light" wire:click="findPostcode" wire:loading.attr="disabled">Find</button>
                        </div>
                    </x-ui.field>
                    <p class="text-muted">Drag the pin to the front door, or click the map to move it. Customers see this place, and their distance is measured from it.</p>
                    @if ($errors->hasAny(['place.latitude', 'place.longitude'])) <div class="invalid-feedback d-block mb-4">Place the pin on the shop, in the UK.</div> @endif
                    <button type="submit" class="btn btn-primary mb-4" wire:loading.attr="disabled">Save location</button>
                </div>
                <div class="col-lg-8" wire:ignore x-data="shopPin($wire.entangle('place.latitude'), $wire.entangle('place.longitude'), @js(config('services.map.tiles')), @js(config('services.map.attribution')))">
                    <div x-ref="map" class="rounded border h-450px" style="min-height: 420px; z-index: 0"></div>
                </div>
            </div>
        </form>
    @elseif ($tab === 'hours')
        <div class="row" wire:key="hours">
            <div class="col-xl-8">
                <form class="card" wire:submit="saveHours">
                    <div class="card-header hstack justify-content-between"><h5 class="card-title mb-0">Weekly hours</h5><button type="button" class="btn btn-sm btn-light" wire:click="copyHours">Copy pickup hours to delivery</button></div>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead><tr><th>Day</th><th>Pickup</th><th>Delivery</th></tr></thead>
                            <tbody>
                                @foreach ($this::DAYS as $day => $name)
                                    <tr wire:key="d{{ $day }}">
                                        <th class="fw-medium">{{ $name }}</th>
                                        @foreach (['collection', 'delivery'] as $service)
                                            <td>
                                                <div class="hstack gap-2">
                                                    <div class="form-check form-switch mb-0"><input type="checkbox" class="form-check-input" wire:model.live="hours.{{ $day }}.{{ $service }}.open" aria-label="{{ $name }} {{ \App\Models\Shop::serviceName($service) }}"></div>
                                                    @if ($hours[$day][$service]['open'])
                                                        <input type="time" class="form-control form-control-sm w-auto" wire:model="hours.{{ $day }}.{{ $service }}.opens" aria-label="{{ $name }} {{ \App\Models\Shop::serviceName($service) }} opens" required>
                                                        <span>to</span>
                                                        <input type="time" class="form-control form-control-sm w-auto" wire:model="hours.{{ $day }}.{{ $service }}.closes" aria-label="{{ $name }} {{ \App\Models\Shop::serviceName($service) }} closes" required>
                                                    @else
                                                        <span class="text-muted">Closed</span>
                                                    @endif
                                                </div>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="card-body border-top">
                        @if ($errors->has('hours.*')) <div class="invalid-feedback d-block mb-3">Enter an opening and a closing time.</div> @endif
                        <p class="text-muted">To close after midnight, enter the early-morning time, such as 11:00 to 01:00.</p>
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Save hours</button>
                    </div>
                </form>
            </div>
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0">Closed days</h5></div>
                    <div class="card-body">
                        <p class="text-muted">Bank holidays and other days without online orders.</p>
                        <form class="hstack gap-2 align-items-start" wire:submit="addClosedDate">
                            <x-ui.date col="flex-grow-1" model="closed_date" /><button type="submit" class="btn btn-light">Add</button>
                        </form>
                        @foreach ($closedDates as $date)
                            <div class="hstack justify-content-between border-top pt-2 mt-2" wire:key="{{ $date }}">{{ \Carbon\Carbon::parse($date)->format('D d/m/Y') }}
                                <x-ui.action icon="ri-close-line" color="danger" label="Remove" wire:click="removeClosedDate('{{ $date }}')" /></div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    @else
        <div wire:key="delivery">
            <x-ui.table title="Delivery areas" :rows="$areas" empty="No areas yet, so nobody can order a delivery.">
                <x-slot:filters>
                    <x-ui.select col="" model="settings.delivery_by" :options="['distance' => 'By distance', 'postcode' => 'By postcode']" live class="form-select-sm" aria-label="Set areas by" />
                    <button type="button" class="btn btn-sm btn-primary" wire:click="editArea"><i class="ri-add-line me-1"></i>New area</button>
                </x-slot:filters>
                <x-slot:head><th>Area</th><th>Delivery fee</th><th>Minimum order</th><th></th></x-slot:head>
                @foreach ($areas as $row)
                    <tr wire:key="{{ $row->id }}">
                        <td class="fw-medium">{{ $row->type === 'distance' ? 'Up to '.qty($row->max_miles).' miles' : $row->postcode }}</td>
                        <td>{{ (float) $row->fee > 0 ? money($row->fee) : 'Free' }}</td>
                        <td>{{ (float) $row->min_order > 0 ? money($row->min_order) : 'None' }}</td>
                        <td class="text-end">
                            <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="editArea({{ $row->id }})" />
                            <x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove" x-on:click="$confirm('Customers there can no longer order a delivery.', () => $wire.deleteArea({{ $row->id }}))" />
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            <p class="text-muted fs-12">Distance is measured in a straight line from the shop's pin to the customer's postcode.</p>
        </div>
    @endif

    <x-ui.modal id="area" :title="$editing ? 'Edit delivery area' : 'New delivery area'" submit="saveArea">
        @if ($shop->delivery_by === 'distance')
            <x-ui.input label="Up to" model="area.max_miles" suffix="miles" inputmode="decimal" hint="The nearest band that reaches the customer is used." required />
        @else
            <x-ui.input label="Postcode area" model="area.postcode" placeholder="NW1" hint="NW1 covers every NW1 address but not NW10. Use NW1 8 for a smaller area." required />
        @endif
        <div class="row">
            <x-ui.input col="col-sm-6 mb-4" label="Delivery fee" model="area.fee" prefix="£" inputmode="decimal" hint="0 for free." required />
            <x-ui.input col="col-sm-6 mb-4" label="Minimum order" model="area.min_order" prefix="£" inputmode="decimal" hint="Leave empty for none." />
        </div>
    </x-ui.modal>
</div>
