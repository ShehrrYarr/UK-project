<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Something to do at a branch: once, every day or on some weekdays, by everybody together or by certain people. */
class StaffTask extends ShopModel
{
    use SoftDeletes;

    public const REPEATS = ['once' => 'Once', 'daily' => 'Every day', 'weekdays' => 'On some weekdays'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'weekdays' => 'array', 'for_branch' => 'boolean', 'needs_photo' => 'boolean', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function people(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'staff_task_people');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(StaffTaskRun::class);
    }

    /** Could be due on that day. isOn() decides about weekdays. A deleted task stays in the days before. */
    public function scopeAround(Builder $query, string $date): void
    {
        $after = CarbonImmutable::parse($date, tenant_timezone())->addDay()->utc();
        $query->withTrashed()->where('starts_on', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))
            ->where(fn (Builder $q) => $q->where('repeats', '!=', 'once')->orWhere('starts_on', $date))
            ->where(fn (Builder $q) => $q->whereNull('deleted_at')->orWhere('deleted_at', '>=', $after));
    }

    public function isOn(string $date): bool
    {
        return $this->repeats !== 'weekdays' || in_array(CarbonImmutable::parse($date)->isoWeekday(), $this->weekdays ?? [], true);
    }
}
