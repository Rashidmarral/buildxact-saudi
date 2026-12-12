<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;

abstract class TestCase extends BaseTestCase
{
    /**
     * PHPUnit runs every test in one long-lived PHP process, so the
     * 'array' cache driver's storage (phpunit.xml's CACHE_STORE) would
     * otherwise survive from one test into the next — RefreshDatabase
     * resets the database between tests but has no idea the cache
     * exists at all. Setting::get()'s per-key cache (and
     * DbOverlayTranslationLoader's) is correctly invalidated on write
     * within a single test, but a value cached by one test would
     * silently leak into a later, unrelated test that never touches
     * that key itself and expects the default instead.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }
}
