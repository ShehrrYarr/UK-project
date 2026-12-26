<aside class="app-sidebar">
    @include('layouts.sidebar-logo')
    <nav class="app-sidebar-menu nav nav-pills flex-column fs-6 flex-nowrap overflow-y-auto" aria-label="Main navigation">
        @include('layouts.sidebar-menu')
    </nav>
</aside>
<div class="horizontal-overlay"></div>

<div class="offcanvas offcanvas-md offcanvas-start small-screen-sidebar" data-bs-scroll="true" tabindex="-1" id="smallScreenSidebar" aria-label="Main navigation">
    <div class="offcanvas-header hstack border-bottom">
        @include('layouts.sidebar-logo')
        <button type="button" class="btn-close bg-transparent" data-bs-dismiss="offcanvas" aria-label="Close"><i class="ri-close-line"></i></button>
    </div>
    <div class="offcanvas-body p-0">
        <nav class="app-sidebar-menu nav nav-pills flex-column fs-6" aria-label="Main navigation">
            @include('layouts.sidebar-menu')
        </nav>
    </div>
</div>
