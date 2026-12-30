<?php

namespace App\Models;

class AttendanceBreak extends ShopModel
{
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}
