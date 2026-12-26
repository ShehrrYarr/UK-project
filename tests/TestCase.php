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
    }
}
