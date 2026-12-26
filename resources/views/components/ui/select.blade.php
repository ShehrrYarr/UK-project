@props(['label' => null, 'model', 'options' => [], 'placeholder' => null, 'required' => false, 'hint' => null, 'col' => null, 'live' => false])
<x-ui.field :$label :$model :$required :$hint :$col>
    <select id="f-{{ str_replace('.', '-', $model) }}" {{ $live ? 'wire:model.live' : 'wire:model' }}="{{ $model }}" {{ $attributes->class(['form-select', 'is-invalid' => $errors->has($model)]) }}>
        @if ($placeholder !== null)
            <option value="">{{ $placeholder }}</option>
        @endif
        @foreach ($options as $value => $text)
            <option value="{{ $value }}">{{ $text }}</option>
        @endforeach
    </select>
</x-ui.field>
