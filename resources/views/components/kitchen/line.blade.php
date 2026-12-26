@props(['item', 'quantity'])
<div class="fw-semibold fs-6">{{ $quantity }} x {{ $item->item_name }}</div>
@foreach ($item->modifiers_json ?? [] as $modifier)
    <div class="ps-3 fw-medium {{ $modifier['action'] === 'remove' ? 'text-danger' : 'text-success' }}">{{ $modifier['name'] }}</div>
@endforeach
@if ($item->notes) <div class="ps-3 text-warning fw-medium">{{ $item->notes }}</div> @endif
@if ($item->allergens_json) <div class="ps-3 text-muted fs-12">Contains: {{ implode(', ', $item->allergens_json) }}</div> @endif
