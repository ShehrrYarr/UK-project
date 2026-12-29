<?php

use App\Exceptions\PosException;
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Device, MenuItem, TvPoster, TvScreen};
use App\Services\TvMenu;
use App\Support\TvPairing;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\{Auth, RateLimiter, Storage};
use Illuminate\Validation\Rule;
use Livewire\Attributes\{Locked, Title, Url};
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Title('TV menus')] class extends Component
{
    use InteractsWithUi, WithFileUploads;

    /** Filled in when the manager scanned the QR code on a TV. */
    #[Url(except: '')]
    public string $code = '';

    #[Locked]
    public ?int $editing = null;

    #[Locked]
    public ?int $connecting = null;

    /** @var array{name: string, turn: string, seconds: string, playlist: list<string>} */
    public array $form = ['name' => '', 'turn' => '0', 'seconds' => '12', 'playlist' => []];

    /** @var array{name: string, seconds: string} */
    public array $poster = ['name' => '', 'seconds' => '10'];

    public $picture = null;

    public string $search = '';

    public function mount(): void
    {
        $this->code = mb_substr(TvPairing::clean($this->code), 0, 10);
    }

    public function with(TenantContext $context, TvMenu $menus): array
    {
        $screens = TvScreen::with('tvs')->orderBy('id')->get();
        $choices = $menus->choices($context->shop());
        $term = trim($this->search);

        return [
            'screens' => $screens,
            'choices' => $choices,
            // Lists and posters are extras, but a category on no TV is easily forgotten.
            'missing' => $screens->isEmpty() ? [] : array_diff_key(array_filter($choices, fn (string $key) => str_starts_with($key, 'category:'), ARRAY_FILTER_USE_KEY), array_flip($screens->flatMap->playlist->all())),
            'posters' => TvPoster::orderBy('name')->get(),
            'hidden' => MenuItem::with('category')->where('is_on_tv', false)->orderBy('name')->get(),
            'found' => $term === '' ? null : MenuItem::with('category')->where('is_on_tv', true)->where('name', 'like', '%'.addcslashes($term, '%_\\').'%')->orderBy('name')->limit(8)->get(),
        ];
    }

    public function edit(?int $id = null): void
    {
        if ($id === null && TvScreen::count() >= TvScreen::MAX) {
            $this->toast('A shop can have up to '.TvScreen::MAX.' TVs.', 'error');

            return;
        }
        $this->editing = $id;
        $this->reset('form');
        if ($id) {
            $screen = TvScreen::findOrFail($id);
            $this->form = ['name' => $screen->name, 'turn' => (string) $screen->turn, 'seconds' => (string) $screen->seconds, 'playlist' => $screen->playlist];
        } else {
            $this->form['name'] = 'TV '.(TvScreen::count() + 1);
        }
        $this->openModal('screen');
    }

    public function add(string $entry): void
    {
        if ($entry !== '' && ! in_array($entry, $this->form['playlist'], true)) {
            $this->form['playlist'][] = $entry;
        }
    }

    public function drop(int $index): void
    {
        unset($this->form['playlist'][$index]);
        $this->form['playlist'] = array_values($this->form['playlist']);
    }

    public function move(int $index, int $by): void
    {
        $list = $this->form['playlist'];
        $to = $index + ($by > 0 ? 1 : -1);
        if (isset($list[$index], $list[$to])) {
            [$list[$index], $list[$to]] = [$list[$to], $list[$index]];
            $this->form['playlist'] = $list;
        }
    }

    public function save(TenantContext $context, TvMenu $menus): void
    {
        // What was deleted meanwhile, here or on another computer, goes without a message.
        $this->form['playlist'] = array_values(array_unique(array_intersect($this->form['playlist'], array_keys($menus->choices($context->shop())))));
        $data = $this->validate([
            'form.name' => 'required|string|max:60',
            'form.turn' => ['required', Rule::in(array_keys(TvScreen::TURNS))],
            'form.seconds' => 'required|integer|between:5,120',
            'form.playlist' => 'required|array|min:1',
        ], ['form.playlist.required' => 'Choose at least one category, list or poster.'], ['form.name' => 'name', 'form.seconds' => 'time per page'])['form'];

        $screen = $this->editing ? TvScreen::findOrFail($this->editing) : new TvScreen;
        $screen->fill($data)->save();
        $this->closeModal('screen');
        $this->toast('Saved. Connected TVs change within half a minute.');
        if (! $this->editing) {
            $this->askCode($screen->id);
        }
    }

    public function delete(int $id): void
    {
        $screen = TvScreen::findOrFail($id);
        $screen->disconnect();
        $screen->delete();
        $this->toast('TV deleted.');
    }

    public function askCode(int $id): void
    {
        $this->connecting = TvScreen::findOrFail($id)->id;
        $this->openModal('connect');
    }

    public function connect(): void
    {
        $this->validate(['code' => 'required|string|max:20']);
        $key = 'tv-connect:'.Auth::guard('web')->id();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            $this->addError('code', 'Too many tries. Wait a minute.');

            return;
        }
        RateLimiter::hit($key);
        try {
            TvPairing::connect($this->code, TvScreen::findOrFail($this->connecting), Auth::guard('web')->user());
        } catch (PosException $e) {
            $this->addError('code', $e->getMessage());

            return;
        }
        $this->reset('code');
        $this->closeModal('connect');
        $this->toast('Connected. The menu appears on the TV in a few seconds.');
    }

    public function disconnect(int $id): void
    {
        $device = Device::signedIn()->where('app', Device::TV)->whereIn('tv_screen_id', TvScreen::select('id'))->findOrFail($id);
        $device->update(['revoked_at' => now()]);
        $this->toast('The TV is disconnected and shows a new code.');
    }

    public function savePoster(TenantContext $context): void
    {
        if (TvPoster::count() >= TvPoster::MAX) {
            $this->addError('picture', 'A shop can have up to '.TvPoster::MAX.' posters. Delete one first.');

            return;
        }
        $this->validate([
            'poster.name' => 'required|string|max:60',
            'poster.seconds' => 'required|integer|between:3,120',
            'picture' => 'required|image|mimes:jpg,jpeg,png,webp|max:2048',
        ], [], ['poster.name' => 'name', 'poster.seconds' => 'time']);
        TvPoster::create($this->poster + ['image_path' => $this->picture->store("tv/{$context->tenantId()}", 'public')]);
        $this->reset('poster', 'picture');
        $this->toast('Poster added. Put it on a TV with "Edit".');
    }

    public function deletePoster(int $id): void
    {
        $poster = TvPoster::findOrFail($id);
        $poster->delete();
        Storage::disk('public')->delete($poster->image_path);
        $this->toast('Poster deleted.');
    }

    public function showOnTv(int $id, bool $show): void
    {
        MenuItem::findOrFail($id)->update(['is_on_tv' => $show]);
        $this->search = '';
    }
}; ?>

