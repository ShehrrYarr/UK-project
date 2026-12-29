<?php

use App\Enums\{AmountType, OrderType};
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{MenuItem, ServiceFee, TaxRate};
use App\Support\ShopPulse;
use App\Tenancy\{ShopScope, TenantContext};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Used in two places. At head office it manages brand-wide taxes and fees; inside a
 * shop it manages that shop's own, and shows the brand-wide ones read-only.
 */
new #[Title('Taxes and fees')] class extends Component
{
    use InteractsWithUi;

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $tax = ['name' => '', 'rate' => '', 'is_default' => false, 'is_active' => true];

    /** @var array<string, mixed> */
    public array $fee = ['name' => '', 'type' => 'percent', 'value' => '', 'applies_to' => 'both', 'tax_rate_id' => '', 'is_automatic' => false, 'is_active' => true];

    public function with(TenantContext $context): array
    {
        $shopId = $context->shopId();
        $visible = fn ($q) => $q->whereNull('shop_id')->when($shopId, fn ($q) => $q->orWhere('shop_id', $shopId));

        return [
            'shopId' => $shopId,
            'taxes' => TaxRate::where($visible)->orderBy('shop_id')->orderByDesc('rate')->get(),
            'fees' => ServiceFee::with('taxRate')->where($visible)->orderBy('shop_id')->orderBy('name')->get(),
        ];
    }

    public function editTax(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('tax');
        if ($id) {
            $rate = $this->own(TaxRate::class, $id);
            $this->tax = ['name' => $rate->name, 'rate' => qty($rate->rate), 'is_default' => $rate->is_default, 'is_active' => $rate->is_active];
        }
        $this->openModal('tax');
    }

    public function saveTax(TenantContext $context): void
    {
        $this->validate([
            'tax.name' => 'required|string|max:100',
            'tax.rate' => 'required|numeric|decimal:0,2|min:0|max:100',
            'tax.is_default' => 'boolean',
            'tax.is_active' => 'boolean',
        ], [], ['tax.name' => 'name', 'tax.rate' => 'rate']);

        $rate = $this->editing ? $this->own(TaxRate::class, $this->editing) : new TaxRate;
        $keepsDefault = $this->tax['is_default'] && $this->tax['is_active'];

        // Every shop falls back to the brand's default rate, so there must always be one.
        if ($context->shopId() === null && $rate->exists && $rate->is_default && ! $keepsDefault) {
            $this->addError('tax.is_default', 'Make another rate the default first.');

            return;
        }

        DB::transaction(function () use ($rate, $context, $keepsDefault) {
            if ($keepsDefault) {
                TaxRate::where('shop_id', $context->shopId())->update(['is_default' => false]);
                $rate->syncOriginal();
            }
            $rate->fill($this->tax + ['shop_id' => $context->shopId()]);
            $rate->is_default = $keepsDefault;
            $rate->exists ? TaxRate::whereKey($rate->id)->update($rate->only(['name', 'rate', 'is_default', 'is_active'])) : $rate->save();
            $context->shopId() === null ? ShopPulse::brandChanged($context->tenantId()) : ShopPulse::menuChanged($context->shopId());
        });

        $this->closeModal('tax');
        $this->toast('VAT rate saved. Past receipts keep the rate they were sold at.');
    }

    public function deleteTax(int $id): void
    {
        $rate = $this->own(TaxRate::class, $id);
        $inUse = MenuItem::withoutGlobalScope(ShopScope::class)->withTrashed()->where('tax_rate_id', $id)->exists()
            || ServiceFee::where('tax_rate_id', $id)->exists();

        if ($inUse || ($rate->is_default && $rate->shop_id === null)) {
            $this->toast($inUse ? 'This rate is used by menu items or fees. Deactivate it instead.' : 'Make another rate the default first.', 'error');

            return;
        }
        $rate->delete();
        $this->toast('VAT rate deleted.');
    }

    public function editFee(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('fee');
        if ($id) {
            $fee = $this->own(ServiceFee::class, $id);
            $this->fee = ['name' => $fee->name, 'type' => $fee->type->value, 'value' => $fee->value, 'applies_to' => $fee->applies_to,
                'tax_rate_id' => (string) $fee->tax_rate_id, 'is_automatic' => $fee->is_automatic, 'is_active' => $fee->is_active];
        }
        $this->openModal('fee');
    }

    public function saveFee(TenantContext $context): void
    {
        $this->validate([
            'fee.name' => 'required|string|max:100',
            'fee.type' => ['required', Rule::enum(AmountType::class)],
            'fee.value' => ['required', 'numeric', 'decimal:0,2', 'gt:0', $this->fee['type'] === 'percent' ? 'max:100' : 'max:10000'],
            'fee.applies_to' => 'required|in:both,eat_in,takeaway',
            'fee.tax_rate_id' => ['required', Rule::exists('tax_rates', 'id')->where('tenant_id', $context->tenantId())
                ->where(fn ($q) => $q->whereNull('shop_id')->orWhere('shop_id', $context->shopId()))],
            'fee.is_automatic' => 'boolean',
            'fee.is_active' => 'boolean',
        ], [], ['fee.name' => 'name', 'fee.value' => 'amount', 'fee.tax_rate_id' => 'VAT rate']);

        $fee = $this->editing ? $this->own(ServiceFee::class, $this->editing) : new ServiceFee(['shop_id' => $context->shopId()]);
        $fee->fill($this->fee)->save();
        $this->closeModal('fee');
        $this->toast('Service fee saved.');
    }

    /** Head office edits brand-wide records; a shop edits only its own. */
    private function own(string $model, int $id): TaxRate|ServiceFee
    {
        return $model::where('shop_id', app(TenantContext::class)->shopId())->findOrFail($id);
    }
}; ?>

