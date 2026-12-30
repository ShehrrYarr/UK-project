<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PosException;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSite;
use App\Models\LeaveRequest;
use App\Models\PlannedShift;
use App\Models\Shop;
use App\Models\StaffPhone;
use App\Models\StaffTask;
use App\Models\User;
use App\Services\Team\News;
use App\Services\Team\Roster;
use App\Services\Team\StaffRequests;
use App\Services\Team\StaffTasks;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamOverview;
use App\Services\Team\Timesheets;
use App\Support\QrCode;
use App\Support\TeamJson;
use App\Support\Week;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The staff app for managers. Every branch and record goes through TeamAccess first. */
class TeamManageController extends Controller
{
    public function __construct(private TeamAccess $access, private Timesheets $timesheets, private Roster $roster, private StaffRequests $requests, private StaffTasks $tasks) {}

    public function today(Request $request, TeamOverview $overview): JsonResponse
    {
        $json = $this->json($request);
        $one = $request->filled('shop_id');
        $rows = $overview->today($this->shops($request));

        return response()->json(['shops' => $rows->map(fn (array $row) => TeamJson::name($row['shop']) + $row['counts'])]
            + ($one ? ['people' => $rows[0]['people']->map(fn (array $row) => [
                'user' => TeamJson::name($row['user']), 'status' => $row['status'], 'attendance' => $row['attendance'] ? $json->attendance($row['attendance']) : null,
                'shift' => $row['shift'] ? ['id' => $row['shift']->id, 'start' => TeamJson::time($row['shift']->starts_at), 'end' => TeamJson::time($row['shift']->ends_at)] : null,
            ])] : []));
    }

    public function people(Request $request): JsonResponse
    {
        $people = $this->access->staffOf($this->shop($request))->get();
        $phones = StaffPhone::whereIn('user_id', $people->modelKeys())->get()->keyBy('user_id');

        return response()->json($people->map(function (User $user) use ($phones, $request) {
            $phone = $phones->get($user->id);

            return TeamJson::name($user) + ['role' => $user->role->value, 'role_label' => $user->role->label(), 'can_decide' => $this->access->canDecide($this->me($request), $user),
                'phone' => $phone?->uuid ? ['name' => $phone->name, 'since' => TeamJson::time($phone->since)] : null,
                'waiting_phone' => $phone?->waiting_uuid ? ['name' => $phone->waiting_name, 'since' => TeamJson::time($phone->waiting_since)] : null];
        }));
    }

    public function attendance(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $data = $request->validate(['user_id' => 'nullable|integer', 'only' => 'nullable|in:to_check']);
        [$from, $to] = TeamController::range($request);
        // What has to be checked must not hide in an older week.
        $rows = ($data['only'] ?? null) && ! $request->filled('from')
            ? Attendance::with(['user', 'shop', 'breaks', 'plannedShift'])->where('shop_id', $shop->id)->toCheck()->oldest('clock_in')->limit(200)
            : $this->timesheets->entries($shop, $from, $to)->when($data['only'] ?? null, fn ($query) => $query->toCheck());

        return response()->json($rows->when($data['user_id'] ?? null, fn ($query, $id) => $query->where('user_id', $id))->get()->map($this->json($request)->attendance(...)));
    }

    public function enterAttendance(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $data = $request->validate(['user_id' => 'required|integer', 'reason' => 'required|string|max:255'] + TeamController::timeRules());
        $row = $this->timesheets->enter($this->me($request), $shop, $this->access->personAt($shop, (int) $data['user_id']), Week::moment($data['clock_in']), Week::moment($data['clock_out']), (int) ($data['break_minutes'] ?? 0), $data['reason']);

        return response()->json($this->json($request)->attendance($row->fresh(['user', 'shop', 'breaks', 'plannedShift'])), 201);
    }

    public function correctAttendance(Request $request, int $id): JsonResponse
    {
        $row = $this->entry($request, $id);
        $data = $request->validate(['reason' => 'required|string|max:255'] + TeamController::timeRules('nullable'));
        $out = ($data['clock_out'] ?? null) ? Week::moment($data['clock_out']) : null;

        return response()->json($this->json($request)->attendance($this->timesheets->correct($this->me($request), $row, Week::moment($data['clock_in']), $out, (int) ($data['break_minutes'] ?? 0), $data['reason'])));
    }

    public function checkAttendance(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['accept' => 'required|boolean', 'reason' => 'nullable|string|max:255']);

