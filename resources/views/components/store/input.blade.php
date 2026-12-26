{{-- A checkout field. Errors and values live in the checkout component. --}}
@props(['label', 'name', 'type' => 'text', 'optional' => false])
<label class="field">
    <span>{{ $label }} @if ($optional) <small>Optional</small> @endif</span>
    <input type="{{ $type }}" name="{{ $name }}" x-model="form.{{ $name }}" {{ $attributes->merge(['maxlength' => 255]) }} @required(! $optional)
        x-bind:aria-invalid="Boolean(errors.{{ $name }})" aria-describedby="e-{{ $name }}" x-on:input="delete errors.{{ $name }}">
    <span class="form-error" id="e-{{ $name }}" x-show="errors.{{ $name }}" x-text="errors.{{ $name }}" x-cloak></span>
</label>
