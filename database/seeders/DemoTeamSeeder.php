<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceSite;
use App\Models\PlannedShift;
use App\Models\Shop;
use App\Models\StaffTask;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Team\Roster;
use App\Services\Team\StaffRequests;
use App\Services\Team\StaffTasks;
use App\Services\Team\Timesheets;
use App\Support\DemoLogins;
use App\Support\Week;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Attendance for the demo brand: last week approved, this week half worked, next week planned, and a few things for the
 * manager to decide. It can be added to a demo that is already there, and does nothing the second time.
 */
class DemoTeamSeeder extends Seeder
{
    /** Email before the @, start and end, and the weekdays they work. */
    private const PLAN = [
        'CAM' => [['camden.admin', '09:00', '17:00', [1, 2, 3, 4, 5]], ['camden.cashier', '10:00', '18:00', [1, 2, 3, 5, 6]], ['camden.kitchen', '10:00', '18:30', [2, 3, 4, 5, 6]],
            ['camden.driver', '16:00', '22:00', [3, 4, 5, 6, 7]], ['camden.staff', '07:00', '11:00', [1, 2, 3, 4, 5, 6, 7]]],
        'MAN' => [['manchester.admin', '09:00', '17:00', [1, 2, 3, 4, 5]], ['manchester.cashier', '11:00', '19:00', [2, 3, 4, 5, 6]]],
    ];

    /** Minutes early or late, in turn. */
    private const DRIFT = [-4, 2, -7, 0, 11, -2, 3, -5];

    /** Middle of each area, because the demo's addresses are made up. */
    private const POSITIONS = ['CAM' => [51.5390, -0.1426], 'MAN' => [53.4794, -2.2453]];

    public function __construct(private TenantContext $context, private Roster $roster, private Timesheets $timesheets, private StaffRequests $requests, private StaffTasks $tasks) {}

    public function run(): void
    {
        $tenant = Tenant::where('is_demo', true)->sole();
        $this->context->runAs($tenant, function () {
            if (AttendanceSite::whereNotNull('latitude')->exists() || PlannedShift::exists()) {
                return;
            }
            $owner = $this->person('owner');
            foreach (self::PLAN as $code => $plan) {
                $shop = Shop::where('code', $code)->firstOrFail();
                [$latitude, $longitude] = self::POSITIONS[$code];
                AttendanceSite::of($shop)->update(compact('latitude', 'longitude'));
                if ($code === 'CAM' && ! User::where('email', DemoLogins::ALL['staff']['email'])->exists()) {
                    $sam = new User(['name' => 'Sam Reid', 'email' => DemoLogins::ALL['staff']['email'], 'password' => DemoLogins::PASSWORD, 'is_active' => true]);
                    $sam->role = UserRole::Staff;
                    $sam->save();
                    $sam->assignToShop($shop);
                }
                $this->shifts($shop, $plan);
                $this->timesheets->approve($owner, $shop, Week::of()->shift(-1));
            }
            $this->rest(Shop::where('code', 'CAM')->firstOrFail(), $owner);
        });
    }

    private function shifts(Shop $shop, array $plan): void
    {
        $turn = 0;
        foreach ([-1, 0, 1] as $weeks) {
            foreach (Week::of()->shift($weeks)->days() as $i => $date) {
                foreach ($plan as [$email, $start, $end, $weekdays]) {
                    $user = User::where('email', "{$email}@burgercraft.co.uk")->first();
                    if ($user === null || ! in_array($i + 1, $weekdays, true)) {
                        continue;
                    }
                    $shift = $this->roster->save($shop, ['user_id' => $user->id, 'date' => $date, 'start' => $start, 'end' => $end]);
                    if ($weeks < 1) {
                        $shift->update(['published_at' => $shift->starts_at->copy()->subDays(5)]);
                        $this->work($shift, $turn++);
                    }
                }
            }
        }
    }

