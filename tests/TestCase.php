<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        // Each test rolls back what it wrote, so tables that are already up to date can be reused.
        if (getenv('KEEP_SCHEMA') === '1') {
            RefreshDatabaseState::$migrated = true;
        }

        parent::setUp();

        // Orders write a small public file (ShopPulse), which must not end up between the real uploads.
        config(['filesystems.disks.public.root' => sys_get_temp_dir().'/usfms-tests-'.getmypid()]);

        // Midday in the UK, so "25 minutes ago" is never yesterday's business.
        $this->travelTo(now('Europe/London')->setTime(12, 0)->utc());
    }
}
