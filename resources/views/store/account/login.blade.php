@php($next = in_array($next = request('next', old('next')), ['checkout', 'kiosk'], true) ? $next : null)
<x-store.account-card :$s title="Log in">
    @if ($next === 'kiosk') <p>Then you can use your points at the kiosk.</p> @endif
    <form method="POST" action="{{ route('store.login') }}" class="panel">
        @csrf
        @if ($next) <input type="hidden" name="next" value="{{ $next }}"> @endif
        <x-store.field label="Email" name="email" type="email" autocomplete="email" required />
        <x-store.field label="Password" name="password" type="password" autocomplete="current-password" required />
        <label class="check"><input type="checkbox" name="remember" value="1" @checked(old('remember'))> Keep me logged in on this device</label>
        <button type="submit" class="btn wide">Log in</button>
        <p><a href="{{ route('store.forgot') }}">Forgotten your password?</a></p>
    </form>
    <p>New here? <a href="{{ route('store.register', array_filter(['next' => $next])) }}">Create an account</a>{{ $next ? '' : ', or just order: you do not need one.' }}</p>
    @if ($next === 'checkout') <p><a href="{{ route('store.checkout') }}">Carry on without an account</a></p> @endif
</x-store.account-card>
