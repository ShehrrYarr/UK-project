@props(['label' => null, 'model', 'required' => false, 'hint' => null, 'col' => null, 'live' => false])
<x-ui.field :$label :$model :$required :$hint :$col>
    <div wire:ignore x-data="datepicker($wire.entangle('{{ $model }}'){{ $live ? '.live' : '' }})">
        <input type="text" x-ref="input" id="f-{{ str_replace('.', '-', $model) }}" class="form-control" placeholder="dd/mm/yyyy" autocomplete="off" readonly>
    </div>
</x-ui.field>
