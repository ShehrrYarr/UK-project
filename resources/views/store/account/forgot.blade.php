<x-store.account-card :$s title="Forgotten password">
    @unless (session('done'))
        <form method="POST" action="{{ route('store.forgot') }}" class="panel">
            @csrf
            <p>Enter your email address and we will send you a link to choose a new password.</p>
            <x-store.field label="Email" name="email" type="email" autocomplete="email" required />
            <button type="submit" class="btn wide">Send the link</button>
        </form>
    @endunless
    <p><a href="{{ route('store.login') }}">Back to log in</a></p>
</x-store.account-card>
