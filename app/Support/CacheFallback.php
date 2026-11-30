<?php

namespace App\Support;

use Closure;
use Illuminate\Container\Attributes\Singleton;
use RedisException;

/**
 * Lets a cache service treat an unreachable Redis as a cache miss rather than
 * an error, so an outage costs freshness and speed, never the page. Every
 * cache service shares the one instance, which is what lets the first failure
 * spare the rest: the Redis connection retries with backoff before it gives
 * up, and a page making several cache calls would otherwise wait that out on
 * each of them.
 *
 * Only RedisException counts as an outage; anything else is a bug and is
 * thrown as usual.
 *
 * shortcut: a write skipped during an outage (a forget, an increment) leaves
 * that entry stale until its own TTL, as no invalidation can reach a store
 * that is down; add a flush-on-recovery step if outages become routine.
 */
#[Singleton]
final class CacheFallback
{
    /**
     * How long the store is left alone after a failure before it is tried
     * again. Long enough to cover the rest of one request; short enough that
     * a long-lived worker (Octane, queue) goes back to the cache soon after
     * Redis recovers.
     */
    private const COOLDOWN_SECONDS = 10;

    private ?int $downUntil = null;

    /**
     * Runs $call against the cache store and returns its result. While the
     * store is down, returns $fallback instead (resolved with value(), so a
     * closure is only run when needed): on the failure itself, which is
     * reported once, and without trying the store at all for the cooldown
     * after it. The cooldown runs on the monotonic clock, as it measures
     * elapsed time rather than when anything happened.
     */
    public function attempt(Closure $call, mixed $fallback = null): mixed
    {
        if ($this->downUntil !== null && hrtime(true) < $this->downUntil) {
            return value($fallback);
        }

        try {
            return $call();
        } catch (RedisException $e) {
            report($e);

            $this->downUntil = hrtime(true) + self::COOLDOWN_SECONDS * 1_000_000_000;

            return value($fallback);
        }
    }
}
