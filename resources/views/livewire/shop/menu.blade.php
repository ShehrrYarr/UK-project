<?php

use App\Exceptions\InvalidMenuOperation;
use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\{Category, ComboSlotOption, MenuItem, ModifierGroup, Shop};
use App\Services\{FoodCostService, MenuCopier, TaxService};
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Title('Menu')] class extends Component
{
    use InteractsWithUi, WithFileUploads, WithTable;

    #[Url(except: '')]
    public string $category = '';

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = ['name' => '', 'description' => '', 'sort_order' => '0', 'is_active' => true];

    public $image = null;

    /** Address of the category's saved picture, only to show it. */
    public ?string $currentImage = null;

    public string $copyFrom = '';

    public function filter(string $category): void
    {
        $this->category = $category;
        $this->resetPage();
    }

    public function with(TenantContext $context, FoodCostService $costs, TaxService $taxes): array
    {
        $shop = $context->shop();
        $items = MenuItem::with(['category', 'taxRate', 'recipes.ingredient', 'comboSlots.options.menuItem.recipes.ingredient'])
            ->when($this->category !== '', fn ($q) => $q->where('category_id', (int) $this->category))
            ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $this->searchTerm())->orWhere('sku', 'like', $this->searchTerm())))
            ->orderBy('category_id')->orderBy('sort_order')->orderBy('name')->paginate(20);

        $figures = [];
        foreach ($items as $item) {
            $cost = $costs->cost($item);
            $figures[$item->id] = ['cost' => $cost] + $costs->margin($item->price_takeaway, $taxes->rateFor($item, $shop)->rate, $shop->prices_include_vat, $cost);
        }

        return [
            'items' => $items,
            'figures' => $figures,
            'categories' => Category::withCount('menuItems')->orderBy('sort_order')->orderBy('name')->get(),
            'isEmpty' => ! MenuItem::exists() && ! ModifierGroup::exists(),
            'otherShops' => Auth::guard('web')->user()->accessibleShops()->where('id', '!=', $shop->id)->pluck('name', 'id'),
        ];
    }

    public function editCategory(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form', 'image', 'currentImage');
        if ($id) {
            $category = Category::findOrFail($id);
            $this->form = ['name' => $category->name, 'description' => (string) $category->description, 'sort_order' => (string) $category->sort_order, 'is_active' => $category->is_active];
            $this->currentImage = $category->image_path ? Storage::disk('public')->url($category->image_path) : null;
        }
        $this->openModal('category');
    }

    public function saveCategory(TenantContext $context): void
    {
        $this->validate([
            'form.name' => ['required', 'string', 'max:100', Rule::unique('categories', 'name')->where('shop_id', $context->shopId())->ignore($this->editing)],
            'form.description' => 'nullable|string|max:160',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'form.sort_order' => 'required|integer|min:0|max:9999',
            'form.is_active' => 'boolean',
        ], [], ['form.name' => 'name', 'form.description' => 'text', 'form.sort_order' => 'order', 'image' => 'picture']);

        $category = $this->editing ? Category::findOrFail($this->editing) : new Category;
        $category->fill(['description' => $this->form['description'] ?: null] + $this->form);
        if ($this->image) {
            $category->image_path = $this->image->store("menu/{$context->tenantId()}", 'public');
        }
        $category->save();
        $this->reset('image');
        $this->closeModal('category');
        $this->toast('Category saved.');
    }

    /** The file stays, because a copied menu shares its pictures. */
    public function removeCategoryImage(): void
    {
        Category::findOrFail($this->editing)->update(['image_path' => null]);
        $this->reset('currentImage');
    }

    public function deleteCategory(int $id): void
    {
        $category = Category::findOrFail($id);
        // Past orders keep their deleted items, and those still point at the category.
        if (MenuItem::withTrashed()->where('category_id', $id)->exists()) {
            $this->toast('This category has menu items. Move them or hide the category instead.', 'error');

            return;
        }
        $category->delete();
        $this->category = '';
        $this->toast('Category deleted.');
    }

    public function toggle(int $id): void
    {
        $item = MenuItem::findOrFail($id);
        $item->update(['is_active' => ! $item->is_active]);
    }

    public function delete(int $id): void
    {
        $item = MenuItem::findOrFail($id);
        if (ComboSlotOption::where('menu_item_id', $id)->whereHas('slot.combo')->exists()) {
            $this->toast('This item is part of a meal. Remove it from the meal first.', 'error');

            return;
        }
        // Frees the SKU for reuse; past receipts keep their own copy of the name and price.
        $item->update(['sku' => null]);
        $item->delete();
        $this->toast('Menu item deleted.');
    }

    public function copy(TenantContext $context, MenuCopier $copier): void
    {
        $this->validate(['copyFrom' => 'required|integer'], [], ['copyFrom' => 'shop']);
        $from = Shop::findOrFail((int) $this->copyFrom);
        abort_unless(Auth::guard('web')->user()->canAccessShop($from), 403);

        try {
            $count = $copier->copy($from, $context->shop());
            $this->closeModal('copy');
            $this->toast("{$count} menu items copied from {$from->name}.");
        } catch (InvalidMenuOperation $e) {
            $this->toast($e->getMessage(), 'error');
        }
    }
}; ?>

