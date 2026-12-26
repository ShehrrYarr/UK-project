@props(['label' => null, 'model', 'required' => false, 'hint' => null, 'col' => null])
<x-ui.field :$label :$model :$required :$hint :$col>
    <textarea id="f-{{ str_replace('.', '-', $model) }}" wire:model="{{ $model }}" rows="2" {{ $attributes->class(['form-control', 'is-invalid' => $errors->has($model)]) }}></textarea>
</x-ui.field>
