<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\AttendanceSite;
use App\Models\Shop;
use App\Models\StaffTaskRun;
use App\Services\Team\StaffTasks;
use App\Services\Team\Timesheets;
use App\Support\Week;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** What belongs to attendance but is not a page of the panel: the poster, the files for payroll and the pages for employees. */
class TeamPagesController extends Controller
{
    public function __construct(private TenantContext $context) {}

    /** Somebody scanned the poster with their camera instead of the app. */
    public function code(string $code): View
    {
        $site = AttendanceSite::with('shop')->firstWhere('code', $code);

        return view('team.message', ['title' => $site ? "Clock in at {$site->shop->name}" : 'This code is no longer used',
            'text' => $site ? 'Open the Fryline Attendance app on your phone and scan this code there.' : 'Ask your manager where the new code is.', 'loggedIn' => false]);
    }

    /** The website has nothing else for someone with the role "Staff". */
    public function myApp(): View
    {
        return view('team.message', ['title' => 'Hello '.Auth::guard('web')->user()->name,
            'text' => 'Your shifts, hours and tasks are in the Fryline Attendance app. Open it on your phone and sign in with the same email and password. The store link is '.url($this->context->tenant()->slug).'.', 'loggedIn' => true]);
    }

    public function poster(): View
    {
        $site = AttendanceSite::of($this->context->shop());

        return view('team.poster', ['site' => $site, 'tenant' => $this->context->tenant()]);
    }

    public function photo(Request $request, StaffTasks $tasks)
    {
        return $tasks->photo(Auth::guard('web')->user(), StaffTaskRun::findOrFail((int) $request->route('run')));
    }

    /** A week for Excel or a payroll program: one line per person, or every single time. */
    public function download(Request $request, Timesheets $timesheets): StreamedResponse
    {
        $data = $request->validate(['week' => 'nullable|date_format:Y-m-d', 'kind' => 'nullable|in:people,entries']);
        /** @var Shop $shop */
        $shop = $this->context->shop();
        $week = Week::of($data['week'] ?? null);
        $isEntries = ($data['kind'] ?? 'people') === 'entries';
        $rows = $isEntries ? $this->entries($timesheets, $shop, $week) : $this->people($timesheets, $shop, $week);

        return response()->streamDownload(function () use ($rows) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\u{FEFF}"); // so that Excel reads names with accents
            foreach ($rows as $row) {
                fputcsv($file, array_map(self::safe(...), $row), escape: '');
            }
            fclose($file);
        }, "hours-{$shop->code}-{$week->from()}".($isEntries ? '-times' : '').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function people(Timesheets $timesheets, Shop $shop, Week $week): iterable
    {
        yield ['Name', 'Email', 'Branch', 'Week from', 'Week to', 'Hours worked', 'Hours planned', 'Break hours', 'Times late', 'Times absent', 'Status'];
        foreach ($timesheets->week(Auth::guard('web')->user(), $shop, $week) as $row) {
            yield [$row['user']->name, $row['user']->email, $shop->name, $week->from(), $week->to(), self::decimal($row['worked']), self::decimal($row['planned']), self::decimal($row['breaks']),
                $row['late'], $row['absent'], ['approved' => 'Approved', 'to_check' => 'Something to check'][$row['state']] ?? 'Not approved'];
        }
    }

    private function entries(Timesheets $timesheets, Shop $shop, Week $week): iterable
    {
        yield ['Name', 'Email', 'Branch', 'Date', 'Clock in', 'Clock out', 'Break minutes', 'Hours worked', 'Late minutes', 'Status'];
        foreach ($timesheets->entries($shop, $week->from(), $week->to())->get() as $row) {
            /** @var Attendance $row */
            yield [$row->user->name, $row->user->email, $shop->name, $row->work_date->toDateString(), local_time($row->clock_in, 'H:i'), $row->clock_out ? local_time($row->clock_out, 'H:i') : '',
                $row->breakMinutes(), self::decimal($row->workedMinutes()), $row->late_minutes, ucfirst(str_replace('_', ' ', $row->state()))];
        }
    }

    /** Payroll programs want 7.50, not 7:30. */
    private static function decimal(int $minutes): string
    {
        return number_format($minutes / 60, 2, '.', '');
    }

    /** A name such as "=1+1" must stay text in a spreadsheet. */
    private static function safe(string|int $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', (string) $value) ? "'{$value}" : (string) $value;
    }
}
