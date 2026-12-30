<?php

use App\Livewire\Concerns\ManagesTeam;
use App\Models\{Announcement, Shop};
use App\Services\Team\{News, TeamAccess};
use App\Tenancy\TenantContext;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Used in two places: at head office for all branches, and inside a shop for that shop. */
new #[Title('Announcements')] class extends Component
{
    use ManagesTeam, WithPagination;

    public ?int $editing = null;

    /** @var array<string, string> */
    public array $form = ['shop_id' => '', 'title' => '', 'body' => ''];

    public function with(News $news, TenantContext $context): array
    {
        $rows = $news->mine($this->me())->when($context->shopId(), fn ($query, $id) => $query->forShops([$id]))->paginate(15);

        return ['rows' => $rows, 'audience' => $news->audience($rows->getCollection()), 'shopId' => $context->shopId(), 'shops' => Shop::orderBy('name')->pluck('name', 'id')];
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form');
        if ($id) {
            $row = app(News::class)->find($this->me(), $id);
            $this->form = ['shop_id' => (string) $row->shop_id, 'title' => $row->title, 'body' => $row->body];
        }
        $this->openModal('announcement');
    }

    public function save(News $news, TeamAccess $access, TenantContext $context): void
    {
        $this->validate(['form.title' => 'required|string|max:120', 'form.body' => 'required|string|max:5000', 'form.shop_id' => 'nullable|integer'], [], ['form.title' => 'title', 'form.body' => 'text']);
        $this->attempt(function () use ($news, $access, $context) {
            $shopId = $context->shopId() ?? (int) $this->form['shop_id'];
            $this->editing ? $news->change($news->find($this->me(), $this->editing), $this->form['title'], $this->form['body'])
                : $news->write($this->me(), $shopId ? $access->shop($this->me(), $shopId) : null, $this->form['title'], $this->form['body']);
        }, $this->editing ? 'Saved.' : 'Sent. Employees see it in the app.', 'announcement');
    }

    public function delete(int $id, News $news): void
    {
        $this->attempt(fn () => $news->find($this->me(), $id)->delete(), 'Deleted.');
    }
}; ?>

<div>
    <x-ui.header title="Announcements" parent="Team">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New announcement</button>
    </x-ui.header>
    <x-ui.table title="Announcements" :rows="$rows" empty="Nothing has been announced yet.">
        <x-slot:head><th>Title</th><th>For</th><th>Written by</th><th>Read by</th><th></th></x-slot:head>
        @foreach ($rows as $row)
            <tr wire:key="{{ $row->id }}">
                <td class="text-wrap"><div class="fw-medium">{{ $row->title }}</div><div class="text-muted">{{ Str::limit($row->body, 140) }}</div></td>
                <td>{{ $row->shop?->name ?? 'All branches' }}</td>
                <td>{{ $row->user->name }}<div class="text-muted fs-12">{{ local_time($row->created_at) }}</div></td>
                <td>{{ $row->readers }} of {{ $audience[$row->id] }}</td>
                <td class="text-end">
                    @if (! $shopId || $row->shop_id)
                        <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $row->id }})" />
                        <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Employees can no longer read it.', () => $wire.delete({{ $row->id }}), { button: 'Delete' })" />
                    @endif
                </td>
            </tr>
        @endforeach
    </x-ui.table>
    <x-ui.modal id="announcement" :title="$editing ? 'Edit announcement' : 'New announcement'" submit="save" :button="$editing ? 'Save' : 'Send'">
        @if (! $shopId && ! $editing) <x-ui.select label="For" model="form.shop_id" :options="$shops" placeholder="All branches" /> @endif
        <x-ui.input label="Title" model="form.title" maxlength="120" required />
        <x-ui.textarea label="Text" model="form.body" rows="6" required />
    </x-ui.modal>
</div>
