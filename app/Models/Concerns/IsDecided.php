<?php

namespace App\Models\Concerns;

use App\Exceptions\PosException;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** For requests that a manager approves or rejects once. */
trait IsDecided
{
    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    public function scopeWaiting(Builder $query): void
    {
        $query->where('state', self::WAITING);
    }

    public function mustBeWaiting(): void
    {
        if ($this->state !== self::WAITING) {
            throw new PosException('This request has already been decided.', 'decided', 409);
        }
    }

    public function decide(User $by, bool $approve, ?string $answer): void
    {
        $this->update(['state' => $approve ? self::APPROVED : self::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'answer' => $answer]);
    }
}
