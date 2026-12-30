@props(['kind', 'id', 'can'])
@if ($can)
    <button type="button" class="btn btn-sm btn-light-success" wire:click="approveRequest('{{ $kind }}', {{ $id }})" wire:loading.attr="disabled">Approve</button>
    <button type="button" class="btn btn-sm btn-light-danger" wire:click="askWhy('{{ $kind }}', {{ $id }})">Reject</button>
@else
    <span class="text-muted">For the Super Admin</span>
@endif
