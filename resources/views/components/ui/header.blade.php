@props(['title', 'parent' => null])
<div class="hstack flex-wrap gap-3 mb-4">
    <div class="flex-grow-1">
        <h4 class="mb-1 fw-semibold">{{ $title }}</h4>
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb breadcrumb-arrow mb-0">
                @if ($parent)
                    <li class="breadcrumb-item">{{ $parent }}</li>
                @endif
                <li class="breadcrumb-item active" aria-current="page">{{ $title }}</li>
            </ol>
        </nav>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center flex-shrink-0">{{ $slot }}</div>
</div>
