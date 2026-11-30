<?php

namespace Tests\Feature;

use App\Services\TopUsersCacheService;
use App\Support\CacheFallback;
use Illuminate\Contracts\Cache\Repository;
use Mockery;
use RedisException;
use Tests\TestCase;

class TopUsersCacheTest extends TestCase
{
    /**
     * With Redis unreachable the rows come from the query itself, every
     * time, and the store is not tried again during the cooldown, neither
     * for the write nor for the next read.
     */
    public function test_rows_come_from_the_query_when_the_store_is_down(): void
    {
        $store = Mockery::mock(Repository::class);
        $store->shouldReceive('get')->once()->andThrow(new RedisException('Connection refused'));
        $store->shouldNotReceive('put');

        $cache = new TopUsersCacheService($store, new CacheFallback);
        $queries = 0;
        $rows = function () use (&$queries) {
            $queries++;

            return [['id' => 1, 'name' => 'Leader', 'experience' => 300, 'avatar_path' => null]];
        };

        $this->assertSame('Leader', $cache->remember($rows)[0]['name']);
        $this->assertSame('Leader', $cache->remember($rows)[0]['name']);
        $this->assertSame(2, $queries);
    }

    /**
     * A miss runs the query once and keeps the rows for 30 minutes.
     */
    public function test_a_miss_caches_the_rows_for_thirty_minutes(): void
    {
        $store = Mockery::mock(Repository::class);
        $store->shouldReceive('get')->once()->with('stats:top_users')->andReturnNull();
        $store->shouldReceive('put')->once()->with('stats:top_users', Mockery::type('array'), 1800);

        $rows = (new TopUsersCacheService($store, new CacheFallback))->remember(fn () => [['id' => 1]]);

        $this->assertSame([['id' => 1]], $rows);
    }
}
