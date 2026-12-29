<?php

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Integration, Storefront};
use App\Payments\{PaymentFailed, StripeGateway};
use App\Services\ShopFinder;
use App\Support\StoreTemplates;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Title('Settings')] class extends Component
{
    use InteractsWithUi, WithFileUploads;

    public const TABS = ['design' => 'Template', 'content' => 'Content', 'pages' => 'Privacy and terms', 'payments' => 'Card payments', 'connections' => 'Couriers and texts'];

    #[Url]
    public string $tab = 'design';

    public string $template = StoreTemplates::DEFAULT;

    /** @var array<string, mixed> */
    public array $content = [];

    public $logo = null;

    public $heroImage = null;

    public $secondImage = null;

    /** Shown on the home screen of the customer app. */
    public $bannerImage = null;

    /** @var array<int, mixed> by the offer's place in the list */
    public array $offerImages = [];

    /** Only what was typed just now. Saved keys never come back to the browser. @var array<string, string> */
    public array $stripe = ['public_key' => '', 'secret_key' => '', 'webhook_secret' => ''];

    /** Changes whenever the draft does, which reloads the preview. */
    public int $version = 0;

    public function mount(TenantContext $context): void
    {
        abort_unless($context->tenant()->hasOnlineOrdering(), 404);
        $storefront = Storefront::current();
        $this->tab = array_key_exists($this->tab, self::TABS) ? $this->tab : 'design'; // it comes from the address bar
        $this->template = $storefront->template;
        $this->content = array_replace_recursive(Storefront::blankContent(), $storefront->content);
    }

    public function with(ShopFinder $finder, TenantContext $context): array
    {
        return [
            'storefront' => Storefront::current(), 'templates' => StoreTemplates::ALL, 'defaults' => StoreTemplates::get($this->template),
            'onlineShops' => $finder->shops()->count(), 'address' => $context->tenant()->address(), 'logoUrl' => $context->tenant()->logoUrl(),
            'stripeAny' => Integration::where('provider', 'stripe')->first(), 'stripeWebhook' => $context->tenant()->address('stripe/webhook'),
            'sectionNames' => ['offers' => 'Offers', 'featured' => 'Most liked and Featured', 'about' => 'About us', 'reviews' => 'Reviews', 'shops' => 'List of shops'],
        ];
    }

    public function choose(string $key): void
    {
        $this->template = StoreTemplates::key($key);
        $this->saveDraft();
    }

    /** The logo belongs to the brand, not to a draft, so it changes everywhere at once. */
    public function updatedLogo(TenantContext $context): void
    {
        $this->validate(['logo' => 'image|mimes:jpg,jpeg,png,webp|max:2048']);
        $context->tenant()->update(['logo_path' => $this->logo->store('logos', 'public')]);
        $this->reset('logo');
        $this->version++;
        $this->toast('Logo changed.');
    }

    public function removeLogo(TenantContext $context): void
    {
        $context->tenant()->update(['logo_path' => null]);
        $this->version++;
    }

    public function updatedHeroImage(): void
    {
        $this->storeImage('hero');
    }

    public function updatedSecondImage(): void
    {
        $this->storeImage('second');
    }

    public function removeImage(string $which): void
    {
        abort_unless(in_array($which, ['hero', 'second'], true), 404);
        $this->content["{$which}_image"] = null;
        $this->saveDraft();
    }

    public function resetColour(string $which): void
    {
        abort_unless(in_array($which, ['brand', 'accent'], true), 404);
        $this->content["{$which}_color"] = '';
        $this->saveDraft();
    }

    public function addOffer(): void
    {
        if (count($this->content['offers']) < Storefront::MAX_OFFERS) {
            $this->content['offers'][] = ['title' => '', 'text' => '', 'code' => '', 'last_day' => '', 'image' => null];
        }
    }

    public function removeOffer(int $index): void
    {
        unset($this->content['offers'][$index]);
        $this->content['offers'] = array_values($this->content['offers']);
        $this->saveDraft();
    }

    /** Offer pictures and banners become part of the draft with "Save draft", like the text next to them. */
    public function updatedOfferImages($file, string $index): void
    {
        abort_unless(isset($this->content['offers'][$index]), 404);
        $this->content['offers'][$index]['image'] = $this->storePicture("offerImages.{$index}");
        $this->reset('offerImages');
    }

    public function removeOfferImage(int $index): void
    {
        abort_unless(isset($this->content['offers'][$index]), 404);
        $this->content['offers'][$index]['image'] = null;
    }

    public function updatedBannerImage(): void
    {
        if (count($this->content['banners']) < Storefront::MAX_BANNERS) {
            $this->content['banners'][] = ['title' => '', 'image' => $this->storePicture('bannerImage')];
        }
        $this->reset('bannerImage');
    }

    public function removeBanner(int $index): void
    {
        unset($this->content['banners'][$index]);
        $this->content['banners'] = array_values($this->content['banners']);
    }

    public function saveDraft(): void
    {
        $link = ['nullable', 'url:https', 'max:255'];
        $this->validate([
            'content.brand_color' => ['nullable', 'regex:/^#[0-9a-f]{6}$/i'],
            'content.accent_color' => ['nullable', 'regex:/^#[0-9a-f]{6}$/i'],
            'content.headline' => 'nullable|string|max:60',
            'content.subheadline' => 'nullable|string|max:160',
            'content.announcement' => 'nullable|string|max:120',
            'content.about_title' => 'nullable|string|max:60',
            'content.about_text' => 'nullable|string|max:1200',
            'content.offers' => 'array|max:'.Storefront::MAX_OFFERS,
            'content.offers.*.last_day' => 'nullable|date_format:Y-m-d',
            'content.banners' => 'array|max:'.Storefront::MAX_BANNERS,
            'content.banners.*.title' => 'nullable|string|max:80',
            'content.offers.*.title' => 'required|string|max:40',
            'content.offers.*.text' => 'nullable|string|max:120',
            'content.offers.*.code' => 'nullable|string|max:30',
            'content.instagram' => $link, 'content.facebook' => $link, 'content.tiktok' => $link,
            'content.terms' => 'nullable|string|max:20000',
            'content.privacy' => 'nullable|string|max:20000',
            'content.sections.*' => 'boolean',
        ], [], [
            'content.headline' => 'headline', 'content.subheadline' => 'text under the headline', 'content.announcement' => 'announcement',
            'content.about_title' => 'title', 'content.about_text' => 'text', 'content.offers.*.title' => 'offer title', 'content.offers.*.text' => 'offer text',
            'content.offers.*.last_day' => 'last day', 'content.banners.*.title' => 'banner text',
            'content.instagram' => 'Instagram link', 'content.facebook' => 'Facebook link', 'content.tiktok' => 'TikTok link',
        ]);

        $storefront = Storefront::current();
        // Pictures only change through storeImage and removeImage, never through a path sent by the browser.
        $images = array_intersect_key($storefront->content, ['hero_image' => 1, 'second_image' => 1]);
        foreach (['hero_image', 'second_image'] as $key) {
            $this->content[$key] = $this->content[$key] === null ? null : ($images[$key] ?? null);
        }
        $this->content['offers'] = array_map(fn (array $offer) => ['title' => $offer['title'], 'text' => $offer['text'] ?? '', 'code' => $offer['code'] ?? '',
            'last_day' => $offer['last_day'] ?? '', 'image' => $this->ownPicture($offer['image'] ?? null, $storefront)], array_values($this->content['offers']));
        $this->content['banners'] = array_values(array_filter(array_map(fn (array $banner) => ['title' => $banner['title'] ?? '', 'image' => $this->ownPicture($banner['image'] ?? null, $storefront)],
            $this->content['banners']), fn (array $banner) => $banner['image'] !== null));
        $storefront->update(['template' => $this->template, 'content' => array_intersect_key($this->content, Storefront::blankContent())]);
        $this->version++;
    }

    public function save(): void
    {
        $this->saveDraft();
        $this->toast('Draft saved. Customers see it once you publish.');
    }

    public function publish(): void
    {
        $this->saveDraft();
        Storefront::current()->publish();
        $this->toast('Published. Customers now see this version.');
    }

    public function toggleLive(): void
    {
        $storefront = Storefront::current();
        if (! $storefront->is_live && ! $storefront->published_at) {
            $this->toast('Publish your design first.', 'warning');

            return;
        }
        $storefront->update(['is_live' => ! $storefront->is_live]);
        $this->toast($storefront->is_live ? 'Your storefront is open to customers.' : 'Your storefront is off. Your address shows the staff login.');
    }

    public function saveStripe(): void
    {
        if (app(TenantContext::class)->tenant()->is_demo) {
            $this->toast('Anyone can log in to the demo, so it does not store real keys. It uses test services instead.', 'info');

            return;
        }
        $this->stripe = array_map(trim(...), $this->stripe);
        $saved = Integration::where('provider', 'stripe')->first();
        $required = $saved ? 'nullable' : 'required';
        $this->validate([
            'stripe.public_key' => [$required, 'string', 'max:255', 'regex:/^pk_(test|live)_\w+$/'],
            'stripe.secret_key' => [$required, 'string', 'max:255', 'regex:/^(sk|rk)_(test|live)_\w+$/'],
            'stripe.webhook_secret' => ['nullable', 'string', 'max:255', 'regex:/^whsec_\S+$/'],
        ], [
            'stripe.public_key.regex' => 'This key starts with pk_test_ or pk_live_.', 'stripe.secret_key.regex' => 'This key starts with sk_test_ or sk_live_.',
            'stripe.webhook_secret.regex' => 'This secret starts with whsec_.',
        ], ['stripe.public_key' => 'publishable key', 'stripe.secret_key' => 'secret key', 'stripe.webhook_secret' => 'signing secret']);

        $keys = array_filter($this->stripe) + ($saved?->credentials ?? []) + ['webhook_secret' => ''];
        if (explode('_', $keys['public_key'])[1] !== explode('_', $keys['secret_key'])[1]) {
            $this->addError('stripe.secret_key', 'One key is for testing and the other is live. Use two keys of the same kind.');

            return;
        }
        try {
            (new StripeGateway($keys['public_key'], $keys['secret_key']))->check();
        } catch (PaymentFailed $e) {
            $this->addError('stripe.secret_key', $e->getMessage());

            return;
        }
        Integration::updateOrCreate(['provider' => 'stripe'], ['credentials' => $keys, 'is_active' => true]);
        $this->reset('stripe');
        $this->toast('Stripe is connected. Customers can now pay by card.');
    }

    /** The keys stay, because orders already paid with them may still need a refund. */
    public function toggleStripe(): void
    {
        $stripe = Integration::where('provider', 'stripe')->firstOrFail();
        $stripe->update(['is_active' => ! $stripe->is_active]);
        $this->toast($stripe->is_active ? 'Card payments are on.' : 'Card payments are off.');
    }

    private function storePicture(string $property): string
    {
        $this->validate([$property => 'image|mimes:jpg,jpeg,png,webp|max:4096'], [], [$property => 'picture']);

        return data_get($this, $property)->store('storefront/'.app(TenantContext::class)->tenantId(), 'public');
    }

    /** The browser sends the list back, so only accept a picture this brand uploaded or already uses. */
    private function ownPicture(?string $path, Storefront $storefront): ?string
    {
        $used = array_column([...$storefront->content['offers'] ?? [], ...$storefront->content['banners'] ?? []], 'image');
        $mine = $path !== null && preg_match('#^storefront/'.app(TenantContext::class)->tenantId().'/[A-Za-z0-9]+\.(jpg|jpeg|png|webp)$#', $path) && Storage::disk('public')->exists($path);

        return $mine || in_array($path, $used, true) ? $path : null;
    }

    private function storeImage(string $which): void
    {
        $path = $this->storePicture("{$which}Image");
        $this->reset("{$which}Image");
        // The published page may still use the previous picture, so it stays on disk.
        $storefront = Storefront::current();
        $storefront->update(['content' => ["{$which}_image" => $path] + $storefront->content]);
        $this->content["{$which}_image"] = $path;
        $this->saveDraft();
    }
}; ?>

