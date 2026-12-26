@props(['heading', 'logo' => null])
<div>
    <div class="mb-5 text-center">
        @if ($logo)
            <img src="{{ $logo }}" alt="" height="56" class="mb-4">
        @endif
        <h4 class="fw-normal">Welcome to <span class="fw-bold text-primary">{{ $heading }}</span></h4>
        <p class="text-muted mb-0">Enter your details to log in.</p>
    </div>
    <form wire:submit="login" class="form-custom mt-10">
        <div class="mb-5">
            <label class="form-label" for="email">Email<span class="text-danger ms-1">*</span></label>
            <input type="email" id="email" wire:model="email" autocomplete="username" autofocus required
                @class(['form-control', 'is-invalid' => $errors->has('email')])>
            @error('email') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
        </div>
        <div class="mb-5">
            <label class="form-label" for="password">Password<span class="text-danger ms-1">*</span></label>
            <div class="input-group">
                <input type="password" id="password" wire:model="password" autocomplete="current-password" required class="form-control">
                <button type="button" class="input-group-text bg-transparent toggle-password" aria-label="Show password">
                    <i class="ri-eye-off-line text-muted toggle-icon"></i>
                </button>
            </div>
            @error('password') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
        </div>
        <div class="form-check form-check-sm d-flex align-items-center gap-2 mb-5">
            <input class="form-check-input" type="checkbox" id="remember" wire:model="remember">
            <label class="form-check-label" for="remember">Remember me</label>
        </div>
        <button type="submit" class="btn btn-primary rounded-2 w-100" wire:loading.attr="disabled">
            <span wire:loading.remove wire:target="login">Log in</span>
            <span wire:loading wire:target="login">Please wait...</span>
        </button>
    </form>
</div>
