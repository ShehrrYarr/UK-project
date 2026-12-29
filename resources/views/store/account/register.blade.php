@php($next = in_array($next = request('next', old('next')), ['checkout', 'kiosk'], true) ? $next : null)
@php($rules = \App\Support\LoyaltyRules::of($s->tenant))
<x-store.account-card :$s title="Create an account">
    <p>Save your addresses and order your favourites again in seconds.@if ($rules) You also earn {{ $rules->perPound }} {{ Str::plural('point', $rules->perPound) }} for every £1 you spend, and {{ $rules->points }} points take {{ money(\App\Support\Decimal::fromPence($rules->pence)) }} off an order.@endif</p>
    <form method="POST" action="{{ route('store.register') }}" class="panel">
        @csrf
        @if ($next) <input type="hidden" name="next" value="{{ $next }}"> @endif
        <x-store.field label="Name" name="name" autocomplete="name" maxlength="100" required />
        <x-store.field label="Phone" name="phone" type="tel" autocomplete="tel" maxlength="20" required />
        <x-store.field label="Email" name="email" type="email" autocomplete="email" required />
        <x-store.field label="Password" name="password" type="password" autocomplete="new-password" minlength="8" hint="At least 8 characters." required />
        <label class="check"><input type="checkbox" name="remember" value="1" @checked(old('remember'))> Keep me logged in on this device</label>
        <button type="submit" class="btn wide">Create account</button>
        <p class="hint">See how we use your details in our <a href="{{ route('store.legal', ['page' => 'privacy']) }}" target="_blank">privacy notice</a>.</p>
    </form>
    <p>Already have an account? <a href="{{ route('store.login', array_filter(['next' => $next])) }}">Log in</a></p>
</x-store.account-card>
