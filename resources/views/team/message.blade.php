<x-team.plain :title="$title">
    <i class="ri-smartphone-line text-primary" style="font-size: 3rem"></i>
    <h1 class="fs-4 my-3">{{ $title }}</h1>
    <p class="text-muted mb-4">{{ $text }}</p>
    @if ($loggedIn)
        <form method="post" action="{{ route('tenant.logout') }}">@csrf<button type="submit" class="btn btn-light">Log out</button></form>
    @endif
</x-team.plain>