<div>
    <x-ui.header title="Taxes and fees" :parent="$shopId ? 'Set up' : 'Business'" />

    <x-ui.table title="VAT rates" :rows="$taxes">
        <x-slot:filters><button type="button" class="btn btn-sm btn-primary" wire:click="editTax"><i class="ri-add-line me-1"></i>New rate</button></x-slot:filters>
        <x-slot:head><th>Name</th><th>Rate</th><th>Used by</th><th>Default</th><th>Status</th><th></th></x-slot:head>
        @foreach ($taxes as $rate)
            <tr wire:key="t{{ $rate->id }}">
                <td class="fw-medium">{{ $rate->name }}</td>
                <td>{{ qty($rate->rate) }}%</td>
                <td>{{ $rate->shop_id ? 'This shop' : 'All shops' }}</td>
                <td>@if ($rate->is_default) <x-ui.badge color="primary">Default</x-ui.badge> @endif</td>
                <td><x-ui.status :active="$rate->is_active" /></td>
                <td class="text-end">
                    @if ($rate->shop_id === $shopId)
                        <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="editTax({{ $rate->id }})" />
                        <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Delete this VAT rate?', () => $wire.deleteTax({{ $rate->id }}))" />
                    @else
                        <span class="text-muted fs-12">Set by head office</span>
                    @endif
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.table title="Service fees" :rows="$fees" empty="No service fees.">
        <x-slot:filters><button type="button" class="btn btn-sm btn-primary" wire:click="editFee"><i class="ri-add-line me-1"></i>New fee</button></x-slot:filters>
        <x-slot:head><th>Name</th><th>Amount</th><th>Applies to</th><th>VAT</th><th>Added</th><th>Used by</th><th>Status</th><th></th></x-slot:head>
        @foreach ($fees as $row)
            <tr wire:key="f{{ $row->id }}">
                <td class="fw-medium">{{ $row->name }}</td>
                <td>{{ $row->type === \App\Enums\AmountType::Percent ? qty($row->value).'%' : money($row->value) }}</td>
                <td>{{ ['both' => 'All orders', 'eat_in' => 'Eat-In', 'takeaway' => 'Takeaway'][$row->applies_to] }}</td>
                <td>{{ $row->taxRate ? qty($row->taxRate->rate).'%' : '-' }}</td>
                <td>{{ $row->is_automatic ? 'Automatically' : 'By the cashier' }}</td>
                <td>{{ $row->shop_id ? 'This shop' : 'All shops' }}</td>
                <td><x-ui.status :active="$row->is_active" /></td>
                <td class="text-end">
                    @if ($row->shop_id === $shopId)
                        <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="editFee({{ $row->id }})" />
                    @else
                        <span class="text-muted fs-12">Set by head office</span>
                    @endif
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="tax" :title="$editing ? 'Edit VAT rate' : 'New VAT rate'" submit="saveTax">
        <x-ui.input label="Name" model="tax.name" required placeholder="Standard VAT" />
        <x-ui.input label="Rate" model="tax.rate" suffix="%" inputmode="decimal" required />
        <x-ui.switch label="Default rate" model="tax.is_default" :hint="$shopId ? 'Replaces the head office default for this shop.' : 'Used by menu items that have no rate of their own.'" />
        <x-ui.switch label="Active" model="tax.is_active" />
    </x-ui.modal>

    <x-ui.modal id="fee" :title="$editing ? 'Edit service fee' : 'New service fee'" submit="saveFee">
        <x-ui.input label="Name" model="fee.name" required placeholder="Service charge" />
        <div class="row">
            <x-ui.select col="col-sm-6 mb-4" label="Type" model="fee.type" :options="['percent' => 'Percentage', 'fixed' => 'Fixed amount']" live />
            <x-ui.input col="col-sm-6 mb-4" label="Amount" model="fee.value" inputmode="decimal" :suffix="$fee['type'] === 'percent' ? '%' : null" :prefix="$fee['type'] === 'percent' ? null : '£'" required />
            <x-ui.select col="col-sm-6 mb-4" label="Applies to" model="fee.applies_to" :options="['both' => 'All orders', 'eat_in' => 'Eat-In only', 'takeaway' => 'Takeaway only']" />
            <x-ui.select col="col-sm-6 mb-4" label="VAT rate" model="fee.tax_rate_id" placeholder="Choose..." required
                :options="$taxes->where('is_active', true)->mapWithKeys(fn ($t) => [$t->id => $t->name.' ('.qty($t->rate).'%)'])" />
        </div>
        <x-ui.switch label="Add automatically" model="fee.is_automatic" hint="When off, the cashier chooses whether to add it." />
        <x-ui.switch label="Active" model="fee.is_active" />
    </x-ui.modal>
</div>
