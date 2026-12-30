<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSite;
use App\Models\Device;
use App\Models\LeaveRequest;
use App\Models\PlannedShift;
use App\Models\Shop;
use App\Models\StaffPhone;
use App\Models\StaffTask;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Team\StaffRequests;
use App\Services\Team\Timesheets;
use App\Support\Week;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\BuildsTenants;
use Tests\TestCase;

/** Attendance on the website, for managers. */
class TeamPagesTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private Shop $shop;

    private Shop $other;

    private User $owner;

    private User $manager;

    private User $priya;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 12:00:00');
        $this->tenant = $this->makeTenant('burger-craft');
        $this->context()->set($this->tenant);
        URL::defaults(['tenant_slug' => 'burger-craft']);
        $this->shop = $this->makeShop('CAM');
        $this->other = $this->makeShop('MAN');
        $this->owner = $this->makeUser(UserRole::SuperAdmin);
        $this->manager = $this->makeUser(UserRole::ShopAdmin, $this->shop);
        $this->priya = $this->makeUser(UserRole::Staff, $this->shop, ['name' => 'Priya Patel']);
    }

    /** Opens a page's component as somebody who is in the shop. */
    private function page(string $name, ?User $as = null, bool $inShop = true)
    {
        $this->actingAs($as ?? $this->manager, 'web');
        $this->context()->set($this->tenant, $inShop ? $this->shop : null);
        URL::defaults(['shop' => $this->shop->id]);

        return Volt::test($name);
    }

    private function hours(User $user, string $in, string $out, array $also = []): Attendance
    {
        $row = app(Timesheets::class)->enter($this->owner, $this->shop, $user, Week::moment($in), Week::moment($out), 0, 'Test');
        $row->update($also);

        return $row;
    }

    public function test_only_managers_of_the_branch_open_the_pages(): void
    {
        $pages = ['attendance', 'attendance?tab=hours', 'attendance?tab=requests', 'plan', 'tasks', 'announcements', 'clock-code', 'clock-code/print', 'attendance/download'];
        foreach ($pages as $page) {
            $this->actingAs($this->manager, 'web')->get("/burger-craft/shops/{$this->shop->id}/{$page}")->assertOk();
            $this->actingAs($this->priya, 'web')->get("/burger-craft/shops/{$this->shop->id}/{$page}")->assertForbidden();
        }
        $this->actingAs($this->manager, 'web')->get("/burger-craft/shops/{$this->other->id}/attendance")->assertForbidden();
        $this->actingAs($this->manager, 'web')->get('/burger-craft/attendance')->assertForbidden();
        $this->actingAs($this->owner, 'web')->get('/burger-craft/attendance')->assertOk()->assertSee('Shop CAM')->assertSee('Shop MAN');
        $this->actingAs($this->owner, 'web')->get('/burger-craft/announcements')->assertOk();
    }

    public function test_someone_with_the_role_staff_is_sent_to_the_app(): void
    {
        $this->actingAs($this->priya, 'web')->get('/burger-craft/home')->assertRedirect('/burger-craft/my-app');
        $this->get("/burger-craft/shops/{$this->shop->id}")->assertRedirect();
        $this->get('/burger-craft/my-app')->assertOk()->assertSee('Hello Priya Patel')->assertSee('Fryline Attendance app');
        $this->get("/burger-craft/shops/{$this->shop->id}/pos")->assertForbidden();
        $this->get("/burger-craft/shops/{$this->shop->id}/kitchen")->assertForbidden();
        $this->get('/burger-craft/clock/'.AttendanceSite::of($this->shop)->code)->assertOk()->assertSee('Clock in at Shop CAM');
        $this->get('/burger-craft/clock/'.str_repeat('a', 32))->assertOk()->assertSee('no longer used');
    }

    public function test_head_office_adds_staff_without_a_pin_and_a_new_password_signs_the_phone_out(): void
    {
        $this->page('tenant.staff', $this->owner, false)->call('edit')->set('form', ['name' => 'Cleo Clean', 'email' => 'cleo@example.com', 'role' => 'staff', 'shops' => [$this->shop->id], 'password' => 'password1', 'pin' => '', 'is_active' => true])->call('save')->assertHasNoErrors();
        $cleo = User::firstWhere('email', 'cleo@example.com');
        $this->assertSame(UserRole::Staff, $cleo->role);
        Device::signIn($cleo, Device::TEAM, '11111111-1111-4111-8111-111111111111', 'Pixel');
        $this->page('tenant.staff', $this->owner, false)->call('edit', $cleo->id)->set('form.password', 'password2')->call('save')->assertHasNoErrors();
        $this->assertSame(0, Device::signedIn()->where('user_id', $cleo->id)->count());
    }

    public function test_a_manager_checks_corrects_and_approves_hours(): void
    {
        $far = $this->hours($this->priya, '2026-12-29T09:00', '2026-12-29T17:00', ['flags' => ['outside'], 'needs_check' => true, 'in_distance' => 900]);
        $open = $this->hours($this->priya, '2026-12-28T09:00', '2026-12-28T23:00', ['flags' => ['auto_closed'], 'needs_check' => true]);
        $page = $this->page('shop.team.attendance')->assertSee('900 metres away')->assertSee('never clocked out');
        $page->call('accept', $far->id);
        $this->assertSame('recorded', $far->fresh('breaks')->state());
        $page->call('accept', $open->id)->assertDispatched('toast', type: 'error');
        $page->call('edit', $open->id)->assertSet('form.clock_out', '')->call('save')->assertHasErrors(['form.clock_out', 'form.reason'])
            ->set('form.clock_out', '2026-12-28T17:30')->set('form.break_minutes', '30')->set('form.reason', 'Priya told me')->call('save')->assertHasNoErrors();
        $this->assertSame(480, $open->fresh()->worked_minutes);

        $page->set('tab', 'hours')->call('showPerson', $this->priya->id)->assertSee('16h 00m')->call('showHistory', $open->id)->assertSee('Priya told me');
        $page->call('approve', $this->priya->id)->assertDispatched('toast', type: 'success');
        $this->assertSame('approved', $open->fresh('breaks')->state());
        $page->call('edit', $open->id)->set('form.reason', 'Again')->call('save')->assertDispatched('toast', type: 'error');
        $page->call('reopen', $this->priya->id)->call('askWhy', 'attendance', $far->id)->set('reason', 'Not there')->call('reject');
        $this->assertSame('rejected', $far->fresh('breaks')->state());

        // The manager's own hours wait for the owner, who approves everybody at once.
        $this->hours($this->manager, '2026-12-29T09:00', '2026-12-29T17:00');
        $page->call('approve')->assertDispatched('toast', type: 'warning');
        $this->page('shop.team.attendance', $this->owner)->set('tab', 'hours')->call('approve')->assertDispatched('toast', type: 'success');
        $this->assertSame(2, Attendance::whereNotNull('approved_at')->count());

        // Nothing of another branch.
        $this->context()->set($this->tenant);
        $this->priya->assignToShop($this->other);
        $foreign = app(Timesheets::class)->enter($this->owner, $this->other, $this->priya, Week::moment('2026-12-27T09:00'), Week::moment('2026-12-27T10:00'), 0, 'x');
        $this->expectException(ModelNotFoundException::class);
        $this->page('shop.team.attendance')->call('accept', $foreign->id);
    }

    public function test_requests_are_answered(): void
    {
        $requests = app(StaffRequests::class);
        $time = $requests->askForTime($this->priya, null, $this->shop, Week::moment('2026-12-29T09:00'), Week::moment('2026-12-29T17:00'), 30, 'Forgot my phone');
        $leave = $requests->askForLeave($this->priya, 'holiday', '2027-01-04', '2027-01-08', null);
        StaffPhone::create(['user_id' => $this->priya->id, 'uuid' => '11111111-1111-4111-8111-111111111111', 'name' => 'Old', 'since' => now(), 'waiting_uuid' => '22222222-2222-4222-8222-222222222222', 'waiting_name' => 'New Pixel', 'waiting_since' => now()]);
        $page = $this->page('shop.team.attendance')->set('tab', 'requests')->assertSee('Forgot my phone')->assertSee('New Pixel')->assertSee('5 days');
        $page->call('approveRequest', 'time', $time->id)->call('approveRequest', 'leave', $leave->id)->call('approveRequest', 'phone', $this->priya->id);
        $this->assertSame(450, Attendance::sole()->worked_minutes);
        $this->assertSame(AttendanceCorrection::APPROVED, $time->fresh()->state);
        $this->assertSame('New Pixel', StaffPhone::sole()->name);
        $page->call('askWhy', 'leave', $leave->id)->set('reason', 'Too busy')->call('reject')->assertDispatched('toast', type: 'success');
        $this->assertSame([LeaveRequest::REJECTED, 'Too busy'], [$leave->fresh()->state, $leave->fresh()->answer]);
        $this->page('shop.team.clock-code')->call('forgetPhone', $this->priya->id);
        $this->assertNull(StaffPhone::sole()->uuid);
    }

    public function test_a_week_is_planned_copied_and_published(): void
    {
        $page = $this->page('shop.team.plan')->call('add', (string) $this->priya->id, '2026-12-31')->set('form.start', '10:00')->set('form.end', '18:00')->call('save')->assertHasNoErrors()->assertSee('10:00 - 18:00')->assertSee('still a draft');
        $page->call('add', (string) $this->priya->id, '2026-12-31')->set('form.start', '12:00')->call('save')->assertDispatched('toast', type: 'error');
        $page->call('publish')->assertDontSee('still a draft');
        $page->set('week', '2027-01-04')->call('copyLastWeek')->assertSee('10:00 - 18:00');
        $this->assertSame(1, PlannedShift::whereNull('published_at')->count());
        $copy = PlannedShift::whereNull('published_at')->sole();
        $this->assertSame('2027-01-07', $copy->work_date->toDateString());
        $page->call('edit', $copy->id)->set('form.end', '20:00')->call('save')->assertSee('10:00 - 20:00')->call('edit', $copy->id)->call('delete');
        $this->assertSame(1, PlannedShift::count());
    }

    public function test_tasks_and_announcements_are_written(): void
    {
        $page = $this->page('shop.team.tasks')->call('edit')->set('form.title', 'Clean the fryer')->set('form.lines', "Drain oil\nScrub\n")->set('form.repeat', 'weekdays')->call('save')->assertHasErrors('form.weekdays')
            ->assertSet('form.lines', "Drain oil\nScrub\n")->set('form.weekdays', ['3'])->set('form.due', '21:00')->call('save')->assertHasNoErrors()->assertSee('Drain oil');
        $task = StaffTask::sole();
        $this->assertSame([['id' => 1, 'text' => 'Drain oil'], ['id' => 2, 'text' => 'Scrub']], $task->lines);
        $page->call('edit', $task->id)->set('form.lines', "Scrub\nDry")->call('save');
        $this->assertSame([['id' => 2, 'text' => 'Scrub'], ['id' => 3, 'text' => 'Dry']], $task->fresh()->lines);
        $page->set('date', '2026-12-31')->assertSee('No tasks for this day')->set('date', 'nonsense')->assertSee('Clean the fryer')->call('delete', $task->id);
        $this->assertSoftDeleted($task);

        $this->page('tenant.announcements')->call('edit')->set('form.title', 'Rota')->set('form.body', 'New rota')->call('save')->assertHasNoErrors();
        $this->assertSame($this->shop->id, Announcement::sole()->shop_id);
        $this->page('tenant.announcements', $this->owner, false)->assertSee('0 of 2')->call('edit')->set('form.title', 'All')->set('form.body', 'Everybody')->call('save');
        $this->assertNull(Announcement::latest('id')->first()->shop_id);
        $this->page('tenant.announcements')->assertSee('Rota')->assertDontSee('Everybody');
    }

    public function test_the_position_and_a_new_code(): void
    {
        $old = AttendanceSite::of($this->shop)->code;
        $this->page('shop.team.attendance')->assertSee('does not know where this branch is');
        $this->page('shop.team.clock-code')->assertSee('There is no position yet')->call('save')->assertHasErrors('form.latitude')
            ->set('form.latitude', '51.5')->set('form.longitude', '-0.1')->set('form.radius', '100')->call('save')->assertHasNoErrors()->assertDontSee('There is no position yet')->call('newCode');
        $site = AttendanceSite::where('shop_id', $this->shop->id)->sole();
        $this->assertNotSame($old, $site->code);
        $this->assertSame([51.5, 100], [$site->latitude, $site->radius]);
    }

    public function test_the_file_for_payroll_is_safe_to_open(): void
    {
        $this->priya->update(['name' => '=cmd|calc']);
        $this->hours($this->priya, '2026-12-29T09:00', '2026-12-29T16:30');
        $this->actingAs($this->manager, 'web');
        $people = $this->get("/burger-craft/shops/{$this->shop->id}/attendance/download?week=2026-12-30")->assertOk()->assertDownload('hours-CAM-2026-12-28.csv')->streamedContent();
        $this->assertStringContainsString("'=cmd|calc", $people);
        $this->assertStringContainsString('7.50', $people);
        $entries = $this->get("/burger-craft/shops/{$this->shop->id}/attendance/download?week=2026-12-30&kind=entries")->streamedContent();
        $this->assertStringContainsString('2026-12-29,09:00,16:30,0,7.50', $entries);
    }
}
