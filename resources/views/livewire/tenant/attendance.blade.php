<?php

use App\Services\Team\TeamOverview;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Attendance')] class extends Component
{
    public function with(TeamOverview $overview): array
    {
        $rows = $overview->today(Auth::guard('web')->user()->accessibleShops());

        return ['rows' => $rows, 'sum' => fn (string ...$keys) => $rows->sum(fn (array $row) => array_sum(array_intersect_key($row['counts'], array_flip($keys))))];
    }
}; ?>

<div wire:poll.60s>
    <x-ui.header title="Attendance" parent="Team" />
    <div class="row">
        <x-ui.stat col="col-6 col-xl-3" icon="ri-user-follow-line" color="success" label="At work now" :value="$sum('working', 'on_break')" />
        <x-ui.stat col="col-6 col-xl-3" icon="ri-time-line" color="warning" label="Late" :value="$sum('late')" />
        <x-ui.stat col="col-6 col-xl-3" icon="ri-user-unfollow-line" color="danger" label="Absent" :value="$sum('absent')" />
        <x-ui.stat col="col-6 col-xl-3" icon="ri-checkbox-circle-line" label="Waiting for you" :value="$sum('to_check', 'requests')" />
    </div>
    <x-ui.table title="Branches today" :rows="$rows" empty="There is no open branch yet.">
        <x-slot:head><th>Branch</th><th class="text-end">At work</th><th class="text-end">On a break</th><th class="text-end">Late</th><th class="text-end">Absent</th><th class="text-end">Coming</th><th class="text-end">To check</th><th class="text-end">Requests</th></x-slot:head>
        @foreach ($rows as $row)
            @php($to = fn (string $tab = 'today') => route('shop.attendance', ['shop' => $row['shop']->id] + ($tab === 'today' ? [] : ['tab' => $tab])))
            <tr wire:key="{{ $row['shop']->id }}">
                <td class="fw-medium"><a href="{{ $to() }}" wire:navigate>{{ $row['shop']->name }}</a></td>
                @foreach (['working' => 'success', 'on_break' => 'info', 'late' => 'warning', 'absent' => 'danger', 'coming' => null] as $key => $color)
                    <td class="text-end {{ $color && $row['counts'][$key] ? "text-{$color} fw-medium" : '' }}">{{ $row['counts'][$key] }}</td>
                @endforeach
                <td class="text-end"><a href="{{ $to() }}" wire:navigate>{{ $row['counts']['to_check'] }}</a></td>
                <td class="text-end"><a href="{{ $to('requests') }}" wire:navigate>{{ $row['counts']['requests'] }}</a></td>
            </tr>
        @endforeach
    </x-ui.table>
</div>
