@props(['label' => null, 'model', 'type' => 'text', 'required' => false, 'hint' => null, 'prefix' => null, 'suffix' => null, 'col' => null, 'live' => false])
<x-ui.field :$label :$model :$required :$hint :$col>
    @if ($prefix || $suffix) <div class="input-group"> @endif
    @if ($prefix) <span class="input-group-text">{{ $prefix }}</span> @endif
    <input type="{{ $type }}" id="f-{{ str_replace('.', '-', $model) }}" {{ $live ? 'wire:model.live.debounce.300ms' : 'wire:model' }}="{{ $model }}"
        {{ $attributes->class(['form-control', 'is-invalid' => $errors->has($model)]) }}>
    @if ($suffix) <span class="input-group-text">{{ $suffix }}</span> @endif
    @if ($prefix || $suffix) </div> @endif
</x-ui.field>
