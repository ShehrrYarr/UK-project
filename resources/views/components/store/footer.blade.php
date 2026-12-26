@props(['s'])
<footer class="site-footer">
    <div class="wrap footer-row">
        <div>
            <strong class="footer-name">{{ $s->tenant->name }}</strong>
            @if ($s->tenant->email) <a href="mailto:{{ $s->tenant->email }}">{{ $s->tenant->email }}</a> @endif
            @if ($s->tenant->phone) <a href="tel:{{ preg_replace('/[^\d+]/', '', $s->tenant->phone) }}">{{ $s->tenant->phone }}</a> @endif
        </div>
        @if ($s->social())
            <div class="social">
                @foreach ($s->social() as $name => $url) <a href="{{ $url }}" rel="noopener" target="_blank" aria-label="{{ $name }}"><i class="ri-{{ Str::lower($name) }}-fill" aria-hidden="true"></i></a> @endforeach
            </div>
        @endif
        <div class="footer-links">
            @unless ($s->preview)
                <a href="{{ route('store.legal', ['page' => 'privacy']) }}" wire:navigate>Privacy</a>
                <a href="{{ route('store.legal', ['page' => 'terms']) }}" wire:navigate>Terms</a>
                <a href="{{ route('tenant.login') }}">Staff login</a>
            @endunless
        </div>
        <p class="allergy-note">Allergies? Ask the shop before you order. Allergens are listed on every dish, but our kitchens handle all of them.</p>
    </div>
</footer>
