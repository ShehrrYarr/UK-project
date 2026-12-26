@props(['label', 'model', 'hint' => null, 'live' => false])
<div class="mb-4">
    <div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" role="switch" id="f-{{ str_replace('.', '-', $model) }}" {{ $live ? 'wire:model.live' : 'wire:model' }}="{{ $model }}">
        <label class="form-check-label" for="f-{{ str_replace('.', '-', $model) }}">{{ $label }}</label>
    </div>
    @if ($hint) <div class="form-text">{{ $hint }}</div> @endif
    @error($model) <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
</div>
