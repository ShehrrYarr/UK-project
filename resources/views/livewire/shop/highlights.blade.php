<?php

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\MenuItem;
use App\Support\ShopPulse;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Highlights')] class extends Component
{
    use InteractsWithUi;

    /** @var array<string, string> what is typed in each list's search box */
    public array $search = ['liked' => '', 'featured' => ''];

    public function mount(TenantContext $context): void
    {
        abort_unless($context->tenant()->hasOnlineOrdering(), 404);
    }

    public function with(): array
    {
        $lists = [];
        foreach (MenuItem::HIGHLIGHTS as $list => $name) {
            $term = trim($this->search[$list] ?? '');
            $lists[$list] = [
                'name' => $name,
                'items' => $this->items($list),
                'found' => $term === '' ? null : MenuItem::with('category')->whereNull("{$list}_rank")
                    ->where('name', 'like', '%'.addcslashes($term, '%_\\').'%')->orderBy('name')->limit(8)->get(),
            ];
        }

        return ['lists' => $lists];
    }

    public function add(string $list, int $id): void
    {
        $id = MenuItem::findOrFail($id)->id;
        $added = $this->change($list, fn (Collection $ids) => $ids->contains($id) || $ids->count() >= MenuItem::MAX_HIGHLIGHTS ? $ids : $ids->push($id));
        if (! $added->contains($id)) {
            $this->toast('This list is full. Remove a dish first.', 'error');

            return;
        }
        $this->search[$list] = '';
    }

    public function remove(string $list, int $id): void
    {
        $this->change($list, fn (Collection $ids) => $ids->reject(fn (int $other) => $other === $id));
    }

    public function move(string $list, int $id, int $by): void
    {
        $this->change($list, function (Collection $ids) use ($id, $by) {
            $from = $ids->search($id);
            $to = $from === false ? null : $from + ($by > 0 ? 1 : -1);
            if ($to === null || ! $ids->has($to)) {
                return $ids;
            }

            return $ids->replace([$from => $ids[$to], $to => $id]);
        });
    }

    /** @return Collection<int, MenuItem> in the order customers see */
    private function items(string $list, bool $lock = false): Collection
    {
        return MenuItem::with('category')->whereNotNull("{$list}_rank")->orderBy("{$list}_rank")->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
    }

    /**
     * @param  Closure(Collection<int, int>): Collection<int, int>  $edit  gets and returns the dish ids in order
     * @return Collection<int, int>
     */
    private function change(string $list, Closure $edit): Collection
    {
        abort_unless(isset(MenuItem::HIGHLIGHTS[$list]), 404);

        return DB::transaction(function () use ($list, $edit) {
            ShopPulse::menuChanged(app(TenantContext::class)->shopId());
            $before = $this->items($list, lock: true)->pluck('id');
            $after = $edit(collect($before))->values();
            MenuItem::whereKey($before->diff($after)->all())->update(["{$list}_rank" => null]);
            foreach ($after as $rank => $id) {
                MenuItem::whereKey($id)->update(["{$list}_rank" => $rank]);
            }

            return $after;
        });
    }
}; ?>

<div>
    <x-ui.header title="Highlights" parent="Menu" />
    <p class="text-muted">Customers see these lists first when they order online. A list without dishes is not shown.</p>
    <div class="row">
        @foreach ($lists as $list => ['name' => $name, 'items' => $items, 'found' => $found])
            @php($full = $items->count() >= \App\Models\MenuItem::MAX_HIGHLIGHTS)
            <div class="col-xl-6" wire:key="{{ $list }}">
                <div class="card">
                    <div class="card-header hstack justify-content-between">
                        <h5 class="card-title mb-0">{{ $name }}</h5>
                        <x-ui.badge :color="$full ? 'warning' : 'secondary'">{{ $items->count() }} of {{ \App\Models\MenuItem::MAX_HIGHLIGHTS }}</x-ui.badge>
                    </div>
                    <div class="card-body">
                        @if ($list === 'liked') <p class="text-muted">Customers read this name as a fact, so choose dishes they really do like.</p> @endif
                        @if ($full)
                            <p class="mb-3">This list is full. Remove a dish to add another one.</p>
                        @else
                            <input type="search" class="form-control mb-3" placeholder="Search for a dish to add" aria-label="Search for a dish to add to {{ $name }}" wire:model.live.debounce.250ms="search.{{ $list }}">
                            @if ($found)
                                <div class="list-group mb-3">
                                    @forelse ($found as $item)
                                        <button type="button" class="list-group-item list-group-item-action hstack gap-3" wire:key="{{ $list }}-f{{ $item->id }}" wire:click="add('{{ $list }}', {{ $item->id }})">
                                            <x-menu.thumb :$item /><span class="flex-grow-1"><span class="fw-medium">{{ $item->name }}</span><span class="d-block text-muted">{{ $item->category->name }}</span></span><i class="ri-add-line fs-5"></i>
                                        </button>
                                    @empty
                                        <div class="list-group-item text-muted">No other dish has that name.</div>
                                    @endforelse
                                </div>
                            @endif
                        @endif
                        <ul class="list-group list-group-flush">
                            @forelse ($items as $item)
                                <li class="list-group-item hstack gap-3 px-0" wire:key="{{ $list }}-{{ $item->id }}">
                                    <span class="text-muted">{{ $loop->iteration }}</span>
                                    <x-menu.thumb :$item />
                                    <span class="flex-grow-1"><span class="fw-medium">{{ $item->name }}</span><span class="d-block text-muted">{{ $item->category->name }}</span>
                                        @if (! $item->is_active || ! $item->is_online) <x-ui.badge color="warning">Customers do not see it: {{ $item->is_active ? 'hidden online' : 'not on sale' }}</x-ui.badge> @endif</span>
                                    <span class="hstack gap-1">
                                        <x-ui.action icon="ri-arrow-up-line" label="Move up" wire:click="move('{{ $list }}', {{ $item->id }}, -1)" :disabled="$loop->first" />
                                        <x-ui.action icon="ri-arrow-down-line" label="Move down" wire:click="move('{{ $list }}', {{ $item->id }}, 1)" :disabled="$loop->last" />
                                        <x-ui.action icon="ri-close-line" color="danger" label="Remove from the list" wire:click="remove('{{ $list }}', {{ $item->id }})" />
                                    </span>
                                </li>
                            @empty
                                <li class="list-group-item px-0 text-muted">No dishes yet, so customers do not see this list.</li>
                            @endforelse
                        </ul>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
</div>
