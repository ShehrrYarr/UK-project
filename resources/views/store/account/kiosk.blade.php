<x-store.account-card :$s :title="match (true) { $done => 'You are signed in', $visit === null => 'This code has run out', default => 'Order at the kiosk' }">
    @if ($done)
        <p class="good-news" role="status">Carry on at the kiosk. You can put your phone away.</p>
    @elseif ($visit === null)
        <p>Go back to the kiosk and ask for a new code there. Each code works once and only for a few minutes.</p>
    @else
        <form method="POST" action="{{ route('store.kiosk', ['code' => request()->route('code')]) }}" class="panel">
            @csrf
            <p>Hello {{ explode(' ', trim($customer->name))[0] }}. Is this number on the kiosk in front of you at {{ $visit['shop'] }}?</p>
            <p class="points">{{ $visit['number'] }}</p>
            <button type="submit" class="btn wide">Yes, use my account there</button>
            <p class="hint">Whoever stands at that kiosk can then use your points for this order. If you are not in the shop, close this page.</p>
        </form>
    @endif
</x-store.account-card>
