<?php

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Choose a shop')] class extends Component
{
    public function with(): array
    {
        return ['shops' => Auth::guard('web')->user()->accessibleShops()];
    }
}; ?>

<div>
    <x-ui.header title="Choose a shop" />
    <div class="row">
        @forelse ($shops as $shop)
            <div class="col-sm-6 col-xl-4" wire:key="{{ $shop->id }}">
                <a href="{{ route('shop.home', ['shop' => $shop->id]) }}" class="card card-body text-body">
                    <h5 class="mb-1"><i class="ri-store-2-line me-2 text-primary"></i>{{ $shop->name }}</h5>
                    <span class="text-muted">{{ $shop->postcode ?? $shop->code }}</span>
                </a>
            </div>
        @empty
            <div class="col-12"><div class="alert alert-warning">You are not assigned to an active shop yet. Ask your Super Admin to add you to one.</div></div>
        @endforelse
    </div>
</div>
