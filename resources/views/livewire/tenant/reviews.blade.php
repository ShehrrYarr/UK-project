<?php

use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\Review;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Reviews')] class extends Component
{
    use InteractsWithUi, WithTable;

    #[Url(except: '')]
    public string $rating = '';

    public function updatedRating(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $all = Review::selectRaw('count(*) as total, coalesce(avg(rating), 0) as average, coalesce(sum(is_shown), 0) as shown, coalesce(sum(rating <= 2), 0) as low')->toBase()->first();

        return [
            'all' => $all,
            'reviews' => Review::with(['shop', 'onlineOrder.order'])->when($this->rating !== '', fn ($q) => $q->where('rating', (int) $this->rating))
                ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $this->searchTerm())->orWhere('comment', 'like', $this->searchTerm())))
                ->latest()->paginate(20),
        ];
    }

    public function toggle(int $id): void
    {
        $review = Review::findOrFail($id);
        $review->update(['is_shown' => ! $review->is_shown]);
        $this->toast($review->is_shown ? 'Shown on your storefront.' : 'No longer shown.');
    }
}; ?>

<div>
    <x-ui.header title="Reviews" parent="Online customers" />
    <div class="row">
        <x-ui.stat icon="ri-star-line" color="warning" label="Average rating" :value="$all->total ? number_format((float) $all->average, 1).' out of 5' : '-'" />
        <x-ui.stat icon="ri-chat-3-line" label="Reviews" :value="$all->total" />
        <x-ui.stat icon="ri-eye-line" color="success" label="Shown on your storefront" :value="$all->shown" hint="The newest 6 appear" />
        <x-ui.stat icon="ri-emotion-unhappy-line" color="danger" label="1 or 2 stars" :value="$all->low" />
    </div>
    <x-ui.table title="What customers said" :rows="$reviews" search="Search reviews" empty="No reviews here. Customers can rate an order once they have it.">
        <x-slot:filters>
            <select class="form-select form-select-sm w-auto" wire:model.live="rating" aria-label="Stars">
                <option value="">All ratings</option>
                @foreach (range(5, 1) as $stars) <option value="{{ $stars }}">{{ $stars }} {{ Str::plural('star', $stars) }}</option> @endforeach
            </select>
        </x-slot:filters>
        <x-slot:head><th>Date</th><th>Customer</th><th>Shop</th><th>Order</th><th>Rating</th><th>Comment</th><th>On storefront</th></x-slot:head>
        @foreach ($reviews as $review)
            <tr wire:key="{{ $review->id }}">
                <td>{{ local_time($review->created_at, 'd/m/Y') }}</td>
                <td class="fw-medium">{{ $review->name }}</td>
                <td>{{ $review->shop->name }}</td>
                <td>{{ $review->onlineOrder->order?->order_no }}</td>
                <td><span class="text-warning" aria-label="{{ $review->rating }} out of 5">{{ str_repeat('★', $review->rating) }}{{ str_repeat('☆', 5 - $review->rating) }}</span></td>
                <td class="text-wrap" style="min-width: 16rem">{{ $review->comment ?? '-' }}</td>
                <td><div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" @checked($review->is_shown) wire:click="toggle({{ $review->id }})" aria-label="Show the review by {{ $review->name }}"></div></td>
            </tr>
        @endforeach
    </x-ui.table>
    <p class="text-muted">Your storefront always says how many reviews you have in total and their average, including the ones you do not show. UK consumer law does not allow a choice of reviews that gives a misleading picture.</p>
</div>
