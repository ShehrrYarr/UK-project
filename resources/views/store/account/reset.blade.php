<x-store.account-card :$s title="Choose a new password">
    @if ($valid)
        <form method="POST" action="{{ route('store.reset', ['token' => $token]) }}" class="panel">
            @csrf
            <x-store.field label="New password" name="password" type="password" autocomplete="new-password" minlength="8" hint="At least 8 characters." required />
            <button type="submit" class="btn wide">Save password</button>
        </form>
    @else
        <p>This link has already been used or is more than an hour old.</p>
        <p><a class="btn" href="{{ route('store.forgot') }}">Get a new link</a></p>
    @endif
</x-store.account-card>
