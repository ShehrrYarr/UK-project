@props(['label' => null, 'model', 'options' => [], 'multiple' => false, 'required' => false, 'hint' => null, 'col' => null, 'live' => false])
@php($list = collect($options)->map(fn ($text, $value) => ['value' => $value, 'label' => $text])->values())
<x-ui.field :$label :$model :$required :$hint :$col>
    <div wire:ignore wire:key="{{ $model }}-{{ md5($list) }}" x-data="choices($wire.entangle('{{ $model }}'){{ $live ? '.live' : '' }}, @js($list), @js($multiple))">
        <select x-ref="select" id="f-{{ str_replace('.', '-', $model) }}" class="form-select" @if ($multiple) multiple @endif></select>
    </div>
</x-ui.field>