<div>
    <x-ui.header title="Menu items" parent="Menu">
        @if ($isEmpty && $otherShops->isNotEmpty())
            <button type="button" class="btn btn-light-primary" data-bs-toggle="modal" data-bs-target="#copy"><i class="ri-file-copy-line me-1"></i>Copy from another shop</button>
        @endif
        <button type="button" class="btn btn-light-primary" wire:click="editCategory">New category</button>
        <a href="{{ route('shop.menu-item', ['item' => 'new']) }}" wire:navigate class="btn btn-primary"><i class="ri-add-line me-1"></i>New item</a>
    </x-ui.header>

    <div class="d-flex flex-wrap gap-2 mb-4">
        <button type="button" class="btn btn-sm {{ $category === '' ? 'btn-primary' : 'btn-light-primary' }}" wire:click="filter('')">All</button>
        @foreach ($categories as $row)
            <div class="btn-group btn-group-sm" wire:key="c{{ $row->id }}">
                <button type="button" class="btn {{ $category === (string) $row->id ? 'btn-primary' : 'btn-light-primary' }}" wire:click="filter('{{ $row->id }}')">
                    {{ $row->name }} ({{ $row->menu_items_count }}){{ $row->is_active ? '' : ', hidden' }}
                </button>
                <button type="button" class="btn btn-light-primary" wire:click="editCategory({{ $row->id }})" aria-label="Edit {{ $row->name }}"><i class="ri-pencil-line"></i></button>
            </div>
        @endforeach
    </div>

    <x-ui.table title="Menu" :rows="$items" search="Search the menu">
        <x-slot:head><th>Item</th><th>Category</th><th class="text-end">Eat-In</th><th class="text-end">Takeaway</th><th class="text-end">Food cost</th><th class="text-end">Margin</th><th>Allergens</th><th>On sale</th><th></th></x-slot:head>
        @foreach ($items as $item)
            @php($figure = $figures[$item->id])
            <tr wire:key="{{ $item->id }}">
                <td>
                    <div class="hstack gap-3">
                        @if ($item->image_path)
                            <img src="{{ Storage::disk('public')->url($item->image_path) }}" alt="" class="rounded-2 object-fit-cover" width="40" height="40">
                        @else
                            <span class="avatar-item avatar avatar-title bg-primary-subtle text-primary rounded-2">{{ Str::upper(Str::substr($item->name, 0, 1)) }}</span>
                        @endif
                        <div><div class="fw-medium">{{ $item->name }}</div><div class="text-muted fs-12">{{ $item->isCombo() ? 'Meal' : ($item->sku ?? 'No SKU') }}</div></div>
                    </div>
                </td>
                <td>{{ $item->category->name }}</td>
                <td class="text-end">{{ money($item->price_eat_in) }}</td>
                <td class="text-end">{{ money($item->price_takeaway) }}</td>
                <td class="text-end">{{ money($figure['cost']) }}</td>
                <td class="text-end">
                    @if ($figure['percent'] !== null)
                        <x-ui.badge :color="$figure['percent'] >= 65 ? 'success' : ($figure['percent'] >= 50 ? 'warning' : 'danger')">{{ $figure['percent'] }}%</x-ui.badge>
                    @else - @endif
                </td>
                <td class="text-wrap fs-12">{{ collect($item->allergens())->map(fn ($a) => \App\Enums\Allergen::from($a)->label())->join(', ') ?: '-' }}</td>
                <td>
                    <div class="form-check form-switch mb-0"><input type="checkbox" class="form-check-input" role="switch" aria-label="On sale" @checked($item->is_active) wire:click="toggle({{ $item->id }})"></div>
                </td>
                <td class="text-end">
                    <x-ui.action icon="ri-pencil-line" label="Edit item and recipe" :href="route('shop.menu-item', ['item' => $item->id])" />
                    <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Delete this menu item? Past orders are kept.', () => $wire.delete({{ $item->id }}))" />
                </td>
            </tr>
        @endforeach
    </x-ui.table>
    <p class="text-muted fs-12">Food cost uses average purchase prices. Margin is based on the takeaway price, both excluding VAT. Meals use the default choices.</p>

    <x-ui.modal id="category" :title="$editing ? 'Edit category' : 'New category'" submit="saveCategory">
        <x-ui.input label="Name" model="form.name" required />
        <x-ui.input label="Order" model="form.sort_order" inputmode="numeric" hint="Lower numbers come first on the till." />
        <x-ui.switch label="Show on the till" model="form.is_active" />
        <x-ui.input label="Text in the app" model="form.description" maxlength="160" hint="One line under the name, for example: Meals with extra chicken and sides." />
        <x-ui.field label="Picture in the app" model="image" hint="Square, up to 2 MB. Without one, the app shows a photo from the category's first dish.">
            @if ($image && $image->isPreviewable()) <img src="{{ $image->temporaryUrl() }}" alt="" class="rounded-2 object-fit-cover mb-2 d-block" width="96" height="96">
            @elseif ($currentImage) <div class="hstack gap-3 mb-2"><img src="{{ $currentImage }}" alt="" class="rounded-2 object-fit-cover" width="96" height="96"><button type="button" class="btn btn-sm btn-text-danger" wire:click="removeCategoryImage">Remove</button></div> @endif
            <input type="file" id="f-image" class="form-control" wire:model="image" accept="image/jpeg,image/png,image/webp">
        </x-ui.field>
        @if ($editing)
            <button type="button" class="btn btn-sm btn-light-danger" data-bs-dismiss="modal" x-on:click="$confirm('Delete this category?', () => $wire.deleteCategory({{ $editing }}))">Delete category</button>
        @endif
    </x-ui.modal>

    <x-ui.modal id="copy" title="Copy a menu" submit="copy" button="Copy menu">
        <p class="text-muted">Copies all categories, items, recipes, modifiers and meals. Later changes in one shop do not affect the other.</p>
        <x-ui.select label="Copy from" model="copyFrom" :options="$otherShops" placeholder="Choose..." required />
    </x-ui.modal>
</div>
