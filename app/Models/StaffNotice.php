<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPerson;
use App\Tenancy\TenantContext;

/** A line behind the bell in the staff app. */
class StaffNotice extends TenantModel
{
    use BelongsToPerson;

    protected function casts(): array
    {
        return ['target' => 'array', 'read_at' => 'datetime'];
    }

    /**
     * @param  iterable<int>  $userIds
     * @param  array<string, mixed>  $target  screen, id, date
     */
    public static function send(iterable $userIds, string $type, string $title, ?string $body = null, array $target = []): void
    {
        $row = ['tenant_id' => app(TenantContext::class)->tenantId(), 'type' => $type, 'title' => mb_substr($title, 0, 120), 'body' => $body === null ? null : mb_substr($body, 0, 500),
            'target' => json_encode((object) $target), 'created_at' => now(), 'updated_at' => now()];
        foreach (array_chunk(array_unique([...$userIds]), 200) as $ids) {
            self::query()->toBase()->insert(array_map(fn (int $id) => ['user_id' => $id] + $row, $ids));
        }
    }
}
