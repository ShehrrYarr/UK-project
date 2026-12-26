@php($tenant = app(\App\Tenancy\TenantContext::class)->tenant())
<!DOCTYPE html>
<html lang="en-GB" class="h-100">

<head>
    <script>
        window.AUTH_LAYOUT = true;
    </script>
    @include('layouts.head', ['layoutScript' => 'layout-auth', 'brandName' => $tenant?->name])
</head>

<body>
    <div class="account-pages">
        <img src="{{ asset('assets/images/auth/auth_bg.jpeg') }}" alt="" class="auth-bg light">
        <img src="{{ asset('assets/images/auth/auth_bg_dark.jpg') }}" alt="" class="auth-bg dark">
        <div class="container">
            <div class="justify-content-center row gy-0">
                <div class="col-lg-6 auth-banners">
                    <div class="bg-login card card-body m-0 h-100 border-0">
                        <img src="{{ asset('assets/images/auth/bg-img-2.png') }}" class="img-fluid auth-banner" alt="">
                        <div class="auth-contain">
                            <div class="text-center text-white my-4 p-4">
                                <h3 class="text-white">{{ $tenant?->name ?? config('app.name') }}</h3>
                                <p class="mt-3 mb-0">{{ $tenant ? 'Orders, kitchen and stock in one place.' : 'Platform administration.' }}</p>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="auth-box card card-body m-0 h-100 border-0 justify-content-center">
                        {{ $slot }}
                    </div>
                </div>
            </div>
        </div>
    </div>
    {!! livewire_scripts() !!}
</body>

</html>
