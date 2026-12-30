<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPerson;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How far a task is on one day. */
class StaffTaskRun extends ShopModel
{
    use BelongsToPerson;

    /** Pictures are kept this long. */
    public const PHOTO_DAYS = 90;

    /** The app makes pictures smaller; the server only refuses what is still too big. */
    public const PHOTO_KB = 3072;

    protected $attributes = ['checked' => '[]'];

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d', 'checked' => 'array', 'done_at' => 'datetime'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(StaffTask::class, 'staff_task_id')->withTrashed();
    }
}
