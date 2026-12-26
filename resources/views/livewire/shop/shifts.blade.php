<?php

use App\Models\Shift;
use App\Services\ShiftService;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Title('Shifts')] class extends Component
{
    use WithPagination;

    public function with(ShiftService $service): array
    {
        $shifts = Shift::with(['till', 'opener', 'closer'])->withSum('payments', 'amount')->withSum('refunds', 'amount')->latest('opened_at')->latest('id')->paginate(20);

        return ['shifts' => $shifts, 'expected' => $shifts->getCollection()->mapWithKeys(fn (Shift $shift) => [$shift->id => $shift->expected_cash ?? $service->expectedCash($shift)])];
    }

    public function report(int $id, ShiftService $service): array
    {
        return $service->report(Shift::findOrFail($id));
    }
}; ?>

<div x-data="printPreview">
    <x-ui.header title="Shifts" parent="Service" />
    <x-ui.table title="Shifts and Z reports" :rows="$shifts" empty="No shift has been opened yet.">
        <x-slot:head><th>Till</th><th>Opened</th><th>Closed</th><th class="text-end">Taken</th><th class="text-end">Refunded</th><th class="text-end">Expected cash</th><th class="text-end">Counted</th><th class="text-end">Difference</th><th></th></x-slot:head>
        @foreach ($shifts as $shift)
            @php($difference = $shift->actual_cash === null ? null : bcsub($shift->actual_cash, $expected[$shift->id], 2))
            <tr wire:key="{{ $shift->id }}">
                <td class="fw-medium">{{ $shift->till->name }}</td>
                <td>{{ local_time($shift->opened_at) }}<div class="text-muted fs-12">{{ $shift->opener->name }}</div></td>
                <td>@if ($shift->closed_at) {{ local_time($shift->closed_at) }}<div class="text-muted fs-12">{{ $shift->closer->name }}</div> @else <x-ui.badge color="success">Open</x-ui.badge> @endif</td>
                <td class="text-end">{{ money((string) ($shift->payments_sum_amount ?? '0')) }}</td>
                <td class="text-end">{{ money((string) ($shift->refunds_sum_amount ?? '0')) }}</td>
                <td class="text-end">{{ money($expected[$shift->id]) }}</td>
                <td class="text-end">{{ $shift->actual_cash === null ? '-' : money($shift->actual_cash) }}</td>
                <td class="text-end {{ $difference !== null && bccomp($difference, '0', 2) !== 0 ? 'text-danger fw-medium' : '' }}">{{ $difference === null ? '-' : money($difference) }}</td>
                <td class="text-end"><button type="button" class="btn btn-sm btn-light-primary" x-on:click="show('shift', await $wire.report({{ $shift->id }}))">{{ $shift->closed_at ? 'Z report' : 'X report' }}</button></td>
            </tr>
        @endforeach
    </x-ui.table>
    <x-print-preview />
</div>
