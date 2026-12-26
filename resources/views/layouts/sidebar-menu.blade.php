<ul class="main-menu" role="menu">
    @foreach ($nav['items'] as $section => $items)
        <li class="menu-title" role="presentation">{{ $section }}</li>
        @foreach ($items as [$label, $icon, $url])
            <li class="slide" role="presentation">
                <a href="{{ $url }}" wire:navigate wire:current="active" class="side-menu__item" role="menuitem">
                    <span class="side_menu_icon"><i class="{{ $icon }}"></i></span>
                    <span class="side-menu__label">{{ $label }}</span>
                </a>
            </li>
        @endforeach
    @endforeach
</ul>