        return response()->json($this->json($request)->attendance($this->timesheets->check($this->me($request), $this->entry($request, $id), (bool) $data['accept'], $data['reason'] ?? null)));
    }

    public function changes(Request $request, int $id): JsonResponse
    {
        return response()->json($this->entry($request, $id)->changes()->with('user')->oldest('id')->get()->map($this->json($request)->change(...)));
    }

    public function timesheet(Request $request): JsonResponse
    {
        $rows = $this->timesheets->week($this->me($request), $this->shop($request), $week = $this->week($request));

        return response()->json([
            'days' => $week->days(),
            'people' => $rows->map(fn (array $row) => ['user' => TeamJson::name($row['user']),
                'days' => collect($row['days'])->map(fn (int $minutes, string $date) => ['date' => $date, 'worked_minutes' => $minutes, 'leave' => $row['leave'][$date] ?? null])->values(),
                'worked_minutes' => $row['worked'], 'planned_minutes' => $row['planned'], 'break_minutes' => $row['breaks']] + array_intersect_key($row, array_flip(['late', 'absent', 'to_check', 'state', 'can_decide']))),
            'total' => ['worked_minutes' => $rows->sum('worked'), 'planned_minutes' => $rows->sum('planned'), 'break_minutes' => $rows->sum('breaks')],
        ]);
    }

    public function approveWeek(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $ids = $request->validate(['user_ids' => 'nullable|array', 'user_ids.*' => 'integer'])['user_ids'] ?? null;
        [$approved, $skipped] = $this->timesheets->approve($this->me($request), $shop, $this->week($request), $ids);

        return response()->json(['approved' => $approved, 'skipped' => $skipped]);
    }

    public function reopenWeek(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $person = User::withTrashed()->findOrFail($request->validate(['user_id' => 'required|integer'])['user_id']);
        $this->timesheets->reopen($this->me($request), $shop, $this->week($request), $person);

        return $this->ok();
    }

    public function requests(Request $request): JsonResponse
    {
        $json = $this->json($request);
        $waiting = $this->requests->waiting($this->shops($request));

        return response()->json([
            'corrections' => $waiting['corrections']->map($json->correction(...)), 'leave' => $waiting['leave']->map($json->leave(...)),
            'phones' => $waiting['phones']->map(fn (StaffPhone $phone) => ['user' => TeamJson::name($phone->user), 'name' => $phone->waiting_name, 'since' => TeamJson::time($phone->waiting_since), 'replaces' => $phone->name,
                'can_decide' => $this->access->canDecide($this->me($request), $phone->user)]),
        ]);
    }

    public function decideCorrection(Request $request, int $id): JsonResponse
    {
        $row = AttendanceCorrection::findOrFail($id);
        $this->access->shop($this->me($request), $row->shop_id);
        $this->requests->decideTime($this->me($request), $row, ...$this->decision($request));

        return $this->ok();
    }

    public function decideLeave(Request $request, int $id): JsonResponse
    {
        $row = LeaveRequest::findOrFail($id);
        $this->access->personOf($this->me($request), $row->user_id);
        $this->requests->decideLeave($this->me($request), $row, ...$this->decision($request));

        return $this->ok();
    }

    public function decidePhone(Request $request, int $user): JsonResponse
    {
        $this->requests->decidePhone($this->me($request), $this->access->personOf($this->me($request), $user), $this->decision($request)[0]);

        return $this->ok();
    }

    public function forgetPhone(Request $request, int $user): JsonResponse
    {
        $this->requests->forgetPhone($this->me($request), $this->access->personOf($this->me($request), $user));

        return $this->ok();
    }

    public function plan(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $week = $this->week($request);
        $shifts = $this->roster->inWeek($shop, $week)->with('shop')->orderBy('starts_at')->get();
        $people = $this->access->staffOf($shop)->get();
        $leave = $this->roster->leaveDays($people->modelKeys(), $week->from(), $week->to());

        return response()->json([
            'days' => $week->days(), 'shifts' => $shifts->map(fn (PlannedShift $shift) => $this->json($request)->shift($shift)), 'unpublished' => $shifts->whereNull('published_at')->count(),
            'people' => $people->map(fn (User $user) => TeamJson::name($user) + ['role_label' => $user->role->label(), 'leave' => array_values(array_filter($week->days(), fn (string $day) => isset($leave["{$user->id}|{$day}"])))]),
        ]);
    }

    public function saveShift(Request $request, ?int $id = null): JsonResponse
    {
        $shift = $id ? PlannedShift::findOrFail($id) : null;
        $shop = $shift ? $this->access->shop($this->me($request), $shift->shop_id) : $this->shop($request);
        $data = $request->validate(['user_id' => 'required|integer', 'date' => 'required|date_format:Y-m-d', 'start' => 'required|date_format:H:i', 'end' => 'required|date_format:H:i|different:start', 'note' => 'nullable|string|max:200']);

        return response()->json($this->json($request)->shift($this->roster->save($shop, $data, $shift)->load('shop')), $shift ? 200 : 201);
    }

    public function deleteShift(Request $request, int $id): JsonResponse
    {
        $shift = PlannedShift::findOrFail($id);
        $this->access->shop($this->me($request), $shift->shop_id);
        $this->roster->delete($shift);

        return $this->ok();
    }

    public function publishPlan(Request $request): JsonResponse
    {
        return response()->json(['published' => $this->roster->publish($this->shop($request), $this->week($request))]);
    }

    public function copyPlan(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d']);
        [$copied, $skipped] = $this->roster->copy($shop, Week::of($data['from']), Week::of($data['to']));

        return response()->json(['copied' => $copied, 'skipped' => $skipped]);
    }

    public function announcements(Request $request, News $news): JsonResponse
    {
        $json = $this->json($request);
        $page = $news->mine($this->me($request))->paginate(20);
        $audience = $news->audience($page->getCollection());

        return response()->json(['pages' => $page->lastPage(), 'announcements' => $page->getCollection()->map(fn (Announcement $row) => $json->announcement($row) + ['readers' => $row->readers, 'audience' => $audience[$row->id]])]);
    }

    public function saveAnnouncement(Request $request, News $news, ?int $id = null): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['title' => 'required|string|max:120', 'body' => 'required|string|max:5000'] + ($id ? [] : ['shop_id' => 'present|nullable|integer']));
        $row = $id ? $news->change($news->find($me, $id), $data['title'], $data['body'])
            : $news->write($me, $data['shop_id'] ? $this->access->shop($me, (int) $data['shop_id']) : null, $data['title'], $data['body']);

        return response()->json(['id' => $row->id], $id ? 200 : 201);
    }

    public function deleteAnnouncement(Request $request, News $news, int $id): JsonResponse
    {
        $news->find($this->me($request), $id)->delete();

        return $this->ok();
    }

    public function tasks(Request $request): JsonResponse
    {
        $date = $request->validate(['date' => 'nullable|date_format:Y-m-d'])['date'] ?? Week::today();

        return response()->json($this->tasks->forShop($this->shop($request), $date)->map(fn (StaffTask $task) => $this->json($request)->taskForManager($task, $date)));
    }

    public function saveTask(Request $request, ?int $id = null): JsonResponse
    {
        $task = $id ? StaffTask::findOrFail($id) : null;
        $shop = $task ? $this->access->shop($this->me($request), $task->shop_id) : $this->shop($request);

        return response()->json(['id' => $this->tasks->save($this->me($request), $shop, $request->validate(StaffTasks::rules()), $task)->id], $task ? 200 : 201);
    }

    public function deleteTask(Request $request, int $id): JsonResponse
    {
        $task = StaffTask::findOrFail($id);
        $this->access->shop($this->me($request), $task->shop_id);
        $task->delete();

        return $this->ok();
    }

    public function site(Request $request): JsonResponse
    {
        return $this->showSite(AttendanceSite::of($this->shop($request)));
    }

    public function saveSite(Request $request): JsonResponse
    {
        $site = AttendanceSite::of($this->shop($request));
        $site->update($request->validate(AttendanceSite::rules()));

        return $this->showSite($site);
    }

    public function newCode(Request $request): JsonResponse
    {
        $site = AttendanceSite::of($this->shop($request));
        $site->update(['code' => AttendanceSite::newCode()]);

        return $this->showSite($site);
    }

    private function showSite(AttendanceSite $site): JsonResponse
    {
        [$latitude, $longitude] = $site->position() ?? [null, null];

        return response()->json(['shop' => TeamJson::name($site->shop), 'code' => $site->code, 'url' => $site->url(), 'qr' => QrCode::svg($site->url(), 'QR code for attendance'),
            'latitude' => $latitude, 'longitude' => $longitude, 'from_address' => $site->isFromAddress(), 'radius' => $site->radius, 'late_after' => $site->late_after]);
    }

    /** @return array{bool, ?string} */
    private function decision(Request $request): array
    {
        $data = $request->validate(['approve' => 'required|boolean', 'answer' => 'nullable|string|max:255']);

        return [(bool) $data['approve'], $data['answer'] ?? null];
    }

    private function entry(Request $request, int $id): Attendance
    {
        $row = Attendance::findOrFail($id);
        $this->access->shop($this->me($request), $row->shop_id);

        return $row;
    }

    private function week(Request $request): Week
    {
        return Week::of($request->validate(['week' => 'nullable|date_format:Y-m-d'])['week'] ?? null);
    }

    private function shop(Request $request): Shop
    {
        return $this->access->shop($this->me($request), (int) $request->validate(['shop_id' => 'required|integer'])['shop_id']);
    }

    /** @return Collection<int, Shop> the one that was asked for, or all this manager looks after */
    private function shops(Request $request): Collection
    {
        return $request->filled('shop_id') ? new Collection([$this->shop($request)]) : $this->me($request)->accessibleShops();
    }

    private function me(Request $request): User
    {
        $user = $request->attributes->get('device')->user;
        if (! $this->access->isManager($user)) {
            throw new PosException('This is for managers.', 'no_access', 403);
        }

        return $user;
    }

    private function json(Request $request): TeamJson
    {
        return new TeamJson($this->me($request));
    }

    private function ok(): JsonResponse
    {
        return response()->json(['ok' => true]);
    }
}
