<?php

use App\Livewire\Concerns\ManagesTeam;
use App\Models\LeaveRequest;
use App\Models\PlannedShift;
use App\Services\Team\Roster;
use App\Services\Team\TeamAccess;
use App\Support\Week;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Title('Weekly plan')] class extends Component
{
    use ManagesTeam;

    #[Url(except: '')]
    public string $week = '';

    public ?int $editing = null;

    /** @var array<string, string> */
    public array $form = ['user_id' => '', 'date' => '', 'start' => '', 'end' => '', 'note' => ''];

    public function with(Roster $roster, TeamAccess $access): array
    {
        $week = $this->current();
        $shifts = $roster->inWeek($this->shop(), $week)->with(['user', 'attendances'])->orderBy('starts_at')->get();
        $people = $access->staffOf($this->shop())->get();

        return [
            'weekOf' => $week, 'people' => $people->merge($shifts->pluck('user'))->unique('id')->sortBy('name'), 'staff' => $people->pluck('name', 'id'), 'roster' => $roster,
            'shifts' => $shifts->groupBy(fn (PlannedShift $shift) => "{$shift->user_id}|{$shift->work_date->toDateString()}"), 'all' => $shifts, 'drafts' => $shifts->whereNull('published_at')->count(),
            'leave' => $roster->leaveDays($people->modelKeys(), $week->from(), $week->to()),
        ];
    }

    public function add(string $userId = '', string $date = ''): void
    {
        $this->editing = null;
        // Most shifts are like the last one.
        $this->form = ['user_id' => $userId, 'date' => $date ?: (in_array(Week::today(), $this->current()->days(), true) ? Week::today() : $this->current()->from()), 'start' => $this->form['start'] ?: '10:00', 'end' => $this->form['end'] ?: '18:00', 'note' => ''];
        $this->openModal('shift');
    }

    public function edit(int $id): void
    {
        $shift = PlannedShift::findOrFail($id);
        $this->editing = $id;
        $this->form = ['user_id' => (string) $shift->user_id, 'date' => $shift->work_date->toDateString(), 'start' => local_time($shift->starts_at, 'H:i'), 'end' => local_time($shift->ends_at, 'H:i'), 'note' => (string) $shift->note];
        $this->openModal('shift');
    }

    public function save(Roster $roster): void
    {
        $this->validate(['form.user_id' => 'required|integer', 'form.date' => 'required|date_format:Y-m-d', 'form.start' => 'required|date_format:H:i', 'form.end' => 'required|date_format:H:i|different:form.start', 'form.note' => 'nullable|string|max:200'],
            [], ['form.user_id' => 'person', 'form.date' => 'day', 'form.start' => 'start', 'form.end' => 'end', 'form.note' => 'note']);
        $this->attempt(fn () => $roster->save($this->shop(), $this->form, $this->editing ? PlannedShift::findOrFail($this->editing) : null), 'Shift saved.', 'shift');
    }

    public function delete(Roster $roster): void
    {
        $this->attempt(fn () => $roster->delete(PlannedShift::findOrFail($this->editing)), 'Shift removed.', 'shift');
    }

    public function publish(Roster $roster): void
    {
        $roster->publish($this->shop(), $this->current());
        $this->toast('Employees can see this week now.');
    }

    public function copyLastWeek(Roster $roster): void
    {
        [$copied, $skipped] = $roster->copy($this->shop(), $this->current()->shift(-1), $this->current());
        $left = collect($skipped)->map(fn (array $row) => $row['message'].' ('.date('D j', strtotime($row['date'])).')')->unique()->join(' ');
        $this->toast(trim("{$copied} shifts copied. {$left}"), $left === '' ? 'success' : 'warning');
    }

    private function current(): Week
    {
        return Week::of(preg_match('/^\d{4}-\d\d-\d\d$/', $this->week) && strtotime($this->week) ? $this->week : null);
    }
}; ?>

