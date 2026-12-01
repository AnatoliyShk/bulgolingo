<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Redis;

abstract class TestCase extends BaseTestCase
{
    /**
     * Empties the default Redis database before each test. It holds the
     * sliding-window rate-limit counters, which outlive the test that made
     * them: without this, a second run within a minute starts over the limits
     * and gets 429s. phpunit.xml points it at a database (14) only the tests
     * use, so the dev app's data is untouched.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Redis::connection()->flushdb();
    }
}
