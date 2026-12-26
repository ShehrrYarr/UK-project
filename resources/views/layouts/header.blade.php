<header class="app-header">
    <div class="container-fluid">
        <div class="nav-header">
            <div class="header-left hstack gap-3">
                <button type="button" class="btn btn-light-light icon-btn sidebar-toggle d-none d-md-block" aria-controls="main-menu">
                    <span class="visually-hidden">Toggle sidebar</span>
                    <i class="ri-menu-2-fill"></i>
                </button>
                <button class="btn btn-light-light icon-btn d-md-none small-screen-toggle" type="button" data-bs-toggle="offcanvas" data-bs-target="#smallScreenSidebar" aria-controls="smallScreenSidebar">
                    <span class="visually-hidden">Open menu</span>
                    <i class="ri-menu-2-fill"></i>
                </button>
                @if ($nav['shops']->count() > 1 && $nav['shop'])
                    <div class="dropdown">
                        <button type="button" class="btn btn-light-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="ri-store-2-line me-1"></i>{{ $nav['shop']->name }}
                        </button>
                        <div class="dropdown-menu">
                            @foreach ($nav['shops'] as $shop)
                                <a class="dropdown-item {{ $shop->is($nav['shop']) ? 'active' : '' }}" href="{{ route('shop.home', ['shop' => $shop->id]) }}">{{ $shop->name }}</a>
                            @endforeach
                        </div>
                    </div>
                @elseif ($nav['shop'])
                    <span class="fw-semibold"><i class="ri-store-2-line me-1"></i>{{ $nav['shop']->name }}</span>
                @endif
            </div>

            <div class="header-right hstack gap-3">
                <div class="hstack gap-0 gap-sm-1">
                    <div class="dropdown features-dropdown">
                        <button type="button" class="btn icon-btn btn-text-primary rounded-circle" data-bs-toggle="dropdown" aria-expanded="false">
                            <span class="visually-hidden">Light or dark mode</span>
                            <i class="ri-sun-line fs-20"></i>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end">
                            <button type="button" class="dropdown-item" id="light-theme"><span class="hstack gap-2"><i class="ri-sun-line"></i>Light</span></button>
                            <button type="button" class="dropdown-item" id="dark-theme"><span class="hstack gap-2"><i class="ri-moon-clear-line"></i>Dark</span></button>
                            <button type="button" class="dropdown-item" id="system-theme"><span class="hstack gap-2"><i class="ri-computer-line"></i>System</span></button>
                        </div>
                    </div>
                    <button type="button" id="fullscreen-button" class="btn icon-btn btn-text-primary rounded-circle d-none d-sm-block">
                        <span class="visually-hidden">Full screen</span>
                        <i class="ri-fullscreen-line fs-16"></i>
                    </button>
                </div>

                <div class="dropdown profile-dropdown features-dropdown">
                    <button type="button" class="btn profile-btn shadow-none px-0 hstack gap-0 gap-sm-3" data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="avatar-item avatar avatar-title bg-primary-subtle text-primary">{{ Str::upper(Str::substr($nav['user']->name, 0, 1)) }}</span>
                        <span>
                            <span class="h6 d-none d-xl-inline-block text-start fw-semibold mb-0">{{ $nav['user']->name }}</span>
                            <span class="d-none d-xl-block fs-12 text-start text-muted">{{ $nav['user']->role->label() }}</span>
                        </span>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <span class="dropdown-header">{{ $nav['user']->email }}</span>
                        <form method="POST" action="{{ $nav['logout'] }}">
                            @csrf
                            <button type="submit" class="dropdown-item"><i class="ri-logout-box-r-line me-2"></i>Log out</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</header>
