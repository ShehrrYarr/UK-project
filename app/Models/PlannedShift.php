<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPerson;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** When somebody should work. Employees see it once the week is published. */
class PlannedShift extends ShopModel
{
    use BelongsToPerson;

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'published_at' => 'datetime'];
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function scopePublished(Builder $query): void
    {
        $query->whereNotNull('published_at');
    }

    public function minutes(): int
    {
        return intdiv($this->ends_at->getTimestamp() - $this->starts_at->getTimestamp(), 60);
    }
}