<div>
    <x-ui.header title="TV menus" parent="Menu">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New TV</button>
    </x-ui.header>

    @if ($code !== '')
        <div class="alert alert-primary hstack flex-wrap gap-3 justify-content-between">
            <span>A TV with the code <strong>{{ $code }}</strong> is waiting. {{ $screens->isEmpty() ? 'Make a TV here first and choose what it shows.' : 'What should it show?' }}</span>
            <span class="hstack flex-wrap gap-2">
                @foreach ($screens as $screen) <button type="button" class="btn btn-sm btn-primary" wire:key="code-{{ $screen->id }}" wire:click="askCode({{ $screen->id }})">{{ $screen->name }}</button> @endforeach
                <button type="button" class="btn btn-sm btn-light-primary" wire:click="edit">New TV</button>
            </span>
        </div>
    @endif
    @if ($missing)
        <div class="alert alert-warning">Not on any TV: {{ implode(', ', $missing) }}.</div>
    @endif

    <div class="row">
        @forelse ($screens as $screen)
            <div class="col-md-6 col-xxl-4" wire:key="tv-{{ $screen->id }}">
                <div class="card">
                    <div class="card-header hstack justify-content-between gap-3">
                        <h5 class="card-title mb-0 text-truncate">{{ $screen->name }}</h5>
                        <span class="hstack gap-1 flex-shrink-0">
                            <x-ui.action icon="ri-fullscreen-line" label="Open the preview in a new tab" x-on:click="window.open('{{ route('shop.tv.preview', ['shop' => $screen->shop_id, 'screen' => $screen->id]) }}')" />
                            <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $screen->id }})" />
                            <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Delete this TV? A connected TV stops showing the menu at once.', () => $wire.delete({{ $screen->id }}))" />
                        </span>
                    </div>
                    <div class="ratio ratio-16x9 bg-dark">
                        <iframe src="{{ route('shop.tv.preview', ['shop' => $screen->shop_id, 'screen' => $screen->id, 'v' => $screen->updated_at->timestamp]) }}" title="Preview of {{ $screen->name }}" loading="lazy" tabindex="-1" class="border-0 pe-none" @if ($screen->isUpright()) style="width: 31.64%; left: 34.18%" @endif></iframe>
                    </div>
                    <div class="card-body">
                        <p class="text-muted mb-3">{{ collect($screen->playlist)->map(fn ($entry) => $choices[$entry] ?? null)->filter()->join(', ') ?: 'Nothing to show' }}</p>
                        @foreach ($screen->tvs as $tv)
                            <div class="hstack justify-content-between gap-3 mb-2" wire:key="device-{{ $tv->id }}">
                                <span><i class="ri-tv-2-line me-2 text-success"></i>{{ $tv->name }}<span class="d-block text-muted fs-12">{{ $tv->last_seen_at ? 'Last seen '.local_time($tv->last_seen_at) : 'Not seen yet' }}</span></span>
                                <x-ui.action icon="ri-link-unlink" color="warning" label="Disconnect" x-on:click="$confirm('This TV stops showing the menu and shows a code to connect it again.', () => $wire.disconnect({{ $tv->id }}), { button: 'Disconnect' })" />
                            </div>
                        @endforeach
                        <button type="button" class="btn btn-sm {{ $screen->tvs->isEmpty() ? 'btn-primary' : 'btn-light-primary' }}" wire:click="askCode({{ $screen->id }})">{{ $screen->tvs->isEmpty() ? 'Connect a TV' : 'Connect another TV' }}</button>
                    </div>
                </div>
            </div>
        @empty
            <div class="col-12"><div class="card card-body text-center py-10">
                <h5>Show your menu on a TV</h5>
                <p class="text-muted mb-4">Choose what the TV shows. Then open Fryline TV Menu on the TV, or {{ url('tv') }} in its browser, and enter the code you see there.</p>
                <div><button type="button" class="btn btn-primary" wire:click="edit">New TV</button></div>
            </div></div>
        @endforelse
    </div>

    <div class="row">
        <div class="col-xl-6">
            <div class="card">
                <div class="card-header"><h5 class="card-title mb-0">Posters</h5></div>
                <div class="card-body">
                    <p class="text-muted">Your own pictures between the menu pages. The best size is 1920 x 1080, or 1080 x 1920 for a TV that stands upright. Check that prices and offers on a picture are right, because Fryline cannot change them.</p>
                    <form class="row align-items-start" wire:submit="savePoster">
                        <x-ui.input col="col-sm-8 mb-3" label="Name" model="poster.name" placeholder="Summer burger" required />
                        <x-ui.input col="col-sm-4 mb-3" label="Shown for" model="poster.seconds" suffix="seconds" inputmode="numeric" required />
                        <x-ui.field col="col-sm-8 mb-3" label="Picture" model="picture" hint="JPG, PNG or WebP, up to 2 MB.">
                            <input type="file" id="f-picture" class="form-control" wire:model="picture" accept="image/jpeg,image/png,image/webp">
                        </x-ui.field>
                        <div class="col-sm-4 mb-3"><label class="form-label d-none d-sm-block">&nbsp;</label><button type="submit" class="btn btn-light-primary w-100" wire:loading.attr="disabled" wire:target="savePoster,picture">Add poster</button></div>
                    </form>
                    @foreach ($posters as $poster)
                        <div class="hstack gap-3 border-top py-3" wire:key="poster-{{ $poster->id }}">
                            <img src="{{ asset('storage/'.$poster->image_path) }}" alt="" width="80" height="45" loading="lazy" class="rounded-1 object-fit-contain bg-light">
                            <span class="flex-grow-1"><span class="fw-medium">{{ $poster->name }}</span><span class="d-block text-muted fs-12">{{ $poster->seconds }} seconds</span></span>
                            <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Delete this poster? It also disappears from the TVs.', () => $wire.deletePoster({{ $poster->id }}))" />
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="card">
                <div class="card-header"><h5 class="card-title mb-0">Dishes hidden from the TVs</h5></div>
                <div class="card-body">
                    <p class="text-muted">These stay on sale at the till and online.</p>
                    <input type="search" class="form-control mb-3" placeholder="Search for a dish to hide" aria-label="Search for a dish to hide" wire:model.live.debounce.250ms="search">
                    @if ($found)
                        <div class="list-group mb-3">
                            @forelse ($found as $item)
                                <button type="button" class="list-group-item list-group-item-action hstack gap-3" wire:key="found-{{ $item->id }}" wire:click="showOnTv({{ $item->id }}, false)">
                                    <x-menu.thumb :$item /><span class="flex-grow-1"><span class="fw-medium">{{ $item->name }}</span><span class="d-block text-muted">{{ $item->category->name }}</span></span><i class="ri-eye-off-line fs-5"></i>
                                </button>
                            @empty
                                <div class="list-group-item text-muted">No dish on the TVs has that name.</div>
                            @endforelse
                        </div>
                    @endif
                    @forelse ($hidden as $item)
                        <div class="hstack gap-3 border-top py-3" wire:key="hidden-{{ $item->id }}">
                            <x-menu.thumb :$item />
                            <span class="flex-grow-1"><span class="fw-medium">{{ $item->name }}</span><span class="d-block text-muted">{{ $item->category->name }}</span></span>
                            <button type="button" class="btn btn-sm btn-light-primary" wire:click="showOnTv({{ $item->id }}, true)">Show again</button>
                        </div>
                    @empty
                        <p class="text-muted mb-0">None. Every dish on sale can appear.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
    <p class="text-muted fs-12">Prices are the till's, with VAT. "Sold out" appears by itself in shops that block sales when ingredients run out. Fryline does not show calories yet: in England, businesses with 250 or more employees, counting franchise shops together, must show them on menu screens.</p>

    <x-ui.modal id="screen" :title="$editing ? 'Edit TV' : 'New TV'" submit="save">
        <x-ui.input label="Name" model="form.name" placeholder="Left of the counter" required />
        <div class="row">
            <x-ui.select col="col-sm-7 mb-4" label="How it hangs" model="form.turn" :options="\App\Models\TvScreen::TURNS" hint="If the picture is upside down, choose the other upright one." />
            <x-ui.input col="col-sm-5 mb-4" label="Time per page" model="form.seconds" suffix="seconds" inputmode="numeric" required />
        </div>
        <label class="form-label" for="tv-add">What it shows, in this order</label>
        <ul class="list-group mb-3">
            @forelse ($form['playlist'] as $i => $entry)
                <li class="list-group-item hstack gap-2" wire:key="entry-{{ $entry }}">
                    <span class="flex-grow-1">{{ $choices[$entry] ?? 'Not available any more' }}</span>
                    <x-ui.action icon="ri-arrow-up-line" label="Move up" wire:click="move({{ $i }}, -1)" :disabled="$loop->first" />
                    <x-ui.action icon="ri-arrow-down-line" label="Move down" wire:click="move({{ $i }}, 1)" :disabled="$loop->last" />
                    <x-ui.action icon="ri-close-line" color="danger" label="Remove" wire:click="drop({{ $i }})" />
                </li>
            @empty
                <li class="list-group-item text-muted">Nothing yet. Add something below.</li>
            @endforelse
        </ul>
        @error('form.playlist') <div class="text-danger mb-2">{{ $message }}</div> @enderror
        <div class="d-flex flex-wrap gap-2" id="tv-add">
            @foreach (array_diff_key($choices, array_flip($form['playlist'])) as $entry => $name)
                <button type="button" class="btn btn-sm btn-light-primary" wire:key="add-{{ $entry }}" wire:click="add('{{ $entry }}')"><i class="ri-add-line me-1"></i>{{ $name }}</button>
            @endforeach
        </div>
    </x-ui.modal>

    <x-ui.modal id="connect" title="Connect a TV" submit="connect" button="Connect">
        <p class="text-muted">Open Fryline TV Menu on the TV, or {{ url('tv') }} in its browser. It shows a code of 6 letters and digits.</p>
        <x-ui.input label="Code on the TV" model="code" class="form-control-lg text-uppercase" autocomplete="off" autocapitalize="characters" maxlength="10" required />
    </x-ui.modal>
</div>
