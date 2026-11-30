<?php

namespace App\Services;

use App\Support\CacheFallback;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\Repository;

/**
 * The stats page's leaderboard rows, shared by every viewer. Without an index
 * on users.experience the query behind them scans and sorts the whole users
 * table, so it runs once per TTL rather than once per view.
 *
 * Nothing invalidates the entry: XP changes on almost every completion, and
 * forgetting it there would leave it nearly always cold. A rank, name or
 * avatar change, or a deleted user, shows up within the 30-minute TTL instead.
 */
#[Singleton]
class TopUsersCacheService
{
    private const KEY = 'stats:top_users';

    private const TTL_SECONDS = 1800;

    public function __construct(
        private readonly Repository $store,
        private readonly CacheFallback $fallback,
    ) {}

    /**
     * The cached rows, or $rows() run and cached when there are none. $rows
     * returns plain arrays rather than models, so the entry never depends on
     * how the User model serializes. An unreachable store reads as a miss
     * and skips the write (CacheFallback), so the leaderboard then comes
     * straight from the database.
     *
     * @param  Closure(): array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public function remember(Closure $rows): array
    {
        $cached = $this->fallback->attempt(fn () => $this->store->get(self::KEY));

        if (is_array($cached)) {
            return $cached;
        }

        $fresh = $rows();

        $this->fallback->attempt(fn () => $this->store->put(self::KEY, $fresh, self::TTL_SECONDS));

        return $fresh;
    }
}
