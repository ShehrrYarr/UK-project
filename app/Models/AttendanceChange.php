<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPerson;

/** Who altered somebody's hours. Only ever added to. */
class AttendanceChange extends ShopModel
{
    use BelongsToPerson;

    public const UPDATED_AT = null;

    public const LABELS = ['created' => 'Entered by hand', 'corrected' => 'Corrected', 'accepted' => 'Checked and accepted', 'rejected' => 'Rejected',
        'approved' => 'Hours approved', 'reopened' => 'Opened again', 'auto_closed' => 'Closed after 14 hours'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];
    }
}
