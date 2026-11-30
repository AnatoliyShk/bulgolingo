<?php

namespace Tests\Feature;

use App\Support\CacheFallback;
use LogicException;
use RedisException;
use Tests\TestCase;

class CacheFallbackTest extends TestCase
{
    public function test_a_working_store_returns_the_call_result(): void
    {
        $this->assertSame('cached', app(CacheFallback::class)->attempt(fn () => 'cached', 'fallback'));
    }

    /**
     * The first failure is reported and answered with the fallback; the
     * calls after it, within the cooldown, never reach the store, so a page
     * does not wait out the connection retries once per cache call.
     */
    public function test_an_outage_returns_the_fallback_and_spares_the_store_during_the_cooldown(): void
    {
        $fallback = app(CacheFallback::class);
        $calls = 0;
        $down = function () use (&$calls) {
            $calls++;

            throw new RedisException('Connection refused');
        };

        $this->assertSame('db', $fallback->attempt($down, 'db'));
        $this->assertSame('db', $fallback->attempt($down, fn () => 'db'));
        $this->assertNull($fallback->attempt(fn () => 'never run'));
        $this->assertSame(1, $calls);
    }

    public function test_an_error_that_is_not_an_outage_is_thrown(): void
    {
        $this->expectException(LogicException::class);

        app(CacheFallback::class)->attempt(fn () => throw new LogicException('bug'), 'fallback');
    }
}
