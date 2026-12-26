{{-- What a customer ordered, before it is a kitchen order. --}}
@props(['online'])
@foreach ($online->priced['lines'] as $line)
    <div class="mb-2">
        <div class="fw-semibold">{{ $line['quantity'] }} x {{ $line['name'] }}</div>
        @foreach ($line['modifiers'] as $modifier) <div class="ps-3 text-muted">{{ $modifier['name'] }}</div> @endforeach
        @foreach ($line['components'] as $part)
            <div class="ps-3">{{ $part['quantity'] }} x {{ $part['name'] }}@if ($part['modifiers'])<span class="text-muted">: {{ implode(', ', array_column($part['modifiers'], 'name')) }}</span>@endif</div>
        @endforeach
        @if ($line['notes']) <div class="ps-3 text-warning fw-medium">{{ $line['notes'] }}</div> @endif
    </div>
@endforeach
@if ($online->notes) <div class="alert alert-warning p-2 mb-2 fw-medium">{{ $online->notes }}</div> @endif
<div class="text-muted"><i class="ri-phone-line me-1"></i>{{ $online->customer_phone }}</div>
@if ($online->isDelivery()) <div class="text-muted"><i class="ri-map-pin-line me-1"></i>{{ $online->address() }}</div> @endif
