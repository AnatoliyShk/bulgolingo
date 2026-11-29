<?php

namespace Tests\Feature;

use App\Services\SiteSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class SlidingWindowThrottleTest extends TestCase
{
    use RefreshDatabase;

    // A fresh path per run keeps the counter keys of earlier runs out of the window.
    public function test_rejects_requests_over_the_limit_with_retry_after(): void
    {
        $path = '/throttle-test-'.Str::random(12);
        Route::get($path, fn () => 'ok')->middleware('throttle:2,1');

        $this->get($path)->assertOk()->assertHeader('X-RateLimit-Remaining', 1);
        $this->get($path)->assertOk()->assertHeader('X-RateLimit-Remaining', 0);

        $rejected = $this->get($path)->assertStatus(429);
        $this->assertGreaterThanOrEqual(1, (int) $rejected->headers->get('Retry-After'));
    }

    // An unreachable Redis lets an ordinary throttled route through.
    public function test_a_redis_outage_lets_ordinary_routes_through(): void
    {
        $path = '/throttle-test-'.Str::random(12);
        Route::get($path, fn () => 'ok')->middleware('throttle:2,1');
        Redis::shouldReceive('connection')->andThrow(new \RuntimeException('redis down'));

        $this->get($path)->assertOk();
    }

    // The tutor is public and every reply is a paid model call, so an unreachable Redis refuses it rather than leaving it unlimited.
    public function test_a_redis_outage_refuses_the_tutor(): void
    {
        app(SiteSettingsService::class)->update([SiteSettingsService::TUTOR_BOT_ENABLED => true]);
        Redis::shouldReceive('connection')->andThrow(new \RuntimeException('redis down'));

        $this->post(route('tutor.ask'), ['question' => 'How do I say hello?'])->assertStatus(503);
    }
}
