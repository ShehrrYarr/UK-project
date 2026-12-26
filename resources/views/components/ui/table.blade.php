@props(['title' => null, 'rows' => null, 'search' => null, 'filters' => null, 'empty' => 'Nothing here yet.', 'head'])
<div {{ $attributes->class(['card']) }}>
    @if ($title || $search || $filters)
        <div class="card-header hstack flex-wrap justify-content-between gap-3">
            <h5 class="card-title mb-0">{{ $title }}</h5>
            <div class="hstack flex-wrap gap-2">
                {{ $filters }}
                @if ($search)
                    <input type="search" wire:model.live.debounce.300ms="search" class="form-control form-control-sm w-auto" placeholder="{{ $search }}" aria-label="{{ $search }}">
                @endif
            </div>
        </div>
    @endif
    <div class="table-responsive">
        <table class="table table-hover align-middle text-nowrap mb-0">
            <thead class="bg-light bg-opacity-30"><tr>{{ $head }}</tr></thead>
            <tbody>
                {{ $slot }}
                @if ($rows !== null && count($rows) === 0)
                    <tr><td colspan="20" class="text-center text-muted py-8">{{ $empty }}</td></tr>
                @endif
            </tbody>
        </table>
    </div>
    @if ($rows instanceof \Illuminate\Contracts\Pagination\Paginator && $rows->hasPages())
        <div class="card-body border-top">{{ $rows->links() }}</div>
    @endif
</div>
