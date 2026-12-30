<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Attendance;
use App\Models\AttendanceSite;
use App\Models\Device;
use App\Models\PlannedShift;
use App\Models\Shop;
use App\Models\StaffNotice;
use App\Models\StaffTaskRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Team\Roster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\BuildsTenants;
use Tests\TestCase;

/** The connection for the staff app, as docs/TEAM-API.md describes it. */
class TeamApiTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private const AT = ['latitude' => 51.5390, 'longitude' => -0.1426, 'accuracy' => 10];

    private Tenant $tenant;

    private Shop $shop;

    private Shop $other;

    private User $owner;

    private User $manager;

    private User $priya;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 09:00:00'); // a Wednesday, and winter time
        $this->tenant = $this->makeTenant('burger-craft');
        $this->context()->set($this->tenant);
        $this->shop = $this->makeShop('CAM', ['latitude' => 51.5390, 'longitude' => -0.1426]);
        $this->other = $this->makeShop('MAN', ['latitude' => 53.4794, 'longitude' => -2.2453]);
        $this->owner = $this->makeUser(UserRole::SuperAdmin);
        $this->manager = $this->makeUser(UserRole::ShopAdmin, $this->shop, ['name' => 'Aisha Khan']); // lists are sorted by name
        $this->priya = $this->makeUser(UserRole::Staff, $this->shop, ['name' => 'Priya Patel']);
    }

    private function login(User $user, ?string $phone = null, string $password = 'password'): TestResponse
    {
        return $this->postJson('/api/v1/login', ['app' => 'team', 'brand' => 'burger-craft', 'email' => $user->email, 'password' => $password,
            'device_id' => $phone ?? $this->phone($user), 'device_name' => 'Pixel']);
    }

    private function phone(User $user): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $user->id);
    }

    private function api(User $user, string $method, string $path, array $data = []): TestResponse
    {
        $token = $this->tokens[$user->id] ??= $this->login($user)->assertCreated()->json('token');
        $response = $this->withToken($token)->json($method, "/api/v1/team/{$path}", $data);
        $this->context()->set($this->tenant);

        return $response;
    }

    private function code(?Shop $shop = null): string
    {
        return AttendanceSite::of($shop ?? $this->shop)->code;
    }

    private function clock(User $user, string $action, array $also = []): TestResponse
    {
        return $this->api($user, 'POST', 'clock', $also + ['action' => $action, 'method' => 'qr', 'code' => $this->code(), 'request_id' => (string) Str::uuid()] + self::AT);
    }

    private function shift(User $user, string $start, string $end, ?string $date = '2026-12-30', bool $publish = true, ?Shop $shop = null): PlannedShift
    {
        $shift = app(Roster::class)->save($shop ?? $this->shop, ['user_id' => $user->id, 'date' => $date, 'start' => $start, 'end' => $end]);
        $shift->update(['published_at' => $publish ? now() : null]);

        return $shift;
    }

    public function test_everybody_signs_in_with_their_own_login_and_sees_their_own_half(): void
    {
        $this->login($this->priya, password: 'wrong')->assertUnprocessable();
        $this->login($this->priya)->assertCreated()->assertJson(['manager' => false, 'user' => ['role' => 'staff', 'role_label' => 'Staff'], 'brand' => ['slug' => 'burger-craft']]);
        $this->api($this->priya, 'GET', 'home')->assertOk()->assertJson(['manager' => false, 'clocks_in' => true, 'current' => null, 'shops' => [['id' => $this->shop->id]]]);
        $this->api($this->manager, 'GET', 'home')->assertOk()->assertJson(['manager' => true, 'clocks_in' => true]);
        $this->api($this->owner, 'GET', 'home')->assertOk()->assertJson(['manager' => true, 'clocks_in' => false])->assertJsonCount(2, 'shops');
        $this->clock($this->owner, 'in')->assertForbidden()->assertJson(['reason' => 'not_for_you']);

        // It stays signed in, unlike a till that never chose its shop, and cannot be used for one.
        $this->travel(3)->days();
        $this->api($this->priya, 'GET', 'home')->assertOk();
        $this->withToken($this->tokens[$this->priya->id])->getJson('/api/v1/pos/bundle')->assertForbidden()->assertJson(['reason' => 'wrong_app']);
        foreach (['today', 'people', 'requests', "plan?shop_id={$this->shop->id}", "site?shop_id={$this->shop->id}"] as $path) {
            $this->api($this->priya, 'GET', "manage/{$path}")->assertForbidden();
        }

        $this->priya->update(['is_active' => false]);
        $this->api($this->priya, 'GET', 'home')->assertForbidden()->assertJson(['reason' => 'no_access']);
    }

    public function test_an_employee_has_one_phone_until_a_manager_allows_another(): void
    {
        $this->api($this->priya, 'GET', 'home')->assertOk();
        $new = (string) Str::uuid();
        $this->login($this->priya, $new)->assertConflict()->assertJson(['reason' => 'other_phone']);
        $this->context()->set($this->tenant);
        $this->api($this->manager, 'GET', 'manage/requests')->assertOk()->assertJsonPath('phones.0.user.id', $this->priya->id);
        $this->api($this->manager, 'POST', "manage/phones/{$this->priya->id}", ['approve' => true])->assertOk();
        $this->api($this->priya, 'GET', 'home')->assertUnauthorized();
        $this->login($this->priya, $new)->assertCreated();

        // A lost phone: the next one is theirs.
        $this->api($this->manager, 'DELETE', "manage/phones/{$this->priya->id}")->assertOk();
        $this->login($this->priya)->assertCreated();

        // Managers use several phones, but clocking in on a strange one is marked.
        $this->api($this->manager, 'GET', 'home')->assertOk();
        $this->tokens[$this->manager->id] = $this->login($this->manager, (string) Str::uuid())->assertCreated()->json('token');
        $this->clock($this->manager, 'in')->assertCreated()->assertJsonPath('flags', ['other_phone']);
    }

    public function test_a_new_password_signs_the_phone_out_but_not_where_it_was_changed(): void
    {
        $this->api($this->priya, 'POST', 'password', ['current' => 'nope', 'new' => 'longer-one'])->assertUnprocessable()->assertJsonValidationErrors('current');
        $this->api($this->priya, 'POST', 'password', ['current' => 'password', 'new' => 'longer-one'])->assertOk();
        $this->api($this->priya, 'GET', 'home')->assertOk();
        $this->priya->refresh();
        request()->attributes->remove('device');
        $this->priya->update(['password' => 'from-the-office']);
        $this->api($this->priya, 'GET', 'home')->assertUnauthorized();
    }

    public function test_a_day_at_work_is_counted_without_the_breaks(): void
    {
        $this->shift($this->priya, '09:00', '17:00');
        $this->travelTo('2026-12-30 09:12:00');
        $id = (string) Str::uuid();
        $first = $this->clock($this->priya, 'in', ['request_id' => $id])->assertCreated()->assertJson(['state' => 'working', 'late_minutes' => 12, 'in_distance' => 0, 'flags' => []]);
        // The same press of the button again, after a lost connection.
        $this->clock($this->priya, 'in', ['request_id' => $id])->assertCreated()->assertJsonPath('id', $first->json('id'));
        $this->clock($this->priya, 'in')->assertConflict()->assertJson(['reason' => 'already_in', 'current' => ['id' => $first->json('id')]]);

        $this->travelTo('2026-12-30 12:00:00');
        $break = ['action' => 'start', 'request_id' => (string) Str::uuid()];
        $this->api($this->priya, 'POST', 'break', $break)->assertOk()->assertJson(['on_break' => true, 'state' => 'on_break']);
        $this->api($this->priya, 'POST', 'break', $break)->assertOk()->assertJsonCount(1, 'breaks');
        $this->api($this->priya, 'POST', 'break', ['request_id' => (string) Str::uuid()] + $break)->assertConflict()->assertJson(['reason' => 'already_on_break']);
        $this->travelTo('2026-12-30 12:30:00');
        $this->api($this->priya, 'POST', 'break', ['action' => 'end', 'request_id' => (string) Str::uuid()])->assertOk()->assertJson(['on_break' => false, 'break_minutes' => 30]);
        $this->travelTo('2026-12-30 16:42:00');
        $this->clock($this->priya, 'out')->assertOk()->assertJson(['state' => 'recorded', 'worked_minutes' => 420, 'break_minutes' => 30, 'left_early_minutes' => 18]);
        $this->clock($this->priya, 'out')->assertConflict()->assertJson(['reason' => 'not_in']);

        // Coming back is neither late nor early.
        $this->travelTo('2026-12-30 16:50:00');
        $this->clock($this->priya, 'in')->assertCreated()->assertJsonPath('late_minutes', 0);
        $this->travelTo('2026-12-30 17:01:00');
        $this->clock($this->priya, 'out')->assertOk()->assertJson(['worked_minutes' => 11, 'left_early_minutes' => 0]);
        $this->api($this->priya, 'GET', 'attendance?from=2026-12-28&to=2027-01-03')->assertOk()->assertJsonCount(1, 'days')->assertJsonPath('days.0.entries.0.left_early_minutes', 0)
            ->assertJson(['total' => ['worked_minutes' => 431, 'planned_minutes' => 480, 'approved_minutes' => 0]]);
        $this->api($this->priya, 'GET', 'attendance?from=2026-01-01&to=2026-12-31')->assertUnprocessable();
    }

    public function test_a_wrong_place_or_phone_never_stops_anybody_but_has_to_be_checked(): void
    {
        $this->clock($this->priya, 'in', ['code' => str_repeat('x', 32)])->assertNotFound()->assertJson(['reason' => 'unknown_code']);
        $this->clock($this->priya, 'in', ['code' => $this->code($this->other)])->assertForbidden()->assertJson(['reason' => 'other_branch']);

        // About 2 km away. The phone may be wrong by 100 metres at most, whatever it says.
        $this->clock($this->priya, 'in', ['latitude' => 51.5210, 'accuracy' => 5000])->assertCreated()->assertJson(['flags' => ['outside'], 'state' => 'working', 'needs_check' => true]);
        $out = $this->travelTo('2026-12-30 13:00:00') ?? $this->clock($this->priya, 'out', ['latitude' => null, 'longitude' => null, 'accuracy' => null, 'mocked' => true]);
        $id = $out->assertOk()->assertJson(['flags' => ['outside', 'no_location'], 'state' => 'to_check'])->json('id');

        $this->api($this->manager, 'GET', 'home')->assertJsonPath('counts.to_check', 1);
        $this->api($this->manager, 'GET', "manage/attendance?shop_id={$this->shop->id}&only=to_check")->assertOk()->assertJsonCount(1)->assertJsonPath('0.can_decide', true);
        $this->api($this->manager, 'POST', "manage/attendance/{$id}/check", ['accept' => false])->assertUnprocessable()->assertJson(['reason' => 'reason_needed']);
        $this->api($this->manager, 'POST', "manage/attendance/{$id}/check", ['accept' => false, 'reason' => 'You were at home'])->assertOk()->assertJson(['state' => 'rejected', 'worked_minutes' => 0]);
        $this->api($this->priya, 'GET', 'notices')->assertOk()->assertJsonPath('0.type', 'rejected');
        $this->api($this->manager, 'POST', "manage/attendance/{$id}/check", ['accept' => true])->assertOk()->assertJson(['state' => 'recorded', 'worked_minutes' => 240]);
        $this->api($this->manager, 'GET', "manage/attendance/{$id}/changes")->assertOk()->assertJsonCount(2)->assertJsonPath('0.reason', 'You were at home');

        // Two people on one phone.
        $friend = $this->makeUser(UserRole::Cashier, $this->shop);
        $this->tokens[$friend->id] = $this->login($friend, $this->phone($this->priya))->assertCreated()->json('token');
        $this->clock($friend, 'in')->assertCreated()->assertJsonPath('flags', ['shared_phone']);
        $this->assertContains('shared_phone', Attendance::find($id)->flags);
    }

    public function test_somebody_at_two_branches_leaves_where_they_came(): void
    {
        $this->priya->assignToShop($this->other);
        $there = ['code' => $this->code($this->other), 'latitude' => 53.4794, 'longitude' => -2.2453];
        $this->clock($this->priya, 'in', $there)->assertCreated()->assertJsonPath('shop.id', $this->other->id);
        $this->clock($this->priya, 'out')->assertConflict()->assertJson(['reason' => 'wrong_branch']);
        $this->clock($this->priya, 'out', $there)->assertOk();
        $this->api($this->manager, 'GET', "manage/attendance?shop_id={$this->other->id}")->assertForbidden()->assertJson(['reason' => 'no_access']);
        $this->api($this->owner, 'GET', "manage/attendance?shop_id={$this->other->id}")->assertOk()->assertJsonCount(1);
    }

    public function test_a_forgotten_clock_out_is_closed_after_fourteen_hours_and_needs_the_real_time(): void
    {
        $this->shift($this->priya, '09:00', '17:00');
        $id = $this->clock($this->priya, 'in')->json('id');
        $this->travelTo('2026-12-30 17:40:00');
        $this->artisan('team:tend')->assertSuccessful();
        $this->artisan('team:tend')->assertSuccessful();
        $this->assertSame(1, StaffNotice::where('type', 'still_in')->count());
        $this->travelTo('2026-12-30 23:01:00');
        $this->artisan('team:tend')->assertSuccessful();
        $this->api($this->manager, 'GET', "manage/attendance?shop_id={$this->shop->id}")->assertJsonPath('0.state', 'to_check')->assertJsonPath('0.worked_minutes', 840)->assertJsonPath('0.flags', ['auto_closed']);
        $this->api($this->manager, 'POST', "manage/attendance/{$id}/check", ['accept' => true])->assertUnprocessable()->assertJson(['reason' => 'time_needed']);

        // The employee says when they left, and the manager agrees.
        $ask = ['attendance_id' => $id, 'clock_in' => '2026-12-30T09:00', 'clock_out' => '2026-12-30T17:05', 'break_minutes' => 30, 'reason' => 'I forgot'];
        $request = $this->api($this->priya, 'POST', 'corrections', $ask)->assertCreated()->assertJson(['state' => 'waiting', 'before' => ['break_minutes' => 0]])->json('id');
        $this->api($this->priya, 'POST', 'corrections', $ask)->assertConflict()->assertJson(['reason' => 'already_waiting']);
        $this->api($this->manager, 'POST', "manage/corrections/{$request}", ['approve' => true])->assertOk();
        $this->api($this->manager, 'POST', "manage/corrections/{$request}", ['approve' => false])->assertConflict()->assertJson(['reason' => 'decided']);
        $row = $this->api($this->priya, 'GET', 'attendance?from=2026-12-30&to=2026-12-30')->json('days.0.entries.0');
        $this->assertSame([455, 30, 'recorded', true, 'qr', 'manual'], [$row['worked_minutes'], $row['break_minutes'], $row['state'], $row['changed'], $row['in_method'], $row['out_method']]);
    }

    public function test_only_a_super_admin_decides_about_a_shop_admins_own_hours(): void
    {
        $id = $this->clock($this->manager, 'in', ['latitude' => 51.4])->json('id');
        $this->travel(2)->hours();
        $this->clock($this->manager, 'out')->assertOk()->assertJsonPath('can_decide', false);
        $second = $this->makeUser(UserRole::ShopAdmin, $this->shop);
        foreach ([$this->manager, $second] as $admin) {
            $this->api($admin, 'POST', "manage/attendance/{$id}/check", ['accept' => true])->assertForbidden()->assertJson(['reason' => 'needs_super_admin']);
            $this->api($admin, 'POST', "manage/attendance/{$id}", ['clock_in' => '2026-12-30T06:00', 'clock_out' => '2026-12-30T11:00', 'reason' => 'x'])->assertForbidden();
        }
        $leave = $this->api($this->manager, 'POST', 'leave', ['type' => 'holiday', 'from' => '2027-01-04', 'to' => '2027-01-05'])->assertCreated()->assertJsonPath('days', 2)->json('id');
        $this->assertSame([$this->owner->id], StaffNotice::where('type', 'request')->pluck('user_id')->all());
        $this->api($this->manager, 'POST', "manage/leave/{$leave}", ['approve' => true])->assertForbidden();
        $this->api($this->owner, 'POST', "manage/leave/{$leave}", ['approve' => true])->assertOk();
        $this->api($this->owner, 'POST', "manage/attendance/{$id}/check", ['accept' => true])->assertOk()->assertJsonPath('state', 'recorded');
    }

    public function test_the_plan_is_seen_once_published_and_says_who_is_late_absent_or_on_leave(): void
    {
        $url = fn (string $path, string $also = '') => "manage/{$path}?shop_id={$this->shop->id}{$also}";
        $new = ['shop_id' => $this->shop->id, 'user_id' => $this->priya->id, 'date' => '2026-12-30', 'start' => '18:00', 'end' => '02:00'];
        $id = $this->api($this->manager, 'POST', 'manage/shifts', $new)->assertCreated()->assertJson(['minutes' => 480, 'published' => false, 'end' => '2026-12-31T02:00:00+00:00'])->json('id');
        $this->api($this->manager, 'POST', 'manage/shifts', ['start' => '20:00', 'end' => '21:00'] + $new)->assertConflict()->assertJson(['reason' => 'overlaps']);
        $this->api($this->manager, 'POST', 'manage/shifts', ['shop_id' => $this->other->id] + $new)->assertForbidden();
        $this->priya->assignToShop($this->other);
        $this->api($this->owner, 'POST', 'manage/shifts', ['shop_id' => $this->other->id] + $new)->assertConflict()->assertJson(['reason' => 'works_elsewhere']);
        $this->api($this->priya, 'GET', 'shifts')->assertOk()->assertJsonCount(0);
        $this->api($this->manager, 'GET', $url('plan'))->assertOk()->assertJson(['unpublished' => 1])->assertJsonCount(7, 'days');
        $this->api($this->manager, 'POST', 'manage/plan/publish', ['shop_id' => $this->shop->id, 'week' => '2026-12-30'])->assertOk()->assertJson(['published' => 1]);
        $this->api($this->priya, 'GET', 'shifts')->assertJsonCount(1)->assertJsonPath('0.status', 'coming');
        $this->api($this->priya, 'GET', 'home')->assertJsonPath('counts.notices', 1)->assertJsonPath('today.shifts.0.id', $id);

        $this->travelTo('2026-12-30 18:04:00');
        $this->api($this->manager, 'GET', $url('today'))->assertJsonPath('people.0.status', 'coming');
        $this->travelTo('2026-12-30 18:06:00');
        $this->api($this->manager, 'GET', 'manage/today')->assertJsonPath('shops.0.late', 1)->assertJsonMissingPath('people');
        $this->travelTo('2026-12-31 02:01:00');
        $this->api($this->priya, 'GET', 'shifts')->assertJsonPath('0.status', 'absent');
        $this->api($this->manager, 'GET', $url('timesheet'))->assertJson(['people' => [['absent' => 0], ['absent' => 1, 'planned_minutes' => 480, 'state' => 'open']]]);

        // Copied to next week, where one day is a holiday.
        $leave = $this->api($this->priya, 'POST', 'leave', ['type' => 'holiday', 'from' => '2027-01-06', 'to' => '2027-01-06'])->json('id');
        $this->api($this->manager, 'POST', "manage/leave/{$leave}", ['approve' => true, 'answer' => 'Enjoy'])->assertOk();
        $this->api($this->manager, 'POST', 'manage/plan/copy', ['shop_id' => $this->shop->id, 'from' => '2026-12-30', 'to' => '2027-01-06'])->assertOk()->assertJson(['copied' => 0])->assertJsonPath('skipped.0.name', 'Priya Patel');
        // Called off again, so now it fits.
        $this->api($this->manager, 'POST', "manage/leave/{$leave}", ['approve' => false])->assertOk();
        $this->api($this->manager, 'POST', 'manage/plan/copy', ['shop_id' => $this->shop->id, 'from' => '2026-12-30', 'to' => '2027-01-06'])->assertJson(['copied' => 1, 'skipped' => []]);
        $this->api($this->manager, 'DELETE', "manage/shifts/{$id}")->assertOk();
        $this->api($this->priya, 'GET', 'shifts')->assertJsonCount(0);
    }

    public function test_a_week_is_approved_only_when_nothing_is_open(): void
    {
        $week = ['shop_id' => $this->shop->id, 'week' => '2026-12-30'];
        $leo = $this->makeUser(UserRole::Kitchen, $this->shop, ['name' => 'Leo']);
        $hours = ['clock_in' => '2026-12-29T09:00', 'clock_out' => '2026-12-29T17:00', 'break_minutes' => 30, 'reason' => 'Phone was broken'];
        foreach ([$this->priya, $leo] as $person) {
            $id = $this->api($this->manager, 'POST', 'manage/attendance', $hours + $week + ['user_id' => $person->id])->assertCreated()->assertJson(['worked_minutes' => 450, 'in_method' => 'manual'])->json('id');
        }
        $this->api($this->manager, 'POST', 'manage/attendance', $hours + $week + ['user_id' => $leo->id])->assertConflict()->assertJson(['reason' => 'overlaps']);
        $this->api($this->manager, 'POST', 'manage/attendance', ['clock_out' => '2026-12-31T17:00'] + $hours + $week + ['user_id' => $leo->id])->assertUnprocessable()->assertJson(['reason' => 'in_future']);
        $this->clock($this->priya, 'in')->assertCreated();
        $this->api($this->manager, 'POST', 'manage/timesheet/approve', $week)->assertOk()->assertJson(['approved' => 1, 'skipped' => [['name' => 'Priya Patel']]]);
        $this->api($this->manager, 'GET', "manage/timesheet?shop_id={$this->shop->id}")->assertJsonPath('total.worked_minutes', 900);

        $this->api($this->manager, 'POST', "manage/attendance/{$id}", ['clock_in' => '2026-12-29T10:00'] + $hours)->assertConflict()->assertJson(['reason' => 'approved']);
        $this->api($leo, 'POST', 'corrections', ['attendance_id' => $id] + $hours)->assertConflict()->assertJson(['reason' => 'approved']);
        $this->api($this->manager, 'POST', 'manage/timesheet/reopen', $week + ['user_id' => $leo->id])->assertOk();
        $this->api($this->manager, 'POST', "manage/attendance/{$id}", ['clock_in' => '2026-12-29T10:00'] + $hours)->assertOk()->assertJson(['worked_minutes' => 390, 'state' => 'recorded']);
        $this->api($this->manager, 'GET', "manage/attendance/{$id}/changes")->assertJsonCount(4)->assertJsonPath('3.before.clock_in', '2026-12-29T09:00:00+00:00');
    }

    public function test_tasks_are_ticked_off_by_name_with_a_private_photo(): void
    {
        Storage::fake('local');
        $task = ['shop_id' => $this->shop->id, 'title' => 'Clean the fryer', 'lines' => ['Drain oil', 'Scrub'], 'for' => 'branch', 'repeat' => 'weekdays', 'weekdays' => [3], 'starts_on' => '2026-12-28', 'due' => '10:00', 'needs_photo' => true];
        $id = $this->api($this->manager, 'POST', 'manage/tasks', $task)->assertCreated()->json('id');
        $this->api($this->manager, 'POST', 'manage/tasks', ['for' => 'people'] + $task)->assertUnprocessable();
        $day = ['date' => '2026-12-30'];
        $this->api($this->priya, 'GET', 'tasks')->assertJsonCount(1)->assertJson([['overdue' => false, 'done' => false, 'lines' => [['id' => 1, 'checked' => false], ['id' => 2]]]]);
        $this->api($this->priya, 'GET', 'tasks?date=2026-12-31')->assertJsonCount(0);
        $this->api($this->priya, 'POST', "tasks/{$id}/check", $day + ['checked' => [1, 99]])->assertOk()->assertJsonPath('lines.0.checked', true);
        $this->api($this->priya, 'POST', "tasks/{$id}/done", $day + ['checked' => [1]])->assertUnprocessable()->assertJson(['reason' => 'lines_open']);
        $this->api($this->priya, 'POST', "tasks/{$id}/done", $day + ['checked' => [1, 2]])->assertUnprocessable()->assertJson(['reason' => 'photo_needed']);
        $this->api($this->priya, 'POST', "tasks/{$id}/done", $day + ['checked' => [1, 2], 'photo' => UploadedFile::fake()->create('a.svg', 5, 'image/svg+xml')])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $photo = $this->api($this->priya, 'POST', "tasks/{$id}/done", $day + ['checked' => [1, 2], 'photo' => UploadedFile::fake()->image('fryer.jpg')])
            ->assertOk()->assertJson(['done' => true, 'done_by' => ['name' => 'Priya Patel']])->json('photo');
        $path = Str::after($photo, 'team/');

        $leo = $this->makeUser(UserRole::Kitchen, $this->shop);
        $far = $this->makeUser(UserRole::ShopAdmin, $this->other);
        $this->api($leo, 'POST', "tasks/{$id}/done", $day + ['checked' => [1, 2]])->assertConflict()->assertJson(['reason' => 'already_done']);
        $this->api($leo, 'POST', "tasks/{$id}/undo", $day)->assertForbidden();
        $this->api($leo, 'GET', $path)->assertOk();
        $this->api($far, 'GET', $path)->assertNotFound();
        $this->api($far, 'POST', "manage/tasks/{$id}", $task)->assertForbidden();
        $this->getJson("/api/v1/team/{$path}", ['Authorization' => ''])->assertUnauthorized();
        $this->context()->set($this->tenant);
        $this->api($this->manager, 'GET', "manage/tasks?shop_id={$this->shop->id}")->assertJsonPath('0.runs.0.user.name', 'Priya Patel')->assertJsonPath('0.done_count', 1);

        // A deleted task stays in the days before.
        $this->travelTo('2026-12-31 09:00:00');
        $this->api($this->manager, 'DELETE', "manage/tasks/{$id}")->assertOk();
        $this->api($this->manager, 'GET', "manage/tasks?shop_id={$this->shop->id}&date=2026-12-30")->assertJsonCount(1);
        $this->travelTo('2027-04-05 09:00:00');
        $this->artisan('team:tend', ['--tidy' => true])->assertSuccessful();
        $this->context()->set($this->tenant);
        $this->assertNull(StaffTaskRun::sole()->photo_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_task_for_people_is_done_by_each_of_them(): void
    {
        $leo = $this->makeUser(UserRole::Kitchen, $this->shop);
        $id = $this->api($this->manager, 'POST', 'manage/tasks', ['shop_id' => $this->shop->id, 'title' => 'Read the hygiene rules', 'for' => 'people', 'user_ids' => [$this->priya->id, $leo->id], 'repeat' => 'once', 'starts_on' => '2026-12-30'])->assertCreated()->json('id');
        $this->api($this->priya, 'POST', "tasks/{$id}/done", ['date' => '2026-12-30'])->assertOk()->assertJsonPath('done', true);
        $this->api($leo, 'GET', 'tasks')->assertJsonPath('0.done', false);
        $this->api($this->manager, 'GET', 'tasks')->assertJsonCount(0);
        $this->api($this->priya, 'POST', "tasks/{$id}/undo", ['date' => '2026-12-30'])->assertOk()->assertJsonPath('done', false);
        $this->travel(3)->days();
        $this->api($leo, 'POST', "tasks/{$id}/done", ['date' => '2026-12-30'])->assertConflict()->assertJson(['reason' => 'too_late']);
    }

    public function test_announcements_reach_a_branch_or_all_of_them(): void
    {
        $this->api($this->manager, 'POST', 'manage/announcements', ['shop_id' => null, 'title' => 'Hello', 'body' => 'All'])->assertForbidden()->assertJson(['reason' => 'needs_super_admin']);
        $all = $this->api($this->owner, 'POST', 'manage/announcements', ['shop_id' => null, 'title' => 'Hello', 'body' => 'All'])->assertCreated()->json('id');
        $this->api($this->owner, 'POST', 'manage/announcements', ['shop_id' => $this->other->id, 'title' => 'Manchester', 'body' => 'Only you'])->assertCreated();
        $mine = $this->api($this->manager, 'POST', 'manage/announcements', ['shop_id' => $this->shop->id, 'title' => 'Camden', 'body' => 'Only us'])->assertCreated()->json('id');
        $this->api($this->priya, 'GET', 'announcements')->assertOk()->assertJsonCount(2, 'announcements')->assertJsonPath('announcements.0.title', 'Camden')->assertJsonPath('announcements.0.read', false);
        $this->api($this->priya, 'GET', 'home')->assertJsonPath('counts.announcements', 2);
        $this->api($this->priya, 'POST', "announcements/{$all}/read")->assertOk();
        $this->api($this->priya, 'POST', "announcements/{$all}/read")->assertOk();
        $this->api($this->priya, 'GET', 'home')->assertJsonPath('counts.announcements', 1);
        $this->api($this->manager, 'GET', 'manage/announcements')->assertJsonCount(1, 'announcements')->assertJsonPath('announcements.0.audience', 2);
        $this->api($this->owner, 'GET', 'manage/announcements')->assertJsonPath('announcements.2.readers', 1);
        $this->api($this->manager, 'DELETE', "manage/announcements/{$all}")->assertNotFound();
        $this->api($this->manager, 'DELETE', "manage/announcements/{$mine}")->assertOk();
        $this->api($this->priya, 'POST', 'notices/read')->assertOk();
        $this->api($this->priya, 'GET', 'home')->assertJsonPath('counts.notices', 0);
    }

    public function test_a_new_code_ends_the_old_stickers_and_the_position_can_be_set(): void
    {
        $url = "manage/site?shop_id={$this->shop->id}";
        $old = $this->api($this->manager, 'GET', $url)->assertOk()->assertJson(['from_address' => true, 'radius' => 150])->json();
        $this->assertStringEndsWith("/burger-craft/clock/{$old['code']}", $old['url']);
        $this->api($this->manager, 'POST', $url, ['latitude' => 51.55, 'longitude' => -0.14, 'radius' => 20, 'late_after' => 0])->assertUnprocessable();
        $this->api($this->manager, 'POST', $url, ['latitude' => 51.55, 'longitude' => -0.14, 'radius' => 80, 'late_after' => 0])->assertOk()->assertJson(['from_address' => false, 'latitude' => 51.55]);
        $this->api($this->manager, 'POST', "manage/site/new-code?shop_id={$this->shop->id}")->assertOk();
        $this->clock($this->priya, 'in', ['code' => $old['code']])->assertNotFound()->assertJson(['reason' => 'unknown_code']);
        $this->clock($this->priya, 'in')->assertCreated()->assertJsonPath('flags', ['outside']);
    }

    public function test_nothing_of_another_brand_can_be_reached(): void
    {
        $id = $this->clock($this->priya, 'in')->json('id');
        $rival = $this->makeTenant('rival');
        [$boss, $code] = $this->context()->runAs($rival, function () {
            $shop = $this->makeShop('RIV');

            return [$this->makeUser(UserRole::SuperAdmin), AttendanceSite::of($shop)->code];
        });
        $this->clock($this->priya, 'out', ['code' => $code])->assertNotFound()->assertJson(['reason' => 'unknown_code']);
        $token = $this->postJson('/api/v1/login', ['app' => 'team', 'brand' => 'rival', 'email' => $boss->email, 'password' => 'password', 'device_id' => (string) Str::uuid(), 'device_name' => 'X'])->assertCreated()->json('token');
        foreach (["manage/attendance/{$id}/changes" => 404, "manage/attendance?shop_id={$this->shop->id}" => 403, "manage/site?shop_id={$this->shop->id}" => 403] as $path => $status) {
            $this->withToken($token)->getJson("/api/v1/team/{$path}")->assertStatus($status);
        }
        $this->withToken($token)->postJson("/api/v1/team/manage/attendance/{$id}/check", ['accept' => true])->assertNotFound();
        $this->withToken($token)->deleteJson("/api/v1/team/manage/phones/{$this->priya->id}")->assertForbidden();
        $this->context()->set($this->tenant);
        $this->assertSame(1, Device::signedIn()->where('user_id', $this->priya->id)->count());
    }
}
