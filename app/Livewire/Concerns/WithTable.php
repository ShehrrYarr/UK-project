<?php

namespace App\Livewire\Concerns;

use Livewire\Attributes\Url;
use Livewire\WithPagination;

/** Search and pagination for list pages. */
trait WithTable
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** A LIKE pattern with the user's own wildcards escaped. */
    protected function searchTerm(): string
    {
        return '%'.addcslashes(trim($this->search), '%_\\').'%';
    }
}
