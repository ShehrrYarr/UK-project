<?php

namespace App\Services\Team;

use App\Exceptions\PosException;
use App\Models\Shop;
use App\Models\StaffNotice;
use App\Models\StaffTask;
use App\Models\StaffTaskRun;
use App\Models\User;
use App\Support\Week;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Tasks and checklists. A task for the branch is done once by whoever gets to it; one for people is done by each of them. */
class StaffTasks
{
    /** Private, so a picture is only shown to people who may see the task. */
    private const DISK = 'local';

    public function __construct(private TeamAccess $access, private TenantContext $context) {}

    /** @return array<string, string> for a task from a form or the app */
    public static function rules(string $prefix = ''): array
    {
        $rules = [
            'title' => 'required|string|max:120', 'details' => 'nullable|string|max:2000', 'lines' => 'nullable|array|max:50', 'lines.*' => 'nullable|string|max:200',
            'for' => 'required|in:branch,people', 'user_ids' => "required_if:{$prefix}for,people|array", 'user_ids.*' => 'integer',
            'repeat' => 'required|in:once,daily,weekdays', 'weekdays' => "required_if:{$prefix}repeat,weekdays|array", 'weekdays.*' => 'integer|between:1,7',
            'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => "nullable|date_format:Y-m-d|after_or_equal:{$prefix}starts_on", 'due' => 'nullable|date_format:H:i', 'needs_photo' => 'boolean',
        ];

        return array_combine(array_map(fn (string $key) => $prefix.$key, array_keys($rules)), $rules);
    }

    /** @param  array<string, mixed>  $data  title, details, lines (texts), for, user_ids, repeat, weekdays, starts_on, ends_on, due, needs_photo */
    public function save(User $by, Shop $shop, array $data, ?StaffTask $task = null): StaffTask
    {
        $people = $data['for'] === 'people' ? $this->access->staffOf($shop)->whereKey($data['user_ids'] ?? [])->pluck('id')->all() : [];
        if ($data['for'] === 'people' && $people === []) {
            throw new PosException('Choose who should do this.', 'nobody_chosen');
        }
        $isNew = $task === null;

        return DB::transaction(function () use ($by, $shop, $data, $task, $people, $isNew) {
            $task ??= new StaffTask(['shop_id' => $shop->id, 'created_by' => $by->id]);
            $task->fill([
                'title' => $data['title'], 'details' => ($data['details'] ?? '') ?: null, 'lines' => $this->lines($data['lines'] ?? [], $task->lines ?? []),
                'for_branch' => $data['for'] === 'branch', 'repeats' => $data['repeat'], 'weekdays' => $data['repeat'] === 'weekdays' ? array_values(array_unique(array_map(intval(...), $data['weekdays'] ?? []))) : null,
                'starts_on' => $data['starts_on'], 'ends_on' => $data['repeat'] === 'once' ? null : (($data['ends_on'] ?? '') ?: null), 'due' => ($data['due'] ?? '') ?: null, 'needs_photo' => (bool) ($data['needs_photo'] ?? false),
            ])->save();
            $had = $isNew ? [] : $task->people()->pluck('users.id')->all();
            $task->people()->sync(array_fill_keys($people, ['tenant_id' => $task->tenant_id]));
            // Tasks for the whole branch are simply there; only people chosen by name hear about it.
            StaffNotice::send(array_diff($people, $had, [$by->id]), 'task', 'You have a new task', $task->title, ['screen' => 'task', 'id' => $task->id, 'date' => $task->starts_on->toDateString()]);

            return $task;
        });
    }

    /**
     * A person's tasks for one day, each with how far it is in "run".
     *
     * @param  iterable<int>  $shopIds
     * @return Collection<int, StaffTask>
     */
    public function forPerson(User $user, iterable $shopIds, string $date): Collection
    {
        $tasks = StaffTask::with('shop')->around($date)->whereIn('shop_id', [...$shopIds])
            ->where(fn ($query) => $query->where('for_branch', true)->orWhereHas('people', fn ($people) => $people->whereKey($user->id)))
            ->with(['runs' => fn ($query) => $query->with('user')->where('work_date', $date)->whereIn('person_id', [0, $user->id])])->get();

        return $this->sorted($tasks->filter->isOn($date)->each(fn (StaffTask $task) => $task->setRelation('run', $task->runs->firstWhere('person_id', $task->for_branch ? 0 : $user->id))));
    }

    /** @return Collection<int, StaffTask> all tasks of a branch on one day, with everybody's runs */
    public function forShop(Shop $shop, string $date): Collection
    {
        return $this->sorted(StaffTask::with(['shop', 'people', 'runs' => fn ($query) => $query->with('user')->where('work_date', $date)])
            ->around($date)->where('shop_id', $shop->id)->get()->filter->isOn($date));
    }

    /** One of the person's own tasks on a day. */
    public function find(User $user, int $id, string $date): StaffTask
    {
        return $this->forPerson($user, $user->accessibleShops()->modelKeys(), $date)->firstWhere('id', $id)
            ?? throw new PosException('This task is not there any more.', 'not_found', 404);
    }

