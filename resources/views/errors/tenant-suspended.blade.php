@extends('partials.Layouts.master-auth')

@section('title', $tenant->name . ' | Unavailable')

@section('css')
    @include('partials.head-css', ['auth' => 'layout-auth'])
@endsection

@section('content')
    <div class="account-pages">
        <img src="{{ asset('assets/images/auth/auth_bg.jpeg') }}" alt="" class="auth-bg light">
        <img src="{{ asset('assets/images/auth/auth_bg_dark.jpg') }}" alt="" class="auth-bg dark">
        <div class="container">
            <div class="justify-content-center row gy-0">
                <div class="col-lg-8">
                    <div class="auth-box card card-body m-0 h-100 border-0 justify-content-center text-center">
                        <img class="max-h-320px mx-auto" src="{{ asset('assets/images/vector/coming-soon.svg') }}" alt="">
                        <div class="mt-10">
                            <h4 class="fw-semibold pt-5 mb-1">{{ $tenant->name }} is currently unavailable</h4>
                            <p class="text-muted mb-8">This account has been suspended. Please contact the platform administrator.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('js')
    <script type="module" src="{{ asset('assets/js/app.js') }}"></script>
@endsection
