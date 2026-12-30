<?php

use App\Livewire\Concerns\ManagesTeam;
use App\Models\{Attendance, AttendanceChange, AttendanceCorrection, AttendanceSite, LeaveRequest, User};
use App\Services\Team\{StaffRequests, TeamAccess, TeamOverview, Timesheets};
use App\Support\Week;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Attendance')] class extends Component
{
    use ManagesTeam;

    #[Url(except: 'today')]
    public string $tab = 'today';

    #[Url(except: '')]
    public string $week = '';

    /** Whose single times are shown under the week. */
    public ?int $person = null;

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = ['user_id' => '', 'clock_in' => '', 'clock_out' => '', 'break_minutes' => '0', 'reason' => ''];

    /** What is being rejected: attendance, time or leave. */
    public string $rejecting = '';

    public string $reason = '';

    public ?int $history = null;

    public function with(TeamAccess $access, TeamOverview $overview, Timesheets $timesheets, StaffRequests $requests): array
    {
        $shops = new Collection([$this->shop()]);
        $today = $overview->today($shops)[0];
        $week = Week::of($this->validWeek());
        $data = ['today' => $today, 'weekOf' => $week, 'access' => $access, 'viewer' => $this->me(), 'staff' => $access->staffOf($this->shop())->pluck('name', 'id'),
            'hasPosition' => AttendanceSite::of($this->shop())->position() !== null,
            'changes' => $this->history ? AttendanceChange::with('user')->where('attendance_id', $this->history)->oldest('id')->get() : collect()];

        return $data + match ($this->tab) {
            'hours' => ['people' => $timesheets->week($this->me(), $this->shop(), $week),
                'entries' => $this->person ? $timesheets->entries($this->shop(), $week->from(), $week->to())->where('user_id', $this->person)->get() : collect()],
            'requests' => ['waiting' => $requests->waiting($shops),
                'leave' => LeaveRequest::with(['user', 'decider'])->where('state', LeaveRequest::APPROVED)->where('to_date', '>=', Week::today())->whereIn('user_id', $access->staffIds($shops))->orderBy('from_date')->get()],
            default => ['toCheck' => Attendance::with(['user', 'shop', 'breaks', 'plannedShift'])->toCheck()->oldest('clock_in')->limit(100)->get()],
        };
    }

    public function updatedWeek(): void
    {
        $this->person = null;
    }

    public function showPerson(int $id): void
    {
        $this->person = $this->person === $id ? null : $id;
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form');
        if ($id) {
            $row = Attendance::with('breaks')->findOrFail($id);
            $this->form = ['user_id' => $row->user_id, 'clock_in' => local_time($row->clock_in, 'Y-m-d\TH:i'), 'clock_out' => $row->clock_out && ! in_array('auto_closed', $row->needs_check ? $row->flags ?? [] : [], true) ? local_time($row->clock_out, 'Y-m-d\TH:i') : '',
                'break_minutes' => (string) $row->breakMinutes(), 'reason' => ''];
        }
        $this->openModal('time');
    }

    public function save(Timesheets $timesheets, TeamAccess $access): void
    {
        $row = $this->editing ? Attendance::findOrFail($this->editing) : null;
        $this->validate([
            'form.user_id' => 'required|integer', 'form.clock_in' => 'required|date_format:Y-m-d\TH:i', 'form.clock_out' => ($row && $row->clock_out === null ? 'nullable' : 'required').'|date_format:Y-m-d\TH:i',
            'form.break_minutes' => 'nullable|integer|between:0,1440', 'form.reason' => 'required|string|max:255',
        ], [], ['form.user_id' => 'person', 'form.clock_in' => 'start', 'form.clock_out' => 'end', 'form.break_minutes' => 'break', 'form.reason' => 'reason']);
        [$in, $out, $break] = [Week::moment($this->form['clock_in']), $this->form['clock_out'] ? Week::moment($this->form['clock_out']) : null, (int) $this->form['break_minutes']];

        $this->attempt(fn () => $row ? $timesheets->correct($this->me(), $row, $in, $out, $break, $this->form['reason'])
            : $timesheets->enter($this->me(), $this->shop(), $access->personAt($this->shop(), (int) $this->form['user_id']), $in, $out, $break, $this->form['reason']), 'Time saved.', 'time');
    }

    public function accept(int $id, Timesheets $timesheets): void
    {
        $this->attempt(fn () => $timesheets->check($this->me(), Attendance::findOrFail($id), true, null), 'Accepted.');
    }

    public function approve(Timesheets $timesheets, ?int $userId = null): void
    {
        $this->attempt(function () use ($timesheets, $userId) {
            [$approved, $skipped] = $timesheets->approve($this->me(), $this->shop(), Week::of($this->validWeek()), $userId ? [$userId] : null);
            $left = collect($skipped)->map(fn (array $row) => "{$row['name']}: {$row['message']}")->join(' ');
            $this->toast($left !== '' ? $left : ($approved ? 'Hours approved.' : 'There was nothing new to approve.'), $left !== '' ? 'warning' : 'success');
        });
    }

    public function reopen(int $userId, Timesheets $timesheets): void
    {
        $this->attempt(fn () => $timesheets->reopen($this->me(), $this->shop(), Week::of($this->validWeek()), User::withTrashed()->findOrFail($userId)), 'These hours can be changed again.');
    }

    public function approveRequest(string $kind, int $id): void
    {
        $this->decide($kind, $id, true, null);
    }

    public function askWhy(string $what, int $id): void
    {
        $this->rejecting = "{$what}:{$id}";
        $this->reason = '';
        $this->openModal('reject');
    }

    public function reject(Timesheets $timesheets): void
    {
        [$what, $id] = explode(':', $this->rejecting) + [1 => 0];
        $this->validate(['reason' => 'required|string|max:255']);
        if ($what === 'attendance') {
            $this->attempt(fn () => $timesheets->check($this->me(), Attendance::findOrFail((int) $id), false, $this->reason), 'Rejected. These hours do not count.', 'reject');
        } else {
            $this->decide($what, (int) $id, false, $this->reason);
        }
    }

    public function showHistory(int $id): void
    {
        $this->history = Attendance::findOrFail($id)->id;
        $this->openModal('history');
    }

    private function decide(string $kind, int $id, bool $approve, ?string $answer): void
    {
        $requests = app(StaffRequests::class);
        $access = app(TeamAccess::class);
        $this->attempt(fn () => match ($kind) {
            'time' => $requests->decideTime($this->me(), AttendanceCorrection::findOrFail($id), $approve, $answer),
            'leave' => $requests->decideLeave($this->me(), tap(LeaveRequest::findOrFail($id), fn (LeaveRequest $row) => $access->personOf($this->me(), $row->user_id)), $approve, $answer),
            'phone' => $requests->decidePhone($this->me(), $access->personOf($this->me(), $id), $approve),
            default => abort(404),
        }, $approve ? 'Approved.' : 'Done.', 'reject');
    }

    private function validWeek(): ?string
    {
        return preg_match('/^\d{4}-\d\d-\d\d$/', $this->week) && strtotime($this->week) ? $this->week : null;
    }
}; ?>

