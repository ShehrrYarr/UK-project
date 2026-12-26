@php($pounds = fn (int $pence) => money(\App\Support\Decimal::fromPence($pence)))
<x-store.layout :$s title="Your account" quiet bodyClass="is-checkout">
    <div class="wrap track">
        <div class="track-main">
            <h1>Hello, {{ explode(' ', trim($customer->name))[0] }}</h1>
            @if (session('done')) <p class="good-news" role="status">{{ session('done') }}</p> @endif
            @if (session('problem')) <p class="form-error" role="alert">{{ session('problem') }}</p> @endif

            <section class="panel">
                <h2>Your orders</h2>
                @forelse ($orders as $online)
                    @php($tracked = new \App\Support\TrackedOrder($online))
                    <article class="past-order">
                        <div>
                            <b>{{ local_time($online->placed_at, 'j F Y') }}, {{ money($online->total_amount) }}</b>
                            <p>{{ collect($online->priced['lines'])->map(fn ($line) => "{$line['quantity']} x {$line['name']}")->join(', ') }}</p>
                            <p class="hint">{{ $online->shop->name }}. {{ $tracked->headline() }}.</p>
                        </div>
                        <div class="past-actions">
                            <form method="POST" action="{{ route('store.account.again', ['token' => $online->token]) }}">@csrf <button type="submit" class="btn">Order again</button></form>
                            <a href="{{ route('store.order', ['token' => $online->token]) }}">{{ $tracked->canBeReviewed() ? 'Rate this order' : 'See details' }}</a>
                        </div>
                    </article>
                @empty
                    <p>You have not ordered yet. <a href="{{ route('store.menu') }}">See the menu</a></p>
                @endforelse
            </section>

            <form method="POST" action="{{ route('store.account.update') }}" class="panel">
                @csrf
                <h2>Your details</h2>
                <x-store.field label="Name" name="name" bag="details" :value="$customer->name" autocomplete="name" maxlength="100" required />
                <div class="field-row">
                    <x-store.field label="Phone" name="phone" bag="details" type="tel" :value="$customer->phone" autocomplete="tel" maxlength="20" required />
                    <x-store.field label="Email" name="email" bag="details" type="email" :value="$customer->email" autocomplete="email" required />
                </div>
                <x-store.field label="Current password" name="current_password" bag="details" type="password" autocomplete="current-password" hint="Only needed to change your email address." />
                <button type="submit" class="btn">Save details</button>
            </form>

            <form method="POST" action="{{ route('store.account.password') }}" class="panel">
                @csrf
                <h2>Change your password</h2>
                <div class="field-row">
                    <x-store.field label="Current password" name="current_password" bag="password" type="password" autocomplete="current-password" required />
                    <x-store.field label="New password" name="password" bag="password" type="password" autocomplete="new-password" minlength="8" hint="At least 8 characters." required />
                </div>
                <button type="submit" class="btn">Save password</button>
            </form>
        </div>

        <aside class="track-main">
            @if ($rules)
                <section class="panel">
                    <h2>Your points</h2>
                    <p class="points">{{ $balance }}</p>
                    <p>@if ($rules->worth($balance)) Worth {{ $pounds($rules->worth($balance)) }} off your next order. @else {{ $rules->points - $balance }} more and you get {{ $pounds($rules->pence) }} off an order. @endif</p>
                    <p class="hint">You earn {{ $rules->perPound }} for every £1 you spend on food online, at any of our shops.@if ($expiring) {{ $expiring->remaining }} of them expire on {{ local_time($expiring->expires_at, 'd/m/Y') }}.@endif</p>
                </section>
            @endif
            <section class="panel">
                <h2>Your addresses</h2>
                @forelse ($addresses as $address)
                    <div class="past-order"><p>{{ $address->oneLine() }}</p>
                        <form method="POST" action="{{ route('store.account.address.delete', ['address' => $address->id]) }}">@csrf <button type="submit" class="link" aria-label="Remove {{ $address->address_line1 }}">Remove</button></form></div>
                @empty
                    <p class="hint">Addresses are saved here when you order a delivery.</p>
                @endforelse
            </section>
            <form method="POST" action="{{ route('store.logout') }}">@csrf <button type="submit" class="btn plain wide">Log out</button></form>
            <details class="panel" @if ($errors->getBag('delete')->any()) open @endif>
                <summary>Delete your account</summary>
                <form method="POST" action="{{ route('store.account.delete') }}" class="checkout-form">
                    @csrf
                    <p>Your login, addresses and points are deleted for good. The shop keeps its records of past orders, because UK tax law asks for them.</p>
                    <x-store.field label="Current password" name="current_password" bag="delete" type="password" autocomplete="current-password" required />
                    <button type="submit" class="btn plain">Delete my account</button>
                </form>
            </details>
        </aside>
    </div>
</x-store.layout>
