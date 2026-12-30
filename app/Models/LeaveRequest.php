<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPerson;
use App\Models\Concerns\IsDecided;
use Illuminate\Database\Eloquent\Builder;

class LeaveRequest extends TenantModel
{
    use BelongsToPerson, IsDecided;

    public const TYPES = ['holiday' => 'Holiday', 'sick' => 'Sick', 'other' => 'Other'];

    protected function casts(): array
    {
        return ['from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d', 'decided_at' => 'datetime'];
    }

    public function scopeTouching(Builder $query, string $from, string $to): void
    {
        $query->where('from_date', '<=', $to)->where('to_date', '>=', $from);
    }

    public function days(): int
    {
        return (int) round($this->from_date->diffInDays($this->to_date)) + 1;
    }
}
