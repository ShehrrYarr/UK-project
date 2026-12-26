<?php

namespace App\Livewire\Concerns;

/** Drives Herozi's SweetAlert2 toasts and Bootstrap modals from Livewire components. */
trait InteractsWithUi
{
    protected function toast(string $message, string $type = 'success'): void
    {
        $this->dispatch('toast', message: $message, type: $type);
    }

    protected function openModal(string $id): void
    {
        $this->resetErrorBag();
        $this->dispatch('open-modal', id: $id);
    }

    protected function closeModal(string $id): void
    {
        $this->dispatch('close-modal', id: $id);
    }
}