<div>
    <x-ui.header title="Weekly plan" parent="Team">
        <button type="button" class="btn btn-light" x-data x-on:click="$confirm('Shifts that are already in this week stay. The copies are a draft until you publish them.', () => $wire.copyLastWeek(), { title: 'Copy the week before?', button: 'Copy', icon: 'question' })"><i class="ri-file-copy-line me-1"></i>Copy the week before</button>
        <button type="button" class="btn btn-primary" wire:click="add"><i class="ri-add-line me-1"></i>New shift</button>
    </x-ui.header>
    @if ($drafts)
        <div class="alert alert-warning hstack flex-wrap justify-content-between gap-2">
            <span>{{ $drafts }} {{ $drafts === 1 ? 'shift is' : 'shifts are' }} still a draft. Employees do not see {{ $drafts === 1 ? 'it' : 'them' }} yet.</span>
            <button type="button" class="btn btn-sm btn-warning" wire:click="publish" wire:loading.attr="disabled">Publish this week</button>
        </div>
    @endif
    <x-ui.table title="Shifts" :rows="$people" empty="Nobody works at this branch yet.">
        <x-slot:filters><x-team.week :week="$weekOf" /></x-slot:filters>
        <x-slot:head><th>Name</th>@foreach ($weekOf->days() as $day)<th class="px-1 {{ $day === Week::today() ? 'text-primary' : '' }}">{{ date('D j M', strtotime($day)) }}</th>@endforeach<th class="text-end">Hours</th></x-slot:head>
        @foreach ($people as $user)
            <tr wire:key="person-{{ $user->id }}">
                <td class="fw-medium">{{ $user->name }}<div class="text-muted fs-12 fw-normal">{{ $user->role->label() }}</div></td>
                @foreach ($weekOf->days() as $day)
                    @php($type = $leave["{$user->id}|{$day}"] ?? null)
                    <td class="align-top px-1" style="min-width: 104px">
                        @if ($type) <x-ui.badge color="info" class="d-block mb-1">{{ LeaveRequest::TYPES[$type] }}</x-ui.badge> @endif
                        @foreach ($shifts->get("{$user->id}|{$day}", []) as $shift)
                            @php($status = $shift->published_at ? $roster->status($shift, $type !== null) : 'draft')
                            <button type="button" wire:key="shift-{{ $shift->id }}" wire:click="edit({{ $shift->id }})" title="{{ $shift->note }}"
                                class="btn btn-sm px-2 w-100 mb-1 text-start {{ ['draft' => 'btn-outline-warning', 'absent' => 'btn-light-danger', 'late' => 'btn-light-warning', 'done' => 'btn-light-success', 'working' => 'btn-light-success'][$status] ?? 'btn-light-primary' }}">
                                {{ local_time($shift->starts_at, 'H:i') }} - {{ local_time($shift->ends_at, 'H:i') }}@if ($shift->note) <i class="ri-chat-3-line"></i>@endif
                                @if (in_array($status, ['draft', 'absent', 'late'], true)) <span class="d-block fs-12">{{ ucfirst($status) }}</span> @endif
                            </button>
                        @endforeach
                        @if (! $type && $staff->has($user->id)) <button type="button" class="btn btn-sm btn-text-primary d-block p-0 px-1" wire:click="add('{{ $user->id }}', '{{ $day }}')" aria-label="New shift for {{ $user->name }} on {{ $day }}"><i class="ri-add-line"></i></button> @endif
                    </td>
                @endforeach
                <td class="text-end fw-medium">{{ Week::hours($all->where('user_id', $user->id)->sum(fn ($shift) => $shift->minutes())) }}</td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="shift" :title="$editing ? 'Edit shift' : 'New shift'" submit="save">
        <x-ui.select label="Who" model="form.user_id" :options="$staff" placeholder="Choose" required />
        <x-ui.input label="Day" model="form.date" type="date" required />
        <div class="row">
            <x-ui.input col="col-6 mb-4" label="From" model="form.start" type="time" required />
            <x-ui.input col="col-6 mb-4" label="To" model="form.end" type="time" hint="Earlier than the start means the next day." required />
        </div>
        <x-ui.input label="Note" model="form.note" placeholder="Opening the shop" />
        @if ($editing) <button type="button" class="btn btn-light-danger" wire:click="delete">Remove this shift</button> @endif
    </x-ui.modal>
</div>
