@props(['label' => null, 'model', 'required' => false, 'hint' => null, 'col' => null, 'rows' => 2])
<x-ui.field :$label :$model :$required :$hint :$col>
    <textarea id="f-{{ str_replace('.', '-', $model) }}" wire:model="{{ $model }}" rows="{{ $rows }}" {{ $attributes->class(['form-control', 'is-invalid' => $errors->has($model)]) }}></textarea>
</x-ui.field>
