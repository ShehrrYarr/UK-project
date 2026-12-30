<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPerson;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One time somebody was at work, from clocking in to clocking out. */
class Attendance extends ShopModel
{
    use BelongsToPerson;

    /** What a manager has to look at, in words for everybody. */
    public const FLAGS = [
        'outside' => 'The phone was not at the branch.',
        'no_location' => 'The phone did not send its location.',
        'fake_location' => 'The phone sent a fake location.',
        'shared_phone' => 'Somebody else used this phone on the same day.',
        'other_phone' => 'This is not the phone they normally use.',
        'auto_closed' => 'They never clocked out. Enter the real time.',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date:Y-m-d', 'clock_in' => 'datetime', 'clock_out' => 'datetime', 'in_distance' => 'integer', 'out_distance' => 'integer',
            'break_minutes' => 'integer', 'worked_minutes' => 'integer', 'late_minutes' => 'integer', 'early_minutes' => 'integer',
            'flags' => 'array', 'needs_check' => 'boolean', 'is_changed' => 'boolean',
            'approved_at' => 'datetime', 'rejected_at' => 'datetime', 'reminded_at' => 'datetime',
        ];
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(AttendanceBreak::class)->orderBy('started_at')->orderBy('id');
    }

    public function changes(): HasMany
    {
        return $this->hasMany(AttendanceChange::class);
    }

    public function plannedShift(): BelongsTo
    {
        return $this->belongsTo(PlannedShift::class);
    }

    public function scopeAtWork(Builder $query): void
    {
        $query->whereNull('clock_out')->whereNull('rejected_at');
    }

    /** Hours that count: closed or not, but not rejected. */
    public function scopeCounts(Builder $query): void
    {
        $query->whereNull('rejected_at');
    }

    public function scopeToCheck(Builder $query): void
    {
        $query->where('needs_check', true)->whereNotNull('clock_out')->whereNull('rejected_at');
    }

    public function isAtWork(): bool
    {
        return $this->clock_out === null && $this->rejected_at === null;
    }

    public function currentBreak(): ?AttendanceBreak
    {
        return $this->breaks->firstWhere('ended_at', null);
    }

    public function state(): string
    {
        return match (true) {
            $this->rejected_at !== null => 'rejected',
            $this->clock_out === null => $this->currentBreak() ? 'on_break' : 'working',
            $this->needs_check => 'to_check',
            $this->approved_at !== null => 'approved',
            default => 'recorded',
        };
    }

    /** Break time so far, or the final number once it is closed. */
    public function breakMinutes(?CarbonInterface $now = null): int
    {
        if ($this->clock_out !== null) {
            return $this->break_minutes;
        }
        $now ??= now();

        return intdiv($this->breaks->sum(fn (AttendanceBreak $break) => max(0, ($break->ended_at ?? $now)->getTimestamp() - $break->started_at->getTimestamp())), 60);
    }

    public function workedMinutes(?CarbonInterface $now = null): int
    {
        if ($this->rejected_at !== null) {
            return 0;
        }
        if ($this->clock_out !== null) {
            return $this->worked_minutes;
        }

        return max(0, intdiv(($now ?? now())->getTimestamp() - $this->clock_in->getTimestamp(), 60) - $this->breakMinutes($now));
    }

    /** @param  list<string>  $flags */
    public function addFlags(array $flags): void
    {
        if ($flags !== []) {
            $this->flags = array_values(array_unique([...$this->flags ?? [], ...$flags]));
            $this->needs_check = true;
        }
    }
}
