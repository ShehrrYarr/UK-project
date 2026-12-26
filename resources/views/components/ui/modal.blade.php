@props(['id', 'title', 'submit' => null, 'size' => null, 'button' => 'Save', 'footer' => null])
<div class="modal fade" id="{{ $id }}" tabindex="-1" aria-labelledby="{{ $id }}-title" aria-hidden="true" wire:ignore.self>
    <div class="modal-dialog modal-dialog-scrollable {{ $size ? 'modal-'.$size : '' }}">
        <{{ $submit ? 'form' : 'div' }} class="modal-content" @if ($submit) wire:submit="{{ $submit }}" @endif>
            <div class="modal-header">
                <h5 class="modal-title" id="{{ $id }}-title">{{ $title }}</h5>
                <button type="button" class="close btn btn-text-primary icon-btn-sm" data-bs-dismiss="modal" aria-label="Close">
                    <i class="ri-close-large-line fw-semibold"></i>
                </button>
            </div>
            <div class="modal-body">{{ $slot }}</div>
            <div class="modal-footer">
                @if ($footer)
                    {{ $footer }}
                @else
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ $submit ? 'Cancel' : 'Close' }}</button>
                    @if ($submit)
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="{{ Str::before($submit, '(') }}">{{ $button }}</button>
                    @endif
                @endif
            </div>
        </{{ $submit ? 'form' : 'div' }}>
    </div>
</div>
