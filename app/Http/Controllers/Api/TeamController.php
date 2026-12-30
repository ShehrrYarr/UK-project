<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Device;
use App\Models\LeaveRequest;
use App\Models\PlannedShift;
use App\Models\Shop;
use App\Models\StaffNotice;
use App\Models\StaffTask;
use App\Models\StaffTaskRun;
use App\Models\User;
use App\Services\Team\Roster;
use App\Services\Team\StaffRequests;
use App\Services\Team\StaffTasks;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamOverview;
use App\Services\Team\TimeClock;
use App\Support\TeamJson;
use App\Support\Week;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** The staff app, for everybody's own attendance, plan, requests, tasks and news. */
class TeamController extends Controller
{
    private const MOST_DAYS = 62;

    public function __construct(private TenantContext $context, private TimeClock $clock, private Roster $roster, private StaffTasks $tasks) {}

    public function home(Request $request, TeamAccess $access, TeamOverview $overview): JsonResponse
    {
        $user = $this->user($request);
        $json = new TeamJson($user);
        $tenant = $this->context->tenant();
        $shops = $user->accessibleShops();
        $isManager = $access->isManager($user);
        $today = Week::today();
        $week = Week::of();
        $mine = $this->hours($user, $week->from(), $week->to());
        $days = $mine->filter(fn (Attendance $row) => $row->work_date->toDateString() === $today)->whereNull('rejected_at');
        $shifts = $this->shiftsOf($user, $today, CarbonImmutable::parse($today)->addDays(60)->toDateString());
        $isToday = fn (array $shift) => $shift['date'] === $today;
        $open = $this->tasks->forPerson($user, $shops->modelKeys(), $today)->filter(fn (StaffTask $task) => $task->getRelation('run')?->done_at === null);
        $current = $this->clock->current($user);

        return response()->json([
            'now' => TeamJson::time(now()), 'timezone' => tenant_timezone(), 'user' => self::person($user),
            'brand' => ['name' => $tenant->name, 'slug' => $tenant->slug, 'logo' => $tenant->logoUrl()],
            'manager' => $isManager, 'clocks_in' => $user->role !== UserRole::SuperAdmin,
            'shops' => $shops->map(fn (Shop $shop) => TeamJson::name($shop) + ['address' => trim("{$shop->address}, {$shop->postcode}", ', ')])->values(),
            'current' => $current ? $json->attendance($current) : null,
            'today' => ['minutes' => $days->sum->workedMinutes(), 'break_minutes' => $days->sum->breakMinutes(), 'shifts' => $shifts->filter($isToday)->values()],
            'week' => ['minutes' => $mine->sum->workedMinutes(), 'planned_minutes' => $this->planned($user, $week->from(), $week->to())],
            'next_shift' => $shifts->reject($isToday)->first(),
            'counts' => [
                'notices' => StaffNotice::where('user_id', $user->id)->whereNull('read_at')->count(),
                'announcements' => $overview->unread($user, $shops->modelKeys())->count(), 'tasks' => $open->count(),
                'to_check' => $isManager ? (int) $overview->toCheck($shops)->sum() : 0, 'requests' => $isManager ? $overview->requests($shops) : 0,
            ],
            'announcements' => $this->announcementsFor($user)->limit(3)->get()->map($json->announcement(...)),
            'tasks' => $open->take(5)->map(fn (StaffTask $task) => $json->task($task, $today))->values(),
        ]);
    }