    /** What really happened on a shift that has begun. */
    private function work(PlannedShift $shift, int $turn): void
    {
        $in = $shift->starts_at->toImmutable()->addMinutes(self::DRIFT[$turn % 8]);
        $out = $shift->ends_at->toImmutable()->addMinutes(self::DRIFT[($turn + 3) % 8]);
        if ($in->isFuture()) {
            return;
        }
        $isOver = $out->isPast();
        $break = $shift->minutes() > 300 ? 30 : 0;
        $row = Attendance::create(['shop_id' => $shift->shop_id, 'user_id' => $shift->user_id, 'planned_shift_id' => $shift->id, 'work_date' => $shift->work_date->toDateString(),
            'clock_in' => $in, 'in_method' => $turn % 3 ? 'qr' : 'nfc', 'in_distance' => 6 + $turn % 25]
            + ($isOver ? ['clock_out' => $out, 'out_method' => $turn % 3 ? 'qr' : 'nfc', 'out_distance' => 9 + $turn % 20, 'break_minutes' => $break,
                'worked_minutes' => intdiv($out->getTimestamp() - $in->getTimestamp(), 60) - $break] : []));
        $pause = $in->addMinutes(200);
        if ($break && $pause->isPast()) {
            $row->breaks()->create(['shop_id' => $row->shop_id, 'started_at' => $pause, 'ended_at' => $pause->addMinutes($break)->isPast() ? $pause->addMinutes($break) : null]);
        }
        $this->roster->measure($shift->id);
    }

    private function rest(Shop $camden, User $owner): void
    {
        $aisha = $this->person('manager');
        $sam = $this->person('staff');
        $priya = $this->person('cashier');
        $today = CarbonImmutable::parse(Week::today());

        // For the manager to look at.
        $far = Attendance::where('user_id', $priya->id)->whereNotNull('clock_out')->whereNull('approved_at')->latest('clock_in')->first();
        if ($far) {
            $far->addFlags(['outside']);
            $far->fill(['in_distance' => 640])->save();
        }
        $monday = Week::of()->monday;
        $this->requests->askForLeave($this->person('kitchen'), 'holiday', $monday->addDays(16)->toDateString(), $monday->addDays(18)->toDateString(), 'Visiting family');
        $this->requests->askForTime($sam, null, $camden, Week::moment($monday->subDays(16)->toDateString().' 07:00'), Week::moment($monday->subDays(16)->toDateString().' 09:30'), 0, 'I helped with the delivery and forgot to clock in');

        $task = ['for' => 'branch', 'repeat' => 'daily', 'starts_on' => $today->subDays(7)->toDateString()];
        $opening = $this->tasks->save($aisha, $camden, $task + ['title' => 'Open the shop', 'lines' => ['Turn on the fryers', 'Check the fridge temperatures', 'Wipe the tables', 'Fill the drinks fridge'], 'due' => '10:30']);
        $this->tasks->save($aisha, $camden, $task + ['title' => 'Clean the fryers', 'details' => 'Only when the oil is cold.', 'lines' => ['Drain the oil', 'Scrub the baskets', 'Wipe the outside'], 'due' => '22:30', 'needs_photo' => true]);
        $this->tasks->save($aisha, $camden, ['for' => 'people', 'user_ids' => [$sam->id, $priya->id], 'repeat' => 'once', 'title' => 'Read the allergen list', 'details' => 'It has changed for the new menu.'] + $task + ['starts_on' => $today->toDateString()]);
        $this->finish($opening, $sam, $today->subDay()->toDateString());

        foreach ([[null, $owner, 'Welcome to Fryline Attendance', 'Clock in with the QR code by the staff door. Your shifts, hours and tasks are here in the app.'],
            [$camden->id, $aisha, 'New uniforms are here', 'Please take yours from the office before Friday.']] as [$shopId, $by, $title, $body]) {
            Announcement::create(['shop_id' => $shopId, 'user_id' => $by->id, 'title' => $title, 'body' => $body]);
        }
    }

    private function finish(StaffTask $task, User $by, string $date): void
    {
        $task->runs()->create(['shop_id' => $task->shop_id, 'user_id' => $by->id, 'person_id' => 0, 'work_date' => $date, 'checked' => array_column($task->lines, 'id'), 'done_at' => Week::moment("{$date} 09:40")]);
    }

    private function person(string $role): User
    {
        return User::where('email', DemoLogins::ALL[$role]['email'])->firstOrFail();
    }
}
