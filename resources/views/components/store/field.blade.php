{{-- A field in a form that is sent the ordinary way, such as the account pages. --}}
@props(['label', 'name', 'type' => 'text', 'value' => '', 'bag' => 'default', 'hint' => null])
@php($error = $errors->getBag($bag)->first($name))
@php($id = "{$bag}-{$name}")
<label class="field">
    <span>{{ $label }}</span>
    <input type="{{ $type }}" name="{{ $name }}" @if ($type !== 'password') value="{{ $error || $bag === 'default' ? old($name, $value) : $value }}" @endif {{ $attributes->merge(['maxlength' => 255]) }}
        @if ($error) aria-invalid="true" @endif @if ($error || $hint) aria-describedby="{{ $id }}" @endif>
    @if ($error) <span class="form-error" id="{{ $id }}">{{ $error }}</span> @elseif ($hint) <small class="hint" id="{{ $id }}">{{ $hint }}</small> @endif
</label>
