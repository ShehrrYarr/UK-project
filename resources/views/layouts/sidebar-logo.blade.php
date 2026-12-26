<div class="app-sidebar-logo px-6 justify-content-center align-items-center">
    <a href="{{ $nav['home'] }}" wire:navigate class="text-truncate fw-bold fs-5" style="color: var(--bs-app-sidebar-menu-item-color)">
        <span class="app-sidebar-logo-default text-truncate">
            @if ($nav['logo'])
                <img height="35" alt="{{ $nav['brand'] }}" src="{{ $nav['logo'] }}">
            @else
                {{ $nav['brand'] }}
            @endif
        </span>
        <span class="app-sidebar-logo-minimize">{{ Str::upper(Str::substr($nav['brand'], 0, 1)) }}</span>
    </a>
</div>
