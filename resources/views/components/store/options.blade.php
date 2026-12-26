{{-- Modifier groups of one dish. $item and $target are Alpine expressions. --}}
@props(['item', 'target'])
<template x-for="group in groupsOf({{ $item }})" x-bind:key="group.id">
    <fieldset class="options">
        <legend><span x-text="group.name"></span> <small x-text="groupHint(group)" x-bind:class="group.min && 'needed'"></small></legend>
        <template x-for="modifier in group.modifiers" x-bind:key="modifier.id">
            <button type="button" class="option" x-on:click="toggle({{ $target }}, group, modifier)" x-bind:aria-pressed="{{ $target }}.modifiers.includes(modifier.id)">
                <i class="tick" x-bind:class="group.max === 1 && 'round'"></i><span x-text="modifier.name"></span><span class="extra" x-show="modifier.price" x-text="`+${money(modifier.price)}`"></span>
            </button>
        </template>
    </fieldset>
</template>
