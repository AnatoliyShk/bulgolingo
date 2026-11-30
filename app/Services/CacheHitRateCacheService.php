<?php

namespace App\Services;

use App\Support\CacheFallback;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\Repository;

#[Singleton]
class CacheHitRateCacheService
{
    private const HITS_KEY = 'metrics:cache_hits';

    private const MISSES_KEY = 'metrics:cache_misses';

    public function __construct(
        private readonly Repository $store,
        private readonly CacheFallback $fallback,
    ) {}

    /**
     * Counted on every tracked cache read, so a count lost while Redis is
     * down (CacheFallback) is skipped rather than failing the read it
     * measures.
     */
    public function recordHit(): void
    {
        $this->fallback->attempt(fn () => $this->store->increment(self::HITS_KEY));
    }

    /**
     * As recordHit(), for a miss.
     */
    public function recordMiss(): void
    {
        $this->fallback->attempt(fn () => $this->store->increment(self::MISSES_KEY));
    }

    /**
     * @return array{hits: int, misses: int}
     */
    public function get(): array
    {
        return [
            'hits' => (int) $this->store->get(self::HITS_KEY, 0),
            'misses' => (int) $this->store->get(self::MISSES_KEY, 0),
        ];
    }
}
