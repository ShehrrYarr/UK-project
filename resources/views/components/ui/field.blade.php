@props(['label' => null, 'model', 'for' => null, 'required' => false, 'hint' => null, 'col' => null])
<div class="{{ $col ?? 'mb-4' }}">
    @if ($label)
        <label class="form-label" for="{{ $for ?? 'f-'.str_replace('.', '-', $model) }}">{{ $label }}@if ($required)<span class="text-danger ms-1">*</span>@endif</label>
    @endif
    {{ $slot }}
    @if ($hint)
        <div class="form-text">{{ $hint }}</div>
    @endif
    @error($model) <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
</div>