<div @if ($tab === 'today') wire:poll.60s @endif>
    <x-ui.header title="Attendance" parent="Team">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>Add a time</button>
    </x-ui.header>
    @unless ($hasPosition)
        <div class="alert alert-warning">The system does not know where this branch is, so it cannot check whether people clock in at the shop. <a class="alert-link" href="{{ route('shop.clock-code') }}" wire:navigate>Set the position</a></div>
    @endunless
    <ul class="nav nav-tabs mb-4">
        @foreach (['today' => ['Today', $today['counts']['to_check']], 'hours' => ['Hours', 0], 'requests' => ['Requests', $today['counts']['requests']]] as $key => [$label, $count])
            <li class="nav-item"><button type="button" class="nav-link {{ $tab === $key ? 'active' : '' }}" wire:click="$set('tab', '{{ $key }}')">{{ $label }}@if ($count) <span class="badge bg-warning ms-1">{{ $count }}</span>@endif</button></li>
        @endforeach
    </ul>

    @if ($tab === 'today')
        <div class="row">
            <x-ui.stat col="col-6 col-xl-3" icon="ri-user-follow-line" color="success" label="At work" :value="$today['counts']['working'] + $today['counts']['on_break']" :hint="$today['counts']['on_break'] ? $today['counts']['on_break'].' on a break' : null" />
            <x-ui.stat col="col-6 col-xl-3" icon="ri-time-line" color="warning" label="Late" :value="$today['counts']['late']" />
            <x-ui.stat col="col-6 col-xl-3" icon="ri-user-unfollow-line" color="danger" label="Absent" :value="$today['counts']['absent']" />
            <x-ui.stat col="col-6 col-xl-3" icon="ri-calendar-line" label="Still coming" :value="$today['counts']['coming']" />
        </div>
        @if ($toCheck->isNotEmpty())
            <x-ui.table title="To check">
                <x-slot:head><th>Name</th><th>Date</th><th>Time</th><th>Why</th><th></th></x-slot:head>
                @foreach ($toCheck as $row)
                    <tr wire:key="check-{{ $row->id }}">
                        <td class="fw-medium">{{ $row->user->name }}</td>
                        <td>{{ $row->work_date->format('D j M') }}</td>
                        <td>{{ local_time($row->clock_in, 'H:i') }} to {{ in_array('auto_closed', $row->flags ?? [], true) ? 'unknown' : local_time($row->clock_out, 'H:i') }}</td>
                        <td class="text-wrap" style="min-width: 220px">@foreach ($row->flags ?? [] as $flag) <div>{{ Attendance::FLAGS[$flag] }}@if ($flag === 'outside') {{ collect([$row->in_distance, $row->out_distance])->filter()->max() }} metres away.@endif</div> @endforeach</td>
                        <td class="text-end">
                            @if ($access->canDecide($viewer, $row->user))
                                @unless (in_array('auto_closed', $row->flags ?? [], true)) <button type="button" class="btn btn-sm btn-light-success" wire:click="accept({{ $row->id }})">Accept</button> @endunless
                                <button type="button" class="btn btn-sm btn-light-primary" wire:click="edit({{ $row->id }})">Correct</button>
                                <button type="button" class="btn btn-sm btn-light-danger" wire:click="askWhy('attendance', {{ $row->id }})">Reject</button>
                            @else <span class="text-muted">For the Super Admin</span> @endif
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
        <x-ui.table title="Today" :rows="$today['people']" empty="Nobody has a shift today, and nobody has clocked in.">
            <x-slot:head><th>Name</th><th>Status</th><th>Shift</th><th>Came</th><th>Left</th><th class="text-end">Worked</th></x-slot:head>
            @foreach ($today['people'] as $row)
                <tr wire:key="today-{{ $row['user']->id }}">
                    <td class="fw-medium">{{ $row['user']->name }}<div class="text-muted fs-12 fw-normal">{{ $row['user']->role->label() }}</div></td>
                    <td><x-team.state :state="$row['status']" /></td>
                    <td>{{ $row['shift'] ? local_time($row['shift']->starts_at, 'H:i').' to '.local_time($row['shift']->ends_at, 'H:i') : 'Not planned' }}</td>
                    <td>{{ $row['attendance'] ? local_time($row['attendance']->clock_in, 'H:i') : '-' }}@if ($row['attendance']?->late_minutes) <span class="text-warning fs-12">{{ $row['attendance']->late_minutes }} min late</span>@endif</td>
                    <td>{{ $row['attendance']?->clock_out ? local_time($row['attendance']->clock_out, 'H:i') : '-' }}</td>
                    <td class="text-end">{{ $row['attendance'] ? Week::hours($row['attendance']->workedMinutes()) : '-' }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    @elseif ($tab === 'hours')
        <x-ui.table title="Hours" :rows="$people" empty="Nobody works at this branch yet.">
            <x-slot:filters>
                <x-team.week :week="$weekOf" />
                <div class="dropdown">
                    <button type="button" class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><i class="ri-download-line me-1"></i>Download</button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <a class="dropdown-item" href="{{ route('shop.attendance.download', ['week' => $weekOf->from()]) }}">Hours per person</a>
                        <a class="dropdown-item" href="{{ route('shop.attendance.download', ['week' => $weekOf->from(), 'kind' => 'entries']) }}">Every single time</a>
                    </div>
                </div>
                <button type="button" class="btn btn-sm btn-primary" x-data x-on:click="$confirm('Approved hours can no longer be changed, unless you open them again.', () => $wire.approve(), { title: 'Approve the hours of this week?', button: 'Approve', icon: 'question' })">Approve all</button>
            </x-slot:filters>
            <x-slot:head><th>Name</th>@foreach ($weekOf->days() as $day)<th class="text-end">{{ date('D j', strtotime($day)) }}</th>@endforeach<th class="text-end">Worked</th><th class="text-end">Planned</th><th>Status</th><th></th></x-slot:head>
            @foreach ($people as $row)
                <tr wire:key="hours-{{ $row['user']->id }}" class="{{ $person === $row['user']->id ? 'table-active' : '' }}">
                    <td><button type="button" class="btn btn-link p-0 fw-medium" wire:click="showPerson({{ $row['user']->id }})">{{ $row['user']->name }}</button>
                        @if ($row['late'] || $row['absent'])<div class="fs-12 text-warning">{{ collect([$row['late'] ? "{$row['late']} x late" : null, $row['absent'] ? "{$row['absent']} x absent" : null])->filter()->join(', ') }}</div>@endif</td>
                    @foreach ($row['days'] as $day => $minutes)<td class="text-end">{{ $minutes ? Week::hours($minutes) : (isset($row['leave'][$day]) ? 'Leave' : '-') }}</td>@endforeach
                    <td class="text-end fw-medium">{{ Week::hours($row['worked']) }}</td>
                    <td class="text-end">{{ Week::hours($row['planned']) }}</td>
                    <td><x-team.state :state="$row['state']" /></td>
                    <td class="text-end">
                        @if (! $row['can_decide']) <span class="text-muted fs-12">For the Super Admin</span>
                        @elseif ($row['state'] === 'approved') <button type="button" class="btn btn-sm btn-light" wire:click="reopen({{ $row['user']->id }})">Open again</button>
                        @elseif ($row['worked'] && $row['state'] === 'open') <button type="button" class="btn btn-sm btn-light-success" wire:click="approve({{ $row['user']->id }})">Approve</button> @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
        @if ($person)
            <x-ui.table title="Every time of {{ $people->firstWhere(fn ($row) => $row['user']->id === $person)['user']->name ?? '' }}" :rows="$entries" empty="No time this week.">
                <x-slot:head><th>Date</th><th>Came</th><th>Left</th><th class="text-end">Break</th><th class="text-end">Worked</th><th>Status</th><th></th></x-slot:head>
                @foreach ($entries as $row)
                    <tr wire:key="entry-{{ $row->id }}">
                        <td>{{ $row->work_date->format('D j M') }}</td>
                        <td>{{ local_time($row->clock_in, 'H:i') }}@if ($row->late_minutes) <span class="text-warning fs-12">{{ $row->late_minutes }} min late</span>@endif</td>
                        <td>{{ $row->clock_out ? local_time($row->clock_out, 'H:i') : 'Still at work' }}@if ($row->early_minutes) <span class="text-warning fs-12">{{ $row->early_minutes }} min early</span>@endif</td>
                        <td class="text-end">{{ $row->breakMinutes() }} min</td>
                        <td class="text-end">{{ Week::hours($row->workedMinutes()) }}</td>
                        <td><x-team.state :state="$row->state()" />@if ($row->reject_reason)<div class="fs-12 text-muted">{{ $row->reject_reason }}</div>@endif</td>
                        <td class="text-end">
                            @if ($row->is_changed || $row->approved_at || $row->rejected_at) <x-ui.action icon="ri-history-line" label="What was changed" wire:click="showHistory({{ $row->id }})" /> @endif
                            @if (! $row->approved_at && $access->canDecide($viewer, $row->user)) <x-ui.action icon="ri-pencil-line" label="Correct" wire:click="edit({{ $row->id }})" /> @endif
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @else
        @if (collect($waiting)->every->isEmpty()) <div class="card card-body text-center text-muted py-8">Nobody is waiting for an answer.</div> @endif
        @if ($waiting['corrections']->isNotEmpty())
            <x-ui.table title="Another time">
                <x-slot:head><th>Name</th><th>Date</th><th>Now</th><th>Asked for</th><th>Reason</th><th></th></x-slot:head>
                @foreach ($waiting['corrections'] as $row)
                    <tr wire:key="time-{{ $row->id }}">
                        <td class="fw-medium">{{ $row->user->name }}</td><td>{{ local_time($row->clock_in, 'D j M') }}</td>
                        <td>@if ($row->before){{ local_time(now()->parse($row->before['clock_in']), 'H:i') }} to {{ $row->before['clock_out'] ? local_time(now()->parse($row->before['clock_out']), 'H:i') : '?' }}, {{ $row->before['break_minutes'] }} min break @else Nothing recorded @endif</td>
                        <td>{{ local_time($row->clock_in, 'H:i') }} to {{ local_time($row->clock_out, 'H:i') }}, {{ $row->break_minutes }} min break</td>
                        <td class="text-wrap">{{ $row->reason }}</td><td class="text-end"><x-team.decide kind="time" :id="$row->id" :can="$access->canDecide($viewer, $row->user)" /></td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
        @if ($waiting['leave']->isNotEmpty())
            <x-ui.table title="Leave">
                <x-slot:head><th>Name</th><th>Type</th><th>Days</th><th>Note</th><th></th></x-slot:head>
                @foreach ($waiting['leave'] as $row)
                    <tr wire:key="leave-{{ $row->id }}">
                        <td class="fw-medium">{{ $row->user->name }}</td><td>{{ LeaveRequest::TYPES[$row->type] }}</td><td>{{ $row->from_date->format('D j M') }}{{ $row->days() > 1 ? ' to '.$row->to_date->format('D j M').' ('.$row->days().' days)' : '' }}</td>
                        <td class="text-wrap">{{ $row->note ?? '-' }}</td><td class="text-end"><x-team.decide kind="leave" :id="$row->id" :can="$access->canDecide($viewer, $row->user)" /></td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
        @if ($waiting['phones']->isNotEmpty())
            <x-ui.table title="New phone">
                <x-slot:head><th>Name</th><th>New phone</th><th>Instead of</th><th></th></x-slot:head>
                @foreach ($waiting['phones'] as $row)
                    <tr wire:key="phone-{{ $row->id }}">
                        <td class="fw-medium">{{ $row->user->name }}</td><td>{{ $row->waiting_name }}, since {{ local_time($row->waiting_since, 'D j M, H:i') }}</td><td>{{ $row->name }}</td>
                        <td class="text-end">
                            @if ($access->canDecide($viewer, $row->user))
                                <button type="button" class="btn btn-sm btn-light-success" x-data x-on:click="$confirm('Only allow it if you know that this is their new phone. The old one is signed out.', () => $wire.approveRequest('phone', {{ $row->user_id }}), { title: 'Allow this phone?', button: 'Allow', icon: 'question' })">Allow</button>
                                <button type="button" class="btn btn-sm btn-light-danger" wire:click="askWhy('phone', {{ $row->user_id }})">Refuse</button>
                            @else <span class="text-muted">For the Super Admin</span> @endif
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
        <x-ui.table title="Approved leave" :rows="$leave" empty="Nobody has leave planned.">
            <x-slot:head><th>Name</th><th>Type</th><th>Days</th><th>Approved by</th><th></th></x-slot:head>
            @foreach ($leave as $row)
                <tr wire:key="approved-{{ $row->id }}">
                    <td class="fw-medium">{{ $row->user->name }}</td><td>{{ LeaveRequest::TYPES[$row->type] }}</td><td>{{ $row->from_date->format('D j M') }}{{ $row->days() > 1 ? ' to '.$row->to_date->format('D j M').' ('.$row->days().' days)' : '' }}</td><td>{{ $row->decider?->name }}</td>
                    <td class="text-end">@if ($access->canDecide($viewer, $row->user)) <button type="button" class="btn btn-sm btn-light" wire:click="askWhy('leave', {{ $row->id }})">Call off</button> @endif</td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal id="time" :title="$editing ? 'Correct a time' : 'Add a time'" submit="save">
        @if (! $editing) <x-ui.select label="Who" model="form.user_id" :options="$staff" placeholder="Choose" required /> @endif
        <div class="row">
            <x-ui.input col="col-sm-6 mb-4" label="Came" model="form.clock_in" type="datetime-local" required />
            <x-ui.input col="col-sm-6 mb-4" label="Left" model="form.clock_out" type="datetime-local" />
        </div>
        <x-ui.input label="Break" model="form.break_minutes" suffix="minutes" inputmode="numeric" />
        <x-ui.input label="Reason" model="form.reason" hint="Kept together with the old time and your name." required />
    </x-ui.modal>
    <x-ui.modal id="reject" title="Why not?" submit="reject" button="Send">
        <x-ui.input label="Reason" model="reason" hint="The employee sees this." required />
    </x-ui.modal>
    <x-ui.modal id="history" title="What was changed">
        @foreach ($changes as $change)
            @php($times = fn ($at) => $at ? local_time(now()->parse($at['clock_in']), 'j M H:i').' to '.($at['clock_out'] ? local_time(now()->parse($at['clock_out']), 'H:i') : '?').', '.$at['break_minutes'].' min break' : null)
            <div class="border-bottom pb-3 mb-3" wire:key="change-{{ $change->id }}">
                <div class="fw-medium">{{ AttendanceChange::LABELS[$change->action] ?? $change->action }}</div>
                <div class="text-muted fs-12">{{ $change->user?->name ?? 'The system' }}, {{ local_time($change->created_at) }}</div>
                @if ($change->before && $change->before != $change->after) <div><s class="text-muted">{{ $times($change->before) }}</s></div> @endif
                <div>{{ $times($change->after) }}</div>
                @if ($change->reason) <div class="fst-italic">{{ $change->reason }}</div> @endif
            </div>
        @endforeach
    </x-ui.modal>
</div>
