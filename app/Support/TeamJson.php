<?php

namespace App\Support;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceBreak;
use App\Models\AttendanceChange;
use App\Models\AttendanceCorrection;
use App\Models\LeaveRequest;
use App\Models\PlannedShift;
use App\Models\Shop;
use App\Models\StaffNotice;
use App\Models\StaffTask;
use App\Models\StaffTaskRun;
use App\Models\User;
use App\Services\Team\StaffTasks;
use App\Services\Team\TeamAccess;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** How the staff app gets everything; docs/TEAM-API.md describes it. Records need their relations loaded. */
final class TeamJson
{
    /** @param  ?User  $viewer  decides what "can_decide" says */
    public function __construct(private ?User $viewer = null) {}

    public static function time(?CarbonInterface $time): ?string
    {
        return $time?->toImmutable()->setTimezone(tenant_timezone())->toIso8601String();
    }

    /** @return array{id: int, name: string} */
    public static function name(User|Shop $record): array
    {
        return ['id' => $record->id, 'name' => $record->name];
    }

    public function attendance(Attendance $row): array
    {
        $shift = $row->plannedShift;

        return [
            'id' => $row->id, 'user' => self::name($row->user), 'shop' => self::name($row->shop), 'date' => $row->work_date->toDateString(),
            'clock_in' => self::time($row->clock_in), 'clock_out' => self::time($row->clock_out), 'in_method' => $row->in_method, 'out_method' => $row->out_method,
            'in_distance' => $row->in_distance, 'out_distance' => $row->out_distance,
            'breaks' => $row->breaks->map(fn (AttendanceBreak $break) => ['id' => $break->id, 'start' => self::time($break->started_at), 'end' => self::time($break->ended_at)])->all(),
            'on_break' => $row->isAtWork() && $row->currentBreak() !== null, 'worked_minutes' => $row->workedMinutes(), 'break_minutes' => $row->breakMinutes(),
            'shift' => $shift ? ['id' => $shift->id, 'start' => self::time($shift->starts_at), 'end' => self::time($shift->ends_at)] : null,
            'late_minutes' => $row->late_minutes ?? 0, 'left_early_minutes' => $row->early_minutes ?? 0,
            'state' => $row->state(), 'needs_check' => $row->needs_check, 'flags' => $row->flags ?? [], 'labels' => array_values(array_intersect_key(Attendance::FLAGS, array_flip($row->flags ?? []))),
            'note' => $row->note, 'reject_reason' => $row->reject_reason, 'changed' => $row->is_changed, 'can_decide' => $this->canDecide($row->user),
        ];
    }

    public function change(AttendanceChange $row): array
    {
        $times = fn (?array $at) => $at ? ['clock_in' => self::stored($at['clock_in']), 'clock_out' => self::stored($at['clock_out']), 'break_minutes' => $at['break_minutes']] : null;

        return ['action' => $row->action, 'label' => AttendanceChange::LABELS[$row->action] ?? $row->action, 'by' => $row->user?->name, 'at' => self::time($row->created_at),
            'before' => $times($row->before), 'after' => $times($row->after), 'reason' => $row->reason];
    }

    public function shift(PlannedShift $row, ?string $status = null): array
    {
        return ['id' => $row->id, 'shop' => self::name($row->shop), 'date' => $row->work_date->toDateString(), 'start' => self::time($row->starts_at), 'end' => self::time($row->ends_at),
            'minutes' => $row->minutes(), 'note' => $row->note] + ($status ? ['status' => $status] : ['user_id' => $row->user_id, 'published' => $row->published_at !== null]);
    }

    public function correction(AttendanceCorrection $row): array
    {
        return ['id' => $row->id, 'user' => self::name($row->user), 'shop' => self::name($row->shop), 'attendance_id' => $row->attendance_id,
            'before' => $row->before ? ['clock_in' => self::stored($row->before['clock_in']), 'clock_out' => self::stored($row->before['clock_out']), 'break_minutes' => $row->before['break_minutes']] : null,
            'clock_in' => self::time($row->clock_in), 'clock_out' => self::time($row->clock_out), 'break_minutes' => $row->break_minutes, 'reason' => $row->reason] + $this->decision($row);
    }

