<?php

use App\Enums\{Allergen, Unit};
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Category, ComboSlot, ComboSlotOption, Ingredient, MenuItem, MenuItemRecipe, ModifierGroup, TaxRate};
use App\Services\{FoodCostService, TaxService};
use App\Support\UnitConverter;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Validation\Rule;
use Livewire\Attributes\{Locked, Title};
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Title('Menu item')] class extends Component
{
    use InteractsWithUi, WithFileUploads;

    #[Locked]
    public ?int $itemId = null;

    /** @var array<string, mixed> */
    public array $form = ['name' => '', 'type' => 'item', 'category_id' => '', 'sku' => '', 'description' => '', 'price_eat_in' => '', 'price_takeaway' => '',
        'tax_rate_id' => '', 'sort_order' => '0', 'groups' => [], 'is_active' => true, 'is_online' => true, 'is_on_tv' => true, 'is_on_kiosk' => true, 'price_online' => ''];

    /** @var list<array{ingredient_id: string, quantity: string, unit: string}> */
    public array $recipe = [];

    /** @var list<array{name: string, quantity: string, options: list<array{menu_item_id: string, upcharge: string, is_default: bool}>}> */
    public array $slots = [];

    public $image = null;

    public function mount(string $item): void
    {
        if ($item === 'new') {
            return;
        }
        $model = MenuItem::with(['recipes.ingredient', 'modifierGroups', 'comboSlots.options'])->findOrFail((int) $item);
        $this->itemId = $model->id;
        $this->form = [
            'name' => $model->name, 'type' => $model->type, 'category_id' => (string) $model->category_id, 'sku' => $model->sku ?? '',
            'description' => $model->description ?? '', 'price_eat_in' => $model->price_eat_in, 'price_takeaway' => $model->price_takeaway,
            'tax_rate_id' => (string) $model->tax_rate_id, 'sort_order' => (string) $model->sort_order,
            'groups' => $model->modifierGroups->sortBy('pivot.sort_order')->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
            'is_active' => $model->is_active, 'is_online' => $model->is_online, 'is_on_tv' => $model->is_on_tv, 'is_on_kiosk' => $model->is_on_kiosk, 'price_online' => $model->price_online ?? '',
        ];
        $this->recipe = $model->recipes->map(fn ($line) => ['ingredient_id' => (string) $line->ingredient_id, 'quantity' => qty($line->quantity_required), 'unit' => $line->ingredient->unit->value])->all();
        $this->slots = $model->comboSlots->sortBy('sort_order')->map(fn ($slot) => ['name' => $slot->name, 'quantity' => (string) $slot->quantity,
            'options' => $slot->options->sortBy('sort_order')->map(fn ($option) => ['menu_item_id' => (string) $option->menu_item_id, 'upcharge' => $option->upcharge, 'is_default' => $option->is_default])->values()->all(),
        ])->values()->all();
    }

    public function with(TenantContext $context, FoodCostService $costs): array
    {
        $shop = $context->shop();
        $ingredients = Ingredient::where('is_active', true)->orWhereIn('id', array_filter(array_column($this->recipe, 'ingredient_id')))->orderBy('name')->get()->keyBy('id');
        $choices = MenuItem::with('recipes.ingredient')->where('type', 'item')->orderBy('name')->get()->keyBy('id');
        $rates = TaxRate::availableTo($shop)->orderByDesc('rate')->get();
        $default = $rates->where('is_default', true)->sortBy(fn ($rate) => $rate->shop_id === null)->first();
        $rate = ($rates->firstWhere('id', (int) $this->form['tax_rate_id']) ?? $default)?->rate ?? '0';

        [$cost, $lineCosts, $allergens] = $this->form['type'] === 'combo' ? $this->comboFigures($choices) : $this->recipeFigures($ingredients);
        $margin = fn (string $price) => preg_match('/^\d+(\.\d{1,2})?$/', $price) ? $costs->margin($price, $rate, $shop->prices_include_vat, $cost) : null;

        return [
            'ingredients' => $ingredients,
            'choices' => $choices,
            'categories' => Category::orderBy('sort_order')->pluck('name', 'id'),
            'rates' => $rates->mapWithKeys(fn ($r) => [$r->id => $r->name.' ('.qty($r->rate).'%)']),
            'defaultRate' => $default ? $default->name.' ('.qty($default->rate).'%)' : 'none set',
            'groupOptions' => ModifierGroup::orderBy('sort_order')->pluck('name', 'id'),
            'units' => fn (?Ingredient $ingredient) => $ingredient
                ? collect(Unit::cases())->filter(fn ($unit) => UnitConverter::compatible($unit, $ingredient->unit))->mapWithKeys(fn ($unit) => [$unit->value => $unit->value]) : [],
            'cost' => $cost,
            'lineCosts' => $lineCosts,
            'allergens' => collect($allergens)->map(fn ($a) => Allergen::from($a)->label()),
            'margins' => ['Eat-In' => $margin((string) $this->form['price_eat_in']), 'Takeaway' => $margin((string) $this->form['price_takeaway'])],
            'includesVat' => $shop->prices_include_vat,
            'currentImage' => $this->itemId ? MenuItem::whereKey($this->itemId)->value('image_path') : null,
        ];
    }

    public function addIngredient(): void
    {
        $this->recipe[] = ['ingredient_id' => '', 'quantity' => '', 'unit' => ''];
    }

    public function removeIngredient(int $index): void
    {
        unset($this->recipe[$index]);
        $this->recipe = array_values($this->recipe);
    }

    public function updatedRecipe(mixed $value, string $key): void
    {
        [$index, $field] = explode('.', $key) + [1 => ''];
        if ($field === 'ingredient_id') {
            $this->recipe[$index]['unit'] = Ingredient::find((int) $value)?->unit->value ?? '';
        }
    }

    public function addSlot(): void
    {
        $this->slots[] = ['name' => '', 'quantity' => '1', 'options' => [['menu_item_id' => '', 'upcharge' => '0', 'is_default' => true]]];
    }

    public function removeSlot(int $index): void
    {
        unset($this->slots[$index]);
        $this->slots = array_values($this->slots);
    }

    public function addOption(int $slot): void
    {
        $this->slots[$slot]['options'][] = ['menu_item_id' => '', 'upcharge' => '0', 'is_default' => false];
    }

    public function removeOption(int $slot, int $option): void
    {
        unset($this->slots[$slot]['options'][$option]);
        $this->slots[$slot]['options'] = array_values($this->slots[$slot]['options']);
    }

    public function makeDefault(int $slot, int $option): void
    {
        foreach (array_keys($this->slots[$slot]['options']) as $i) {
            $this->slots[$slot]['options'][$i]['is_default'] = $i === $option;
        }
    }

    public function save(TenantContext $context): void
    {
        $shopId = $context->shopId();
        $tenantId = $context->tenantId();
        $isCombo = $this->form['type'] === 'combo';

        $this->validate([
            'form.name' => 'required|string|max:255',
            'form.type' => 'required|in:item,combo',
            'form.category_id' => ['required', Rule::exists('categories', 'id')->where('shop_id', $shopId)],
            'form.sku' => ['nullable', 'string', 'max:50', Rule::unique('menu_items', 'sku')->where('shop_id', $shopId)->ignore($this->itemId)],
            'form.description' => 'nullable|string|max:1000',
            'form.price_eat_in' => 'required|numeric|decimal:0,2|min:0|max:99999',
            'form.price_takeaway' => 'required|numeric|decimal:0,2|min:0|max:99999',
            'form.price_online' => 'nullable|numeric|decimal:0,2|min:0|max:99999',
            'form.is_online' => 'boolean',
            'form.is_on_tv' => 'boolean',
            'form.is_on_kiosk' => 'boolean',
            'form.tax_rate_id' => ['nullable', Rule::exists('tax_rates', 'id')->where('tenant_id', $tenantId)->where(fn ($q) => $q->whereNull('shop_id')->orWhere('shop_id', $shopId))],
            'form.sort_order' => 'required|integer|min:0|max:9999',
            'form.groups' => 'array',
            'form.groups.*' => [Rule::exists('modifier_groups', 'id')->where('shop_id', $shopId)],
            'form.is_active' => 'boolean',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ] + ($isCombo ? [
            'slots' => 'required|array|min:1',
            'slots.*.name' => 'required|string|max:100',
            'slots.*.quantity' => 'required|integer|min:1|max:20',
            'slots.*.options' => 'required|array|min:1',
            'slots.*.options.*.menu_item_id' => ['required', Rule::exists('menu_items', 'id')->where('shop_id', $shopId)->where('type', 'item')->whereNull('deleted_at')],
            'slots.*.options.*.upcharge' => 'required|numeric|decimal:0,2|min:0|max:9999',
        ] : [
            'recipe' => 'array',
            'recipe.*.ingredient_id' => ['required', 'distinct', Rule::exists('ingredients', 'id')->where('tenant_id', $tenantId)],
            'recipe.*.quantity' => 'required|numeric|decimal:0,4|gt:0|max:9999999',
            'recipe.*.unit' => ['required', Rule::enum(Unit::class)],
        ]), [
            'slots.required' => 'A meal needs at least one choice.', 'slots.*.options.required' => 'Add at least one item.',
            'recipe.*.ingredient_id.distinct' => 'This ingredient is listed twice.',
        ], [
            'form.name' => 'name', 'form.category_id' => 'category', 'form.sku' => 'SKU', 'form.price_eat_in' => 'Eat-In price', 'form.price_takeaway' => 'Takeaway price', 'form.price_online' => 'online price',
            'recipe.*.ingredient_id' => 'ingredient', 'recipe.*.quantity' => 'quantity', 'slots.*.name' => 'name', 'slots.*.quantity' => 'quantity',
            'slots.*.options.*.menu_item_id' => 'item', 'slots.*.options.*.upcharge' => 'extra charge',
        ]);

        if ($isCombo && $this->itemId && ComboSlotOption::where('menu_item_id', $this->itemId)->exists()) {
            $this->addError('form.type', 'This item is a choice in a meal, so it cannot become a meal itself.');

            return;
        }

        $lines = [];
        foreach ($isCombo ? [] : $this->recipe as $i => $line) {
            try {
                $unit = Ingredient::findOrFail((int) $line['ingredient_id'])->unit;
                $lines[(int) $line['ingredient_id']] = UnitConverter::convert($line['quantity'], Unit::from($line['unit']), $unit);
            } catch (InvalidArgumentException $e) {
                $this->addError("recipe.{$i}.quantity", $e->getMessage());

                return;
            }
        }
        foreach ($isCombo ? $this->slots : [] as $i => $slot) {
            if (count(array_unique(array_column($slot['options'], 'menu_item_id'))) < count($slot['options'])) {
                $this->addError("slots.{$i}.options", 'The same item is listed twice.');

                return;
            }
        }

        DB::transaction(function () use ($isCombo, $lines, $tenantId, $shopId) {
            $item = $this->itemId ? MenuItem::lockForUpdate()->findOrFail($this->itemId) : new MenuItem;
            $data = array_map(fn ($value) => $value === '' ? null : $value, collect($this->form)->except('groups')->all());
            if ($this->image) {
                $data['image_path'] = $this->image->store("menu/{$tenantId}", 'public');
            }
            $item->fill($data)->save();
            $this->itemId = $item->id;

            $item->modifierGroups()->sync(collect($isCombo ? [] : $this->form['groups'])->values()
                ->mapWithKeys(fn ($id, $i) => [(int) $id => ['tenant_id' => $tenantId, 'shop_id' => $shopId, 'sort_order' => $i]])->all());

            $item->recipes()->delete();
            foreach ($lines as $ingredientId => $quantity) {
                MenuItemRecipe::create(['menu_item_id' => $item->id, 'ingredient_id' => $ingredientId, 'quantity_required' => $quantity]);
            }

            $item->comboSlots()->delete();
            foreach ($isCombo ? $this->slots : [] as $i => $slot) {
                $row = ComboSlot::create(['menu_item_id' => $item->id, 'name' => $slot['name'], 'quantity' => $slot['quantity'], 'sort_order' => $i]);
                $hasDefault = in_array(true, array_column($slot['options'], 'is_default'), true);
                foreach ($slot['options'] as $j => $option) {
                    ComboSlotOption::create(['combo_slot_id' => $row->id, 'menu_item_id' => $option['menu_item_id'], 'upcharge' => $option['upcharge'],
                        'is_default' => $hasDefault ? $option['is_default'] : $j === 0, 'sort_order' => $j]);
                }
            }
        });

        session()->flash('toast', 'Menu item saved.');
        $this->redirectRoute('shop.menu', navigate: true);
    }

    public function removeImage(): void
    {
        $item = MenuItem::findOrFail($this->itemId);
        $path = $item->image_path;
        $item->update(['image_path' => null]);

        // A copied menu shares its pictures, so only delete one that nothing else uses.
        $inUse = app(TenantContext::class)->runAs(app(TenantContext::class)->tenant(), fn () => MenuItem::withTrashed()->where('image_path', $path)->exists());
        if ($path && ! $inUse) {
            Storage::disk('public')->delete($path);
        }
        $this->toast('Picture removed.');
    }

    /** @return array{string, array<int, ?string>, list<string>} */
    private function recipeFigures(Collection $ingredients): array
    {
        $total = '0';
        $lines = $allergens = [];
        foreach ($this->recipe as $i => $line) {
            $ingredient = $ingredients->get((int) $line['ingredient_id']);
            $lines[$i] = null;
            if (! $ingredient || ! preg_match('/^\d+(\.\d+)?$/', (string) $line['quantity']) || ! Unit::tryFrom((string) $line['unit'])) {
                continue;
            }
            try {
                $lines[$i] = bcmul(UnitConverter::convert($line['quantity'], Unit::from($line['unit']), $ingredient->unit), $ingredient->cost_per_unit, 10);
            } catch (InvalidArgumentException) {
                continue;
            }
            $total = bcadd($total, $lines[$i], 10);
            array_push($allergens, ...($ingredient->allergens ?? []));
        }

        return [$total, $lines, array_values(array_unique($allergens))];
    }

    /** @return array{string, array<int, ?string>, list<string>} */
    private function comboFigures(Collection $choices): array
    {
        $total = '0';
        $allergens = [];
        foreach ($this->slots as $slot) {
            $options = collect($slot['options']);
            $default = $choices->get((int) (($options->firstWhere('is_default', true) ?? $options->first())['menu_item_id'] ?? 0));
            if ($default) {
                $total = bcadd($total, bcmul($default->foodCost(), (string) max(1, (int) $slot['quantity']), 10), 10);
            }
            foreach ($options as $option) {
                array_push($allergens, ...($choices->get((int) $option['menu_item_id'])?->allergens() ?? []));
            }
        }

        return [$total, [], array_values(array_unique($allergens))];
    }
}; ?>

