@props(['icon', 'label', 'value', 'color' => 'primary', 'hint' => null, 'col' => 'col-sm-6 col-xl-3'])
<div class="{{ $col }}">
    <div class="card card-h-100 overflow-hidden">
        <div class="card-body p-4">
            <div class="hstack gap-3 mb-3">
                <div class="bg-{{ $color }}-subtle text-{{ $color }} avatar avatar-item rounded-2"><i class="{{ $icon }} fs-16 fw-medium"></i></div>
                <h6 class="mb-0 fs-13">{{ $label }}</h6>
            </div>
            <h4 class="fw-semibold fs-5 mb-0">{{ $value }}</h4>
            @if ($hint) <div class="text-muted fs-12 mt-1">{{ $hint }}</div> @endif
        </div>
    </div>
</div>
