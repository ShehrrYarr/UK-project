@props(['week'])
<div class="hstack gap-1">
    <button type="button" class="btn btn-light icon-btn-sm" wire:click="$set('week', '{{ $week->shift(-1)->from() }}')" aria-label="Week before"><i class="ri-arrow-left-s-line"></i></button>
    <span class="px-2 fw-medium text-nowrap">{{ $week->label() }}</span>
    <button type="button" class="btn btn-light icon-btn-sm" wire:click="$set('week', '{{ $week->shift(1)->from() }}')" aria-label="Next week"><i class="ri-arrow-right-s-line"></i></button>
    @if ($week->from() !== \App\Support\Week::of()->from())
        <button type="button" class="btn btn-sm btn-light" wire:click="$set('week', '')">This week</button>
    @endif
</div>