<div>
    <x-ui.header :title="$itemId ? ($form['name'] ?: 'Menu item') : 'New menu item'" parent="Menu">
        <a href="{{ route('shop.menu') }}" wire:navigate class="btn btn-light">Back</a>
        <button type="button" class="btn btn-primary" wire:click="save" wire:loading.attr="disabled" wire:target="save,image">Save</button>
    </x-ui.header>

    <div class="row">
        <div class="col-xl-8">
            <div class="card">
                <div class="card-body row">
                    <x-ui.input col="col-md-8 mb-4" label="Name" model="form.name" required />
                    <x-ui.select col="col-md-4 mb-4" label="Type" model="form.type" :options="['item' => 'Single item', 'combo' => 'Meal with choices']" live />
                    <x-ui.select col="col-md-4 mb-4" label="Category" model="form.category_id" :options="$categories" placeholder="Choose..." required />
                    <x-ui.input col="col-md-4 mb-4" label="Eat-In price" model="form.price_eat_in" prefix="£" inputmode="decimal" live required />
                    <x-ui.input col="col-md-4 mb-4" label="Takeaway price" model="form.price_takeaway" prefix="£" inputmode="decimal" live required />
                    @if ($form['type'] === 'item')
                        <x-ui.select col="col-md-6 mb-4" label="VAT rate" model="form.tax_rate_id" :options="$rates" :placeholder="'Shop default: '.$defaultRate" live :hint="$includesVat ? 'Prices include VAT.' : 'VAT is added on top of prices.'" />
                    @else
                        <div class="col-md-6 mb-4"><span class="form-label d-block">VAT rate</span><span class="text-muted">Each chosen item uses its own rate. The meal price is split between them.</span></div>
                    @endif
                    <x-ui.input col="col-md-4 mb-4" label="SKU" model="form.sku" />
                    <x-ui.input col="col-md-2 mb-4" label="Order" model="form.sort_order" inputmode="numeric" />
                    <x-ui.textarea col="col-12 mb-4" label="Description" model="form.description" />
                    @if ($form['type'] === 'item')
                        <x-ui.choices col="col-12 mb-4" label="Modifier groups" model="form.groups" :options="$groupOptions" multiple hint="Shown on the till in this order." />
                    @endif
                </div>
            </div>

            @if ($form['type'] === 'item')
                <x-ui.table title="Recipe for one" :rows="$recipe" empty="No ingredients yet. Selling this item will not change stock.">
                    <x-slot:filters><button type="button" class="btn btn-sm btn-light-primary" wire:click="addIngredient"><i class="ri-add-line me-1"></i>Add ingredient</button></x-slot:filters>
                    <x-slot:head><th>Ingredient</th><th>Quantity</th><th>Unit</th><th class="text-end">Cost</th><th></th></x-slot:head>
                    @foreach ($recipe as $i => $line)
                        <tr wire:key="r{{ $i }}">
                            <td><x-ui.select col="" model="recipe.{{ $i }}.ingredient_id" placeholder="Choose..." :options="$ingredients->pluck('name', 'id')" live aria-label="Ingredient" /></td>
                            <td style="width: 140px"><x-ui.input col="" model="recipe.{{ $i }}.quantity" live inputmode="decimal" aria-label="Quantity" /></td>
                            <td style="width: 100px"><x-ui.select col="" model="recipe.{{ $i }}.unit" :options="$units($ingredients->get((int) $line['ingredient_id']))" live aria-label="Unit" /></td>
                            <td class="text-end">{{ $lineCosts[$i] !== null ? '£'.\App\Support\Decimal::round($lineCosts[$i], 3) : '-' }}</td>
                            <td class="text-end"><x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove" wire:click="removeIngredient({{ $i }})" /></td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @else
                <div class="hstack justify-content-between mb-3">
                    <h5 class="mb-0">Choices</h5>
                    <button type="button" class="btn btn-sm btn-light-primary" wire:click="addSlot"><i class="ri-add-line me-1"></i>Add choice</button>
                </div>
                @error('slots') <div class="alert alert-danger">{{ $message }}</div> @enderror
                @foreach ($slots as $i => $slot)
                    <div class="card" wire:key="slot{{ $i }}">
                        <div class="card-body">
                            <div class="row align-items-start">
                                <x-ui.input col="col-7 mb-3" label="Name" model="slots.{{ $i }}.name" placeholder="Pick a drink" required />
                                <x-ui.input col="col-3 mb-3" label="Quantity" model="slots.{{ $i }}.quantity" live inputmode="numeric" />
                                <div class="col-2 text-end"><x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove choice" wire:click="removeSlot({{ $i }})" /></div>
                            </div>
                            @foreach ($slot['options'] as $j => $option)
                                <div class="row g-2 align-items-start" wire:key="slot{{ $i }}-{{ $j }}">
                                    <x-ui.select col="col-6 mb-2" model="slots.{{ $i }}.options.{{ $j }}.menu_item_id" placeholder="Choose an item..." :options="$choices->pluck('name', 'id')" live aria-label="Item" />
                                    <x-ui.input col="col-3 mb-2" model="slots.{{ $i }}.options.{{ $j }}.upcharge" prefix="+£" inputmode="decimal" aria-label="Extra charge" />
                                    <div class="col-3 text-end">
                                        <button type="button" class="btn btn-sm {{ $option['is_default'] ? 'btn-primary' : 'btn-light-primary' }}" wire:click="makeDefault({{ $i }}, {{ $j }})">Default</button>
                                        <x-ui.action icon="ri-close-line" color="danger" label="Remove" wire:click="removeOption({{ $i }}, {{ $j }})" />
                                    </div>
                                </div>
                            @endforeach
                            @error("slots.{$i}.options") <div class="text-danger fs-12">{{ $message }}</div> @enderror
                            <button type="button" class="btn btn-sm btn-text-primary mt-2" wire:click="addOption({{ $i }})">Add an item</button>
                        </div>
                    </div>
                @endforeach
            @endif
        </div>

        <div class="col-xl-4">
            <div class="card">
                <div class="card-header"><h5 class="card-title mb-0">Cost and margin</h5></div>
                <div class="card-body">
                    <div class="hstack justify-content-between mb-4"><span class="text-muted">Food cost</span><span class="fs-5 fw-semibold">{{ money($cost) }}</span></div>
                    @foreach ($margins as $label => $margin)
                        <div class="border-top pt-3 mb-3">
                            <div class="fw-medium mb-1">{{ $label }}</div>
                            @if ($margin)
                                <div class="hstack justify-content-between"><span class="text-muted">Price ex VAT</span><span>{{ money($margin['net']) }}</span></div>
                                <div class="hstack justify-content-between"><span class="text-muted">Gross profit</span><span class="{{ str_starts_with($margin['profit'], '-') ? 'text-danger' : '' }}">{{ money($margin['profit']) }}</span></div>
                                <div class="hstack justify-content-between"><span class="text-muted">Gross margin</span><span class="fw-semibold">{{ $margin['percent'] === null ? '-' : $margin['percent'].'%' }}</span></div>
                            @else
                                <span class="text-muted">Enter a price.</span>
                            @endif
                        </div>
                    @endforeach
                    <div class="border-top pt-3"><div class="fw-medium mb-2">Allergens</div>
                        @forelse ($allergens as $allergen) <x-ui.badge color="warning">{{ $allergen }}</x-ui.badge> @empty <span class="text-muted">None in the recipe.</span> @endforelse
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-body">
                    <x-ui.field label="Picture" model="image" hint="JPG, PNG or WebP, up to 2 MB.">
                        <input type="file" id="f-image" class="form-control" wire:model="image" accept="image/jpeg,image/png,image/webp">
                    </x-ui.field>
                    @if ($image && $image->isPreviewable())
                        <img src="{{ $image->temporaryUrl() }}" alt="" class="img-fluid rounded-2 mb-4">
                    @elseif ($currentImage)
                        <img src="{{ Storage::disk('public')->url($currentImage) }}" alt="" class="img-fluid rounded-2 mb-2">
                        <button type="button" class="btn btn-sm btn-light-danger mb-4" wire:click="removeImage">Remove picture</button>
                    @endif
                    <x-ui.switch label="On sale" model="form.is_active" />
                    <x-ui.switch label="Show on the TVs in the shop" model="form.is_on_tv" />
                    <x-ui.switch label="Sell at the kiosks" model="form.is_on_kiosk" hint="Turn off what staff must sell in person, such as alcohol. It can still be a choice in a meal." />
                </div>
            </div>
            <div class="card">
                <div class="card-header"><h5 class="card-title mb-0">Online ordering</h5></div>
                <div class="card-body">
                    <x-ui.switch label="Show online" model="form.is_online" hint="A hidden item can still be a choice in a meal." />
                    <x-ui.input label="Online price" model="form.price_online" prefix="£" inputmode="decimal" :placeholder="$form['price_takeaway']" :hint="'Leave empty to use the takeaway price.'.($includesVat ? '' : ' Customers online always see prices with VAT added.')" />
                </div>
            </div>
        </div>
    </div>
</div>