<div>
    <x-ui.header title="Settings" parent="Business">
        <span class="text-muted me-2">{{ $storefront->hasUnpublishedChanges() ? 'You have unpublished changes' : 'Published '.local_time($storefront->published_at, 'd/m/Y H:i') }}</span>
        <button type="button" class="btn btn-light" wire:click="save" wire:loading.attr="disabled">Save draft</button>
        <button type="button" class="btn btn-primary" wire:click="publish" wire:loading.attr="disabled">Publish</button>
    </x-ui.header>

    <div class="card">
        <div class="card-body hstack flex-wrap gap-3 justify-content-between">
            <div>
                <h5 class="mb-1">Online storefront <x-ui.badge :color="$storefront->is_live ? 'success' : 'secondary'">{{ $storefront->is_live ? 'On' : 'Off' }}</x-ui.badge></h5>
                <a href="{{ $address }}" target="_blank" rel="noopener">{{ $address }}</a>
                @if ($onlineShops === 0) <div class="text-warning mt-1">No shop takes online orders yet. Open a shop and set up Online ordering there.</div> @endif
            </div>
            <button type="button" class="btn {{ $storefront->is_live ? 'btn-light-danger' : 'btn-success' }}" wire:click="toggleLive">{{ $storefront->is_live ? 'Turn off' : 'Turn on' }}</button>
        </div>
    </div>

    <ul class="nav nav-tabs mb-4" role="tablist">
        @foreach ($this::TABS as $key => $label)
            <li class="nav-item" role="presentation"><button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" class="nav-link {{ $tab === $key ? 'active' : '' }}" wire:click="$set('tab', '{{ $key }}')">{{ $label }}</button></li>
        @endforeach
    </ul>

    <div class="row">
        <div class="{{ in_array($tab, ['design', 'content'], true) ? 'col-xl-6' : 'col-12' }}">
            @if ($tab === 'design')
                <div class="row g-3 mb-4">
                    @foreach ($templates as $key => $option)
                        <div class="col-sm-6" wire:key="t-{{ $key }}">
                            <button type="button" class="card h-100 w-100 mb-0 text-start overflow-hidden {{ $template === $key ? 'border border-2 border-primary' : 'border' }}" wire:click="choose('{{ $key }}')" aria-pressed="{{ $template === $key ? 'true' : 'false' }}">
                                <img src="{{ asset("assets/images/store/templates/{$key}.jpg") }}" alt="" class="card-img-top border-bottom" loading="lazy">
                                <span class="card-body d-block p-3"><span class="hstack justify-content-between mb-1"><span class="fw-semibold">{{ $option['name'] }}</span>@if ($template === $key) <x-ui.badge color="primary">Selected</x-ui.badge> @endif</span><span class="text-muted fs-13">{{ $option['about'] }}</span></span>
                            </button>
                        </div>
                    @endforeach
                </div>
            @elseif ($tab === 'content')
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0">Colours and banner</h5></div>
                    <div class="card-body row">
                        <x-ui.field col="col-12 mb-4" label="Logo" model="logo" hint="JPG, PNG or WebP, up to 2 MB. Also shown on the staff login. It changes straight away.">
                            @if ($logoUrl) <div class="hstack gap-3 mb-2"><img src="{{ $logoUrl }}" alt="Current logo" style="height: 48px"><button type="button" class="btn btn-sm btn-text-danger" wire:click="removeLogo">Remove</button></div> @endif
                            <input type="file" id="f-logo" class="form-control" wire:model="logo" accept="image/jpeg,image/png,image/webp">
                        </x-ui.field>
                        @foreach (['brand' => 'Brand colour', 'accent' => 'Second colour'] as $which => $label)
                            <div class="col-sm-6 mb-4">
                                <label class="form-label" for="c-{{ $which }}">{{ $label }}</label>
                                <div class="hstack gap-2">
                                    <input type="color" id="c-{{ $which }}" class="form-control form-control-color" value="{{ $content["{$which}_color"] ?: $defaults[$which] }}" x-on:change="$wire.set('content.{{ $which }}_color', $event.target.value, false); $wire.saveDraft()">
                                    @if ($content["{$which}_color"]) <button type="button" class="btn btn-sm btn-light" wire:click="resetColour('{{ $which }}')">Use the template's</button> @else <span class="text-muted">From the template</span> @endif
                                </div>
                            </div>
                        @endforeach
                        <x-ui.input col="col-12 mb-4" label="Headline" model="content.headline" :placeholder="$defaults['headline']" maxlength="60" />
                        <x-ui.input col="col-12 mb-4" label="Text under the headline" model="content.subheadline" :placeholder="$defaults['subheadline']" maxlength="160" />
                        <x-ui.input col="col-12 mb-4" label="Announcement" model="content.announcement" hint="A strip across the top of every page. Leave empty to hide it." maxlength="120" />
                        @foreach (['hero' => 'Banner picture', 'second' => 'Second picture'] as $which => $label)
                            <x-ui.field col="col-sm-6 mb-4" :label="$label" model="{{ $which }}Image" hint="At least 1600 pixels wide, up to 4 MB.">
                                <img src="{{ $content["{$which}_image"] ? asset('storage/'.$content["{$which}_image"]) : asset('assets/images/store/'.$defaults[$which].'.jpg') }}" alt="" class="img-fluid rounded-2 mb-2">
                                <input type="file" id="f-{{ $which }}Image" class="form-control" wire:model="{{ $which }}Image" accept="image/jpeg,image/png,image/webp">
                                @if ($content["{$which}_image"]) <button type="button" class="btn btn-sm btn-text-danger mt-1" wire:click="removeImage('{{ $which }}')">Use the template's picture</button> @endif
                            </x-ui.field>
                        @endforeach
                    </div>
                </div>
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0">Sections</h5></div>
                    <div class="card-body">
                        @foreach ($sectionNames as $key => $label) <x-ui.switch :label="$label" model="content.sections.{{ $key }}" /> @endforeach
                        <p class="text-muted mb-0">Choose featured dishes on each menu item.</p>
                    </div>
                </div>
                <div class="card">
                    <div class="card-header hstack justify-content-between"><h5 class="card-title mb-0">Offers</h5>
                        @if (count($content['offers']) < Storefront::MAX_OFFERS) <button type="button" class="btn btn-sm btn-light-primary" wire:click="addOffer"><i class="ri-add-line me-1"></i>Add offer</button> @endif</div>
                    <div class="card-body">
                        @forelse ($content['offers'] as $i => $offer)
                            <div class="row g-2 align-items-start mb-4" wire:key="offer-{{ $i }}">
                                <x-ui.input col="col-sm-4" model="content.offers.{{ $i }}.title" placeholder="Title" aria-label="Offer title" maxlength="40" />
                                <x-ui.input col="col-sm-5" model="content.offers.{{ $i }}.text" placeholder="What the customer gets" aria-label="Offer text" maxlength="120" />
                                <x-ui.input col="col-8 col-sm-2" model="content.offers.{{ $i }}.code" placeholder="Code" aria-label="Promo code" maxlength="30" />
                                <div class="col-4 col-sm-1 text-end"><x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove offer" wire:click="removeOffer({{ $i }})" /></div>
                                <x-ui.date col="col-sm-4" label="Last day" model="content.offers.{{ $i }}.last_day" hint="Empty means no end date." />
                                <x-ui.field col="col-sm-8" label="Picture for the app" model="offerImages.{{ $i }}" hint="Square looks best, up to 4 MB.">
                                    <div class="hstack gap-3">
                                        @if ($offer['image'] ?? null) <img src="{{ asset('storage/'.$offer['image']) }}" alt="" class="rounded-2 object-fit-cover" width="64" height="64"> @endif
                                        <input type="file" id="f-offerImages-{{ $i }}" class="form-control" wire:model="offerImages.{{ $i }}" accept="image/jpeg,image/png,image/webp">
                                        @if ($offer['image'] ?? null) <x-ui.action icon="ri-close-line" color="danger" label="Remove picture" wire:click="removeOfferImage({{ $i }})" /> @endif
                                    </div>
                                </x-ui.field>
                            </div>
                        @empty <p class="text-muted mb-0">No offers on the front page.</p> @endforelse
                    </div>
                </div>
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0">Banners in the app</h5></div>
                    <div class="card-body">
                        <p class="text-muted">Large pictures at the top of the customer app's home screen, up to {{ Storefront::MAX_BANNERS }}. The app writes the text over the picture; leave it empty when the picture already has text. Without banners, the app shows your banner picture and headline.</p>
                        @foreach ($content['banners'] as $i => $banner)
                            <div class="hstack gap-3 mb-3" wire:key="banner-{{ $i }}-{{ $banner['image'] }}">
                                <img src="{{ asset('storage/'.$banner['image']) }}" alt="" class="rounded-2 object-fit-cover" width="112" height="64">
                                <x-ui.input col="flex-grow-1" model="content.banners.{{ $i }}.title" placeholder="Text on the banner" aria-label="Text on the banner" maxlength="80" />
                                <x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove banner" wire:click="removeBanner({{ $i }})" />
                            </div>
                        @endforeach
                        @if (count($content['banners']) < Storefront::MAX_BANNERS)
                            <x-ui.field col="mb-0" label="Add a banner" model="bannerImage" hint="Wide pictures, about 1200 by 900 pixels, up to 4 MB.">
                                <input type="file" id="f-bannerImage" class="form-control" wire:model="bannerImage" accept="image/jpeg,image/png,image/webp">
                            </x-ui.field>
                        @endif
                    </div>
                </div>
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0">About and social media</h5></div>
                    <div class="card-body row">
                        <x-ui.input col="col-12 mb-4" label="Title" model="content.about_title" maxlength="60" />
                        <x-ui.textarea col="col-12 mb-4" label="Text" model="content.about_text" rows="5" hint="The section only shows when there is text here." />
                        @foreach (['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok'] as $key => $label)
                            <x-ui.input col="col-12 mb-4" :label="$label.' link'" model="content.{{ $key }}" placeholder="https://" />
                        @endforeach
                    </div>
                </div>
            @elseif ($tab === 'connections')
                <livewire:tenant.connections />
            @elseif ($tab === 'payments')
                <x-online.stripe :saved="$stripeAny" :webhook="$stripeWebhook" />
            @else
                <div class="card">
                    <div class="card-body">
                        <p class="text-muted">Leave these empty to use the standard text, which you can read on your storefront. It is a starting point, not legal advice: have someone check it for your business.</p>
                        <x-ui.textarea label="Privacy notice" model="content.privacy" rows="12" />
                        <x-ui.textarea label="Terms" model="content.terms" rows="12" />
                    </div>
                </div>
            @endif
        </div>

        @if (in_array($tab, ['design', 'content'], true))
            <div class="col-xl-6" x-data="{ page: 'front', phone: false, width: 0, get size() { return this.phone ? 390 : 1280 }, get scale() { return Math.min(1, this.width / this.size) } }"
                x-init="new ResizeObserver(([entry]) => { width = entry.contentRect.width }).observe($refs.frame)">
                <div class="card position-sticky" style="top: 90px">
                    <div class="card-header hstack justify-content-between flex-wrap gap-2">
                        <h5 class="card-title mb-0">Preview of your draft</h5>
                        <div class="hstack gap-2">
                            <div class="btn-group btn-group-sm" role="group" aria-label="Page">
                                <button type="button" class="btn" x-bind:class="page === 'front' ? 'btn-primary' : 'btn-light'" x-on:click="page = 'front'">Front page</button>
                                <button type="button" class="btn" x-bind:class="page === 'menu' ? 'btn-primary' : 'btn-light'" x-on:click="page = 'menu'">Menu</button>
                            </div>
                            <div class="btn-group btn-group-sm" role="group" aria-label="Screen">
                                <button type="button" class="btn" x-bind:class="phone ? 'btn-light' : 'btn-primary'" x-on:click="phone = false" aria-label="Computer"><i class="ri-computer-line"></i></button>
                                <button type="button" class="btn" x-bind:class="phone ? 'btn-primary' : 'btn-light'" x-on:click="phone = true" aria-label="Phone"><i class="ri-smartphone-line"></i></button>
                            </div>
                        </div>
                    </div>
                    <div class="card-body p-0 overflow-hidden" x-ref="frame" style="height: 640px">
                        <iframe wire:key="preview-{{ $version }}" title="Storefront preview" class="border-0 d-block mx-auto"
                            x-bind:src="`{{ route('store.preview', ['page' => 'PAGE']) }}?v={{ $version }}`.replace('PAGE', page)"
                            x-bind:style="`width:${size}px;height:${640 / scale}px;transform:scale(${scale});transform-origin:${phone && scale === 1 ? 'top center' : '0 0'}`"></iframe>
                    </div>
                </div>
            </div>
        @endif
    </div>
</div>
