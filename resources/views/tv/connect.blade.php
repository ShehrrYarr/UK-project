{{-- After scanning the QR code on a TV: first which brand, if nobody is signed in, and then which shop. --}}
<x-tv.plain title="Connect a TV">
    <h4 class="mb-1">Connect a TV</h4>
    @if ($code !== '') <p class="text-muted">Code on the TV: <strong class="text-body">{{ $code }}</strong></p> @endif
    @if ($shops === null)
        <p>Which brand does the TV belong to? Type the last part of your Fryline address, or paste the whole link.</p>
        <form action="{{ route('tv.connect') }}" method="get">
            <input type="hidden" name="code" value="{{ $code }}">
            <label class="form-label" for="brand">Brand</label>
            <input id="brand" name="brand" class="form-control" value="{{ $brand }}" placeholder="burger-craft-uk" autocapitalize="none" autocomplete="off" required autofocus>
            @if ($brand !== null) <div class="text-danger mt-1">There is no brand with that name.</div> @endif
            <button class="btn btn-primary w-100 mt-4">Go on</button>
        </form>
    @elseif ($shops->isEmpty())
        <p class="mb-0">You are not assigned to an active shop yet. Ask your Super Admin to add you to one.</p>
    @else
        <p>In which shop is the TV?</p>
        <div class="list-group">
            @foreach ($shops as $shop)
                <a class="list-group-item list-group-item-action py-3" href="{{ route('shop.tv', ['shop' => $shop->id, 'code' => $code]) }}">{{ $shop->name }}</a>
            @endforeach
        </div>
    @endif
</x-tv.plain>