    public function leave(LeaveRequest $row): array
    {
        return ['id' => $row->id, 'user' => self::name($row->user), 'type' => $row->type, 'type_label' => LeaveRequest::TYPES[$row->type], 'from' => $row->from_date->toDateString(),
            'to' => $row->to_date->toDateString(), 'days' => $row->days(), 'note' => $row->note] + $this->decision($row);
    }

    /** Needs "read_count" from a withCount for the person who looks. */
    public function announcement(Announcement $row): array
    {
        return ['id' => $row->id, 'title' => $row->title, 'body' => $row->body, 'shop' => $row->shop ? self::name($row->shop) : null, 'author' => $row->user->name,
            'created_at' => self::time($row->created_at), 'read' => $row->read_count > 0 || $row->user_id === $this->viewer?->id];
    }

    /** One person's task for a day, from StaffTasks::forPerson(). */
    public function task(StaffTask $task, string $date): array
    {
        /** @var ?StaffTaskRun $run */
        $run = $task->getRelation('run');

        return $this->taskBase($task, $date, $run?->done_at !== null) + [
            'lines' => array_map(fn (array $line) => $line + ['checked' => in_array($line['id'], $run?->checked ?? [], true)], $task->lines),
            'done' => $run?->done_at !== null, 'done_by' => $run?->done_at ? self::name($run->user) : null, 'done_at' => self::time($run?->done_at), 'note' => $run?->note, 'photo' => $this->photo($run),
        ];
    }

    /** The same day for a manager, with everybody's progress. */
    public function taskForManager(StaffTask $task, string $date): array
    {
        $expected = $task->for_branch ? 1 : $task->people->count();
        $done = $task->runs->whereNotNull('done_at')->count();

        return $this->taskBase($task, $date, $done >= $expected) + [
            'lines' => $task->lines, 'people' => $task->people->map(self::name(...))->all(), 'repeat' => $task->repeats, 'weekdays' => $task->weekdays ?? [],
            'starts_on' => $task->starts_on->toDateString(), 'ends_on' => $task->ends_on?->toDateString(), 'deleted' => $task->trashed(), 'done_count' => $done, 'expected' => $expected,
            'runs' => $task->runs->map(fn (StaffTaskRun $run) => ['id' => $run->id, 'user' => self::name($run->user), 'done_at' => self::time($run->done_at), 'checked' => $run->checked, 'note' => $run->note, 'photo' => $this->photo($run)])->values()->all(),
        ];
    }

    public function notice(StaffNotice $row): array
    {
        return ['id' => $row->id, 'type' => $row->type, 'title' => $row->title, 'body' => $row->body, 'target' => (object) ($row->target ?? []), 'created_at' => self::time($row->created_at), 'read' => $row->read_at !== null];
    }

    private function taskBase(StaffTask $task, string $date, bool $isDone): array
    {
        return ['id' => $task->id, 'title' => $task->title, 'details' => $task->details, 'shop' => self::name($task->shop), 'for' => $task->for_branch ? 'branch' : 'people', 'date' => $date,
            'due' => $task->due ? substr($task->due, 0, 5) : null, 'overdue' => ! $isDone && app(StaffTasks::class)->isOverdue($task, $date), 'needs_photo' => $task->needs_photo];
    }

    private function photo(?StaffTaskRun $run): ?string
    {
        return $run?->photo_path ? url("api/v1/team/photos/{$run->id}") : null;
    }

    private function decision(AttendanceCorrection|LeaveRequest $row): array
    {
        return ['state' => $row->state, 'answer' => $row->answer, 'decided_by' => $row->decider?->name, 'created_at' => self::time($row->created_at), 'can_decide' => $this->canDecide($row->user)];
    }

    private function canDecide(User $person): bool
    {
        return $this->viewer !== null && app(TeamAccess::class)->canDecide($this->viewer, $person);
    }

    private static function stored(?string $time): ?string
    {
        return $time ? self::time(CarbonImmutable::parse($time)) : null;
    }
}