    public function clock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:in,out', 'method' => 'required|in:qr,nfc', 'code' => 'required|string|max:64', 'request_id' => 'required|uuid',
            'latitude' => 'nullable|numeric|between:-90,90', 'longitude' => 'nullable|numeric|between:-180,180', 'accuracy' => 'nullable|numeric|min:0', 'mocked' => 'nullable|boolean',
        ]);
        $user = $this->user($request);
        $phone = $this->device($request)->uuid;
        $row = $data['action'] === 'in' ? $this->clock->in($user, $phone, $data) : $this->clock->out($user, $phone, $data);

        return response()->json((new TeamJson($user))->attendance($row), $data['action'] === 'in' ? 201 : 200);
    }

    public function takeBreak(Request $request): JsonResponse
    {
        $data = $request->validate(['action' => 'required|in:start,end', 'request_id' => 'required|uuid']);
        $user = $this->user($request);

        return response()->json((new TeamJson($user))->attendance($data['action'] === 'start' ? $this->clock->startBreak($user, $data['request_id']) : $this->clock->endBreak($user, $data['request_id'])));
    }

    public function attendance(Request $request): JsonResponse
    {
        [$from, $to] = self::range($request);
        $user = $this->user($request);
        $json = new TeamJson($user);
        $rows = $this->hours($user, $from, $to);

        return response()->json([
            'days' => $rows->groupBy(fn (Attendance $row) => $row->work_date->toDateString())->sortKeysDesc()->map(fn (Collection $day, string $date) => [
                'date' => $date, 'worked_minutes' => $day->sum->workedMinutes(), 'break_minutes' => $day->whereNull('rejected_at')->sum->breakMinutes(), 'entries' => $day->map($json->attendance(...))->values(),
            ])->values(),
            'total' => ['worked_minutes' => $rows->sum->workedMinutes(), 'planned_minutes' => $this->planned($user, $from, $to), 'approved_minutes' => $rows->whereNotNull('approved_at')->sum->workedMinutes()],
        ]);
    }

    public function shifts(Request $request): JsonResponse
    {
        return response()->json($this->shiftsOf($this->user($request), ...self::range($request)));
    }

    public function corrections(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(AttendanceCorrection::with(['user', 'shop', 'decider'])->where('user_id', $user->id)->latest('id')->limit(50)->get()->map((new TeamJson($user))->correction(...)));
    }

    public function askForTime(Request $request, StaffRequests $requests): JsonResponse
    {
        $data = $request->validate(['attendance_id' => 'nullable|integer', 'shop_id' => 'required_without:attendance_id|integer', 'reason' => 'required|string|max:255'] + self::timeRules());
        $user = $this->user($request);
        $attendance = ($data['attendance_id'] ?? null) ? Attendance::with(['shop', 'breaks'])->where('user_id', $user->id)->findOrFail($data['attendance_id']) : null;
        $shop = $attendance->shop ?? $user->accessibleShops()->find($data['shop_id']) ?? throw new PosException('You do not work at that branch.', 'other_branch', 403);
        $row = $requests->askForTime($user, $attendance, $shop, Week::moment($data['clock_in']), Week::moment($data['clock_out']), (int) ($data['break_minutes'] ?? 0), $data['reason']);

        return response()->json((new TeamJson($user))->correction($row->load(['user', 'shop', 'decider'])), 201);
    }

    public function dropCorrection(Request $request, int $id): JsonResponse
    {
        return $this->drop(AttendanceCorrection::where('user_id', $this->user($request)->id)->findOrFail($id));
    }

    public function leave(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(LeaveRequest::with(['user', 'decider'])->where('user_id', $user->id)->latest('from_date')->latest('id')->limit(100)->get()->map((new TeamJson($user))->leave(...)));
    }

    public function askForLeave(Request $request, StaffRequests $requests): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(LeaveRequest::TYPES))], 'from' => 'required|date_format:Y-m-d|after_or_equal:-31 days', 'to' => 'required|date_format:Y-m-d|after_or_equal:from|before:+2 years', 'note' => 'nullable|string|max:255',
        ]);
        $user = $this->user($request);
        if ($user->role === UserRole::SuperAdmin) {
            throw new PosException('A Super Admin has no work plan to take leave from.', 'not_for_you', 403);
        }

        return response()->json((new TeamJson($user))->leave($requests->askForLeave($user, $data['type'], $data['from'], $data['to'], $data['note'] ?? null)->load(['user', 'decider'])), 201);
    }

    public function dropLeave(Request $request, int $id): JsonResponse
    {
        return $this->drop(LeaveRequest::where('user_id', $this->user($request)->id)->findOrFail($id));
    }

    public function announcements(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $page = $this->announcementsFor($user)->paginate(20);

        return response()->json(['announcements' => $page->getCollection()->map((new TeamJson($user))->announcement(...)), 'pages' => $page->lastPage()]);
    }

    public function readAnnouncement(Request $request, int $id): JsonResponse
    {
        $user = $this->user($request);
        Announcement::forShops($user->accessibleShops()->modelKeys())->findOrFail($id)->reads()->createOrFirst(['user_id' => $user->id]);

        return response()->json(['ok' => true]);
    }

    public function tasks(Request $request): JsonResponse
    {
        $date = $request->validate(['date' => 'nullable|date_format:Y-m-d|after_or_equal:-8 days|before:+31 days'])['date'] ?? Week::today();
        $user = $this->user($request);
        $json = new TeamJson($user);

        return response()->json($this->tasks->forPerson($user, $user->accessibleShops()->modelKeys(), $date)->map(fn (StaffTask $task) => $json->task($task, $date)));
    }

    public function checkTask(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'checked' => 'present|array', 'checked.*' => 'integer']);

        return $this->task($request, $data['date'], $this->tasks->check($this->user($request), $id, $data['date'], $data['checked']));
    }

    public function finishTask(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'checked' => 'nullable|array', 'checked.*' => 'integer', 'note' => 'nullable|string|max:500', 'photo' => 'nullable|file|mimetypes:image/jpeg,image/png|max:'.StaffTaskRun::PHOTO_KB]);

        return $this->task($request, $data['date'], $this->tasks->done($this->user($request), $id, $data['date'], $data['checked'] ?? [], $data['note'] ?? null, $request->file('photo')));
    }

    public function undoTask(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d']);

        return $this->task($request, $data['date'], $this->tasks->undo($this->user($request), $id, $data['date']));
    }

    public function photo(Request $request, int $run)
    {
        return $this->tasks->photo($this->user($request), StaffTaskRun::findOrFail($run));
    }

    public function notices(Request $request): JsonResponse
    {
        return response()->json(StaffNotice::where('user_id', $this->user($request)->id)->latest('id')->limit(50)->get()->map((new TeamJson)->notice(...)));
    }

    public function readNotices(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => 'nullable|array|max:200', 'ids.*' => 'integer'])['ids'] ?? null;
        StaffNotice::where('user_id', $this->user($request)->id)->whereNull('read_at')->when($ids !== null, fn ($query) => $query->whereKey($ids))->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /** Signs out the person's other phones, but not this one. */
    public function password(Request $request): JsonResponse
    {
        $data = $request->validate(['current' => 'required|string|max:255', 'new' => ['required', 'string', 'max:255', Password::min(8)]]);
        $user = $this->user($request);
        if (! Hash::check($data['current'], $user->password)) {
            throw ValidationException::withMessages(['current' => 'That is not your current password.']);
        }
        $user->update(['password' => $data['new']]);

        return response()->json(['ok' => true]);
    }

    /** @return array{id: int, name: string, email: string, role: string, role_label: string} */
    public static function person(User $user): array
    {
        return TeamJson::name($user) + ['email' => $user->email, 'role' => $user->role->value, 'role_label' => $user->role->label()];
    }

    /** @return array{clock_in: string, clock_out: string, break_minutes: string} */
    public static function timeRules(string $out = 'required'): array
    {
        return ['clock_in' => 'required|date_format:Y-m-d\TH:i', 'clock_out' => "{$out}|date_format:Y-m-d\\TH:i", 'break_minutes' => 'nullable|integer|between:0,1440'];
    }

    /** @return array{string, string} this week when nothing was asked for */
    public static function range(Request $request): array
    {
        $data = $request->validate(['from' => 'required_with:to|date_format:Y-m-d', 'to' => 'required_with:from|date_format:Y-m-d|after_or_equal:from']);
        [$from, $to] = [$data['from'] ?? Week::of()->from(), $data['to'] ?? Week::of()->to()];
        if (CarbonImmutable::parse($from)->diffInDays($to) >= self::MOST_DAYS) {
            throw ValidationException::withMessages(['to' => 'Ask for at most '.self::MOST_DAYS.' days at a time.']);
        }

        return [$from, $to];
    }

    private function hours(User $user, string $from, string $to): Collection
    {
        return Attendance::with(['user', 'shop', 'breaks', 'plannedShift'])->where('user_id', $user->id)->whereBetween('work_date', [$from, $to])->orderBy('clock_in')->get()->toBase();
    }

    private function planned(User $user, string $from, string $to): int
    {
        return PlannedShift::published()->where('user_id', $user->id)->whereBetween('work_date', [$from, $to])->get()->sum(fn (PlannedShift $shift) => $shift->minutes());
    }

    /** @return Collection<int, array<string, mixed>> */
    private function shiftsOf(User $user, string $from, string $to): Collection
    {
        $json = new TeamJson($user);
        $shifts = PlannedShift::published()->with(['shop', 'attendances'])->where('user_id', $user->id)->whereBetween('work_date', [$from, $to])->orderBy('starts_at')->get();
        $leave = $this->roster->leaveDays([$user->id], $from, $to);
        $grace = $this->roster->lateAfter($shifts->pluck('shop_id')->unique());

        return $shifts->toBase()->map(fn (PlannedShift $shift) => $json->shift($shift, $this->roster->status($shift, isset($leave["{$user->id}|{$shift->work_date->toDateString()}"]), $grace[$shift->shop_id] ?? 5)));
    }

    private function announcementsFor(User $user)
    {
        return Announcement::with(['shop', 'user'])->withCount(['reads as read_count' => fn ($query) => $query->where('user_id', $user->id)])
            ->forShops($user->accessibleShops()->modelKeys())->latest('id');
    }

    private function task(Request $request, string $date, StaffTask $task): JsonResponse
    {
        return response()->json((new TeamJson($this->user($request)))->task($task, $date));
    }

    private function drop(AttendanceCorrection|LeaveRequest $row): JsonResponse
    {
        $row->mustBeWaiting();
        $row->delete();

        return response()->json(['ok' => true]);
    }

    private function user(Request $request): User
    {
        return $this->device($request)->user;
    }

    private function device(Request $request): Device
    {
        return $request->attributes->get('device');
    }
}
