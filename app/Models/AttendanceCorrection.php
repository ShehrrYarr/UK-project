<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPerson;
use App\Models\Concerns\IsDecided;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An employee says that a time is wrong or missing. */
class AttendanceCorrection extends ShopModel
{
    use BelongsToPerson, IsDecided;

    protected function casts(): array
    {
        return ['before' => 'array', 'clock_in' => 'datetime', 'clock_out' => 'datetime', 'break_minutes' => 'integer', 'decided_at' => 'datetime'];
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }
}
