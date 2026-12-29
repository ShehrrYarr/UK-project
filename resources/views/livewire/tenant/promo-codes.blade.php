<?php

use App\Enums\AmountType;
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{KioskOrder, OnlineOrder, PromoCode};
use App\Tenancy\TenantContext;
use Illuminate\Validation\Rule;
use Livewire\Attributes\{Locked, Title};
use Livewire\Volt\Component;

new #[Title('Promo codes')] class extends Component
{
    use InteractsWithUi;

    #[Locked]
    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = ['code' => '', 'type' => 'percent', 'value' => '', 'min_spend' => '0', 'last_day' => '', 'max_uses' => '', 'for_whom' => 'all', 'is_active' => true];

    public function with(): array
    {
        return ['codes' => PromoCode::withCount(['uses', 'kioskUses'])->withSum('uses', 'discount_amount')->withSum('kioskUses', 'discount_amount')->orderByDesc('is_active')->orderBy('code')->get()];
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form');
        if ($id) {
            $promo = PromoCode::findOrFail($id);
            $this->form = ['code' => $promo->code, 'type' => $promo->type->value, 'value' => qty($promo->value), 'min_spend' => qty($promo->min_spend), 'last_day' => $promo->last_day?->toDateString() ?? '',
                'max_uses' => (string) ($promo->max_uses ?? ''), 'for_whom' => $promo->for_whom, 'is_active' => $promo->is_active];
        }
        $this->openModal('promo');
    }

    public function save(TenantContext $context): void
    {
        $this->form['code'] = PromoCode::normalise((string) $this->form['code']);
        $this->validate([
            'form.code' => ['required', 'regex:/^[A-Z0-9-]{3,20}$/', Rule::unique('promo_codes', 'code')->where('tenant_id', $context->tenantId())->ignore($this->editing)],
            'form.type' => ['required', Rule::enum(AmountType::class)],
            'form.value' => ['required', 'numeric', 'decimal:0,2', 'gt:0', $this->form['type'] === 'percent' ? 'max:100' : 'max:9999'],
            'form.min_spend' => 'required|numeric|decimal:0,2|min:0|max:9999', 'form.last_day' => 'nullable|date_format:Y-m-d', 'form.max_uses' => 'nullable|integer|min:1|max:1000000',
            'form.for_whom' => ['required', Rule::in(array_keys(PromoCode::FOR_WHOM))], 'form.is_active' => 'boolean',
        ], ['form.code.regex' => 'Use 3 to 20 letters, numbers or dashes.'], ['form.code' => 'code', 'form.value' => 'amount', 'form.min_spend' => 'minimum order', 'form.max_uses' => 'limit', 'form.last_day' => 'last day']);
        ($this->editing ? PromoCode::findOrFail($this->editing) : new PromoCode)->fill(['last_day' => $this->form['last_day'] ?: null, 'max_uses' => $this->form['max_uses'] ?: null] + $this->form)->save();
        $this->closeModal('promo');
        $this->toast('Promo code saved.');
    }

    public function delete(int $id): void
    {
        $promo = PromoCode::findOrFail($id);
        if (OnlineOrder::where('promo_code_id', $id)->exists() || KioskOrder::where('promo_code_id', $id)->exists()) {
            $this->toast('This code is used on past orders. Turn it off instead.', 'error');

            return;
        }
        $promo->delete();
        $this->toast('Promo code deleted.');
    }
}; ?>

<div>
    <x-ui.header title="Promo codes" parent="Online customers">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New code</button>
    </x-ui.header>
    <x-ui.table title="Codes customers type at the online checkout or a kiosk" :rows="$codes" empty="No promo codes yet.">
        <x-slot:head><th>Code</th><th>Discount</th><th>Minimum order</th><th>Who</th><th>Last day</th><th>Used</th><th class="text-end">Given away</th><th>Status</th><th></th></x-slot:head>
        @foreach ($codes as $promo)
            <tr wire:key="{{ $promo->id }}">
                <td class="fw-medium">{{ $promo->code }}</td>
                <td>{{ $promo->describe() }}</td>
                <td>{{ $promo->min_spend === '0.00' ? '-' : money($promo->min_spend) }}</td>
                <td>{{ \App\Models\PromoCode::FOR_WHOM[$promo->for_whom] }}</td>
                <td>{{ $promo->last_day?->format('d/m/Y') ?? '-' }}</td>
                <td>{{ $promo->uses_count + $promo->kiosk_uses_count }}{{ $promo->max_uses ? " of {$promo->max_uses}" : '' }}</td>
                <td class="text-end">{{ money(bcadd((string) ($promo->uses_sum_discount_amount ?? '0'), (string) ($promo->kiosk_uses_sum_discount_amount ?? '0'), 2)) }}</td>
                <td>@if ($promo->is_active && $promo->hasEnded()) <x-ui.badge color="secondary">Ended</x-ui.badge> @else <x-ui.status :active="$promo->is_active" /> @endif</td>
                <td class="text-end">
                    <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $promo->id }})" />
                    <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Delete this code?', () => $wire.delete({{ $promo->id }}))" />
                </td>
            </tr>
        @endforeach
    </x-ui.table>
    <p class="text-muted">To show a code on your storefront, add it to an offer in Settings, Content. "Given away" includes loyalty points used on the same order.</p>
    <x-ui.modal id="promo" :title="$editing ? 'Edit promo code' : 'New promo code'" submit="save">
        <x-ui.input label="Code" model="form.code" placeholder="WELCOME10" maxlength="20" required />
        <div class="row">
            <x-ui.select col="col-sm-6 mb-4" label="Type" model="form.type" :options="['percent' => 'Percentage', 'fixed' => 'Fixed amount']" live />
            <x-ui.input col="col-sm-6 mb-4" label="Amount" model="form.value" inputmode="decimal" :suffix="$form['type'] === 'percent' ? '%' : null" :prefix="$form['type'] === 'percent' ? null : '£'" required />
            <x-ui.input col="col-sm-6 mb-4" label="Minimum order" model="form.min_spend" inputmode="decimal" prefix="£" hint="Before delivery." required />
            <x-ui.select col="col-sm-6 mb-4" label="Who can use it" model="form.for_whom" :options="\App\Models\PromoCode::FOR_WHOM" />
            <x-ui.date col="col-sm-6 mb-4" label="Last day" model="form.last_day" hint="Empty means no end." />
            <x-ui.input col="col-sm-6 mb-4" label="Total uses" model="form.max_uses" inputmode="numeric" hint="Empty means no limit." />
        </div>
        <x-ui.switch label="Active" model="form.is_active" hint="Customers always pay at least £1, whatever the discount. Customers are recognised by their account, email address or phone number." />
    </x-ui.modal>
</div>
