<?php

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Customer, LoyaltyEntry};
use App\Support\{Decimal, LoyaltyRules};
use App\Tenancy\TenantContext;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Loyalty points')] class extends Component
{
    use InteractsWithUi;

    /** @var array<string, mixed> */
    public array $form = [];

    public function mount(TenantContext $context): void
    {
        $this->form = ($context->tenant()->loyalty ?? []) + LoyaltyRules::DEFAULTS;
        $this->form['months'] = (string) ($this->form['months'] ?? '');
    }

    public function with(TenantContext $context): array
    {
        $open = (int) LoyaltyEntry::usable()->sum('remaining');
        $rules = LoyaltyRules::of($context->tenant());

        return [
            'customers' => Customer::count(), 'open' => $open, 'worth' => $rules ? money(Decimal::fromPence($rules->worth($open))) : null,
            'earned' => (int) LoyaltyEntry::where('type', 'earned')->sum('points'),
            'spent' => -(int) LoyaltyEntry::where('type', '!=', 'earned')->sum('points'),
        ];
    }

    public function save(TenantContext $context): void
    {
        $data = $this->validate([
            'form.enabled' => 'boolean', 'form.per_pound' => 'required|integer|between:1,100', 'form.points' => 'required|integer|between:1,100000',
            'form.value' => 'required|numeric|decimal:0,2|between:0.01,1000', 'form.months' => 'nullable|integer|between:1,60',
        ], [], ['form.per_pound' => 'points earned', 'form.points' => 'points', 'form.value' => 'discount', 'form.months' => 'months'])['form'];
        $context->tenant()->update(['loyalty' => [
            'enabled' => (bool) $data['enabled'], 'per_pound' => (int) $data['per_pound'], 'points' => (int) $data['points'], 'value' => bcadd((string) $data['value'], '0', 2), 'months' => $data['months'] ? (int) $data['months'] : null,
        ]]);
        $this->toast('Loyalty points saved.');
    }
}; ?>

<div>
    <x-ui.header title="Loyalty points" parent="Online customers" />
    <div class="row">
        <x-ui.stat icon="ri-group-line" label="Customer accounts" :value="number_format($customers)" />
        <x-ui.stat icon="ri-vip-crown-line" color="warning" label="Points customers can spend" :value="number_format($open)" :hint="$worth ? 'Worth up to '.$worth : null" />
        <x-ui.stat icon="ri-add-circle-line" color="success" label="Points earned so far" :value="number_format($earned)" />
        <x-ui.stat icon="ri-price-tag-3-line" color="info" label="Points spent so far" :value="number_format($spent)" />
    </div>
    <form class="card" wire:submit="save">
        <div class="card-header"><h5 class="card-title mb-0">How it works</h5></div>
        <div class="card-body">
            <x-ui.switch label="Give loyalty points on online and kiosk orders" model="form.enabled" hint="Only customers with an account earn points. They can use them online and at the kiosks of any of your shops, but not at the till." />
            <div class="row">
                <x-ui.input col="col-sm-6 col-xl-3 mb-4" label="Points for every £1 spent" model="form.per_pound" inputmode="numeric" hint="On food, not delivery or tips." required />
                <x-ui.input col="col-sm-6 col-xl-3 mb-4" label="Points needed for a discount" model="form.points" inputmode="numeric" required />
                <x-ui.input col="col-sm-6 col-xl-3 mb-4" label="Discount they give" model="form.value" inputmode="decimal" prefix="£" required />
                <x-ui.input col="col-sm-6 col-xl-3 mb-4" label="Points expire after" model="form.months" inputmode="numeric" suffix="months" hint="Empty means never." />
            </div>
            <p class="text-muted">Points are added once an order is paid and handed over, and taken back when it is refunded. A new expiry only applies to points earned from now on.</p>
            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Save changes</button>
        </div>
    </form>
</div>
