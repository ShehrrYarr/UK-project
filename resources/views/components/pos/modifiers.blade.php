@props(['item', 'target'])
{{-- Option groups for one item. $item and $target are JavaScript expressions. --}}
<template x-for="group in groupsOf({{ $item }})" x-bind:key="group.id">
    <div class="mb-4">
        <div class="fw-medium mb-2"><span x-text="group.name"></span>
            <span class="text-muted fs-12 fw-normal" x-text="[group.min ? `choose at least ${group.min}` : 'optional', group.max ? `up to ${group.max}` : ''].filter(Boolean).join(', ')"></span></div>
        <div class="d-flex flex-wrap gap-2">
            <template x-for="modifier in group.modifiers" x-bind:key="modifier.id">
                <button type="button" class="btn" x-bind:class="{{ $target }}.modifiers.includes(modifier.id) ? 'btn-primary' : 'btn-light'" x-bind:aria-pressed="{{ $target }}.modifiers.includes(modifier.id)" x-on:click="toggle({{ $target }}, group, modifier)">
                    <span x-text="modifier.name"></span><span x-show="modifier.price" x-text="` +${money(modifier.price)}`"></span>
                </button>
            </template>
        </div>
    </div>
</template>