    /** @param  list<int>  $checked */
    public function check(User $user, int $id, string $date, array $checked): StaffTask
    {
        return $this->change($user, $id, $date, function (StaffTask $task, StaffTaskRun $run) use ($checked) {
            $this->mustBeOpen($run);
            $run->checked = $this->known($task, $checked);
        });
    }

    /** @param  list<int>  $checked */
    public function done(User $user, int $id, string $date, array $checked, ?string $note, ?UploadedFile $photo): StaffTask
    {
        return $this->change($user, $id, $date, function (StaffTask $task, StaffTaskRun $run) use ($checked, $note, $photo) {
            $this->mustBeOpen($run);
            $checked = $this->known($task, $checked);
            if (count($checked) < count($task->lines)) {
                throw new PosException('Tick every line first.', 'lines_open');
            }
            if ($task->needs_photo && $photo === null) {
                throw new PosException('This task needs a photo.', 'photo_needed');
            }
            $run->fill(['checked' => $checked, 'note' => $note ?: null, 'done_at' => now(), 'photo_path' => $photo?->store("team/{$this->context->tenantId()}/tasks", self::DISK) ?: null]);
        });
    }

    public function undo(User $user, int $id, string $date): StaffTask
    {
        return $this->change($user, $id, $date, function (StaffTask $task, StaffTaskRun $run) use ($user) {
            if ($run->done_at === null) {
                return;
            }
            if ($run->user_id !== $user->id) {
                throw new PosException("{$run->user->name} did this. Only they can take it back.", 'no_access', 403);
            }
            $this->deletePhoto($run);
            $run->fill(['done_at' => null, 'photo_path' => null, 'note' => null]);
        });
    }

    /** The picture of a task, for whoever may see the task. */
    public function photo(User $user, StaffTaskRun $run)
    {
        $isAllowed = $user->accessibleShops()->contains('id', $run->shop_id) && ($this->access->isManager($user) || in_array($run->person_id, [0, $user->id], true));
        abort_unless($isAllowed && $run->photo_path && Storage::disk(self::DISK)->exists($run->photo_path), 404);

        return Storage::disk(self::DISK)->response($run->photo_path, headers: ['Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Pictures of kitchens are not kept for ever. Runs for one brand. */
    public function deleteOldPhotos(): void
    {
        StaffTaskRun::whereNotNull('photo_path')->where('work_date', '<', now()->subDays(StaffTaskRun::PHOTO_DAYS)->toDateString())->chunkById(200, fn ($runs) => $runs->each(function (StaffTaskRun $run) {
            $this->deletePhoto($run);
            $run->update(['photo_path' => null]);
        }));
    }

    public function isOverdue(StaffTask $task, string $date): bool
    {
        return $date < Week::today() || ($task->due !== null && Week::moment("{$date} {$task->due}")->isPast());
    }

    private function change(User $user, int $id, string $date, callable $do): StaffTask
    {
        // Until the end of the next day, because a night shift finishes after midnight.
        if ($date > Week::today() || $date < CarbonImmutable::parse(Week::today())->subDay()->toDateString()) {
            throw new PosException('This task can only be ticked off on its own day.', 'too_late', 409);
        }
        $task = $this->find($user, $id, $date);
        DB::transaction(function () use ($user, $task, $date, $do) {
            StaffTask::withTrashed()->lockForUpdate()->findOrFail($task->id); // two people may tick the same list
            $key = ['staff_task_id' => $task->id, 'work_date' => $date, 'person_id' => $task->for_branch ? 0 : $user->id];
            $run = StaffTaskRun::with('user')->where($key)->first() ?? new StaffTaskRun($key + ['shop_id' => $task->shop_id]);
            $do($task, $run);
            $run->fill(['user_id' => $user->id])->save();
        });

        return $this->find($user, $id, $date);
    }

    private function mustBeOpen(StaffTaskRun $run): void
    {
        if ($run->done_at !== null) {
            throw new PosException("{$run->user->name} already did this.", 'already_done', 409);
        }
    }

    /**
     * @param  list<int>  $checked
     * @return list<int>
     */
    private function known(StaffTask $task, array $checked): array
    {
        return array_values(array_intersect(array_column($task->lines, 'id'), array_map(intval(...), $checked)));
    }

    /**
     * A line that stays keeps its number, so what is ticked today stays ticked.
     *
     * @param  list<string>  $texts
     * @param  list<array{id: int, text: string}>  $old
     * @return list<array{id: int, text: string}>
     */
    private function lines(array $texts, array $old): array
    {
        $ids = array_column($old, 'id', 'text');
        $next = max([0, ...$ids]);
        $lines = [];
        foreach (array_unique(array_filter(array_map(trim(...), $texts), fn (string $text) => $text !== '')) as $text) {
            $lines[] = ['id' => $ids[$text] ?? ++$next, 'text' => $text];
        }

        return $lines;
    }

    private function deletePhoto(StaffTaskRun $run): void
    {
        if ($run->photo_path) {
            Storage::disk(self::DISK)->delete($run->photo_path);
        }
    }

    private function sorted(Collection $tasks): Collection
    {
        return $tasks->sortBy(fn (StaffTask $task) => [$task->due ?? '99', $task->title])->values();
    }
}
