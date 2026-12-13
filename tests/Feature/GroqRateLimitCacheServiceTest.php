<?php

namespace Tests\Feature;

use App\Services\GroqRateLimitCacheService;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class GroqRateLimitCacheServiceTest extends TestCase
{
    private const GROQ_TRANSCRIPTIONS = 'https://api.groq.com/openai/v1/audio/transcriptions';

    private GroqRateLimitCacheService $service;

    private Carbon $at;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.default_for_transcription' => 'groq']);

        $this->service = new GroqRateLimitCacheService(new Repository(new ArrayStore));
        $this->at = Carbon::parse('2026-12-13 10:00:00');
    }

    private function record(string $url, int $status, array $headers, ?Carbon $at = null): void
    {
        $this->service->record(
            new Request(new Psr7Request('POST', $url)),
            new Response(new Psr7Response($status, $headers)),
            $at ?? $this->at,
        );
    }

    private function budget(int $limit, int $remaining, string $reset = '1m'): array
    {
        return [
            'x-ratelimit-limit-requests' => (string) $limit,
            'x-ratelimit-remaining-requests' => (string) $remaining,
            'x-ratelimit-reset-requests' => $reset,
        ];
    }

    public function test_before_any_call_groq_is_available_with_no_counts(): void
    {
        $this->assertSame([
            'available' => true,
            'percent' => null,
            'remaining' => null,
            'limit' => null,
            'resets_at' => null,
            'blocked_until' => null,
            'checked_at' => null,
        ], $this->service->status($this->at));
    }

    public function test_a_transcription_response_sets_the_daily_budget(): void
    {
        $this->record(self::GROQ_TRANSCRIPTIONS, 200, $this->budget(2000, 1999, '43.2s'));

        $status = $this->service->status($this->at);

        $this->assertTrue($status['available']);
        $this->assertSame(99, $status['percent']);
        $this->assertSame(1999, $status['remaining']);
        $this->assertSame(2000, $status['limit']);
        $this->assertSame('2026-12-13T10:00:43+00:00', $status['resets_at']);
        $this->assertSame('2026-12-13T10:00:00+00:00', $status['checked_at']);
    }

    // OpenAI sends the same header names counted per minute, and Groq's chat
    // endpoint counts its own budget, so neither may overwrite this one.
    public function test_responses_from_other_hosts_and_endpoints_are_ignored(): void
    {
        $this->record('https://api.openai.com/v1/audio/transcriptions', 200, $this->budget(50, 1));
        $this->record('https://api.groq.com/openai/v1/chat/completions', 200, $this->budget(1000, 1));

        $this->assertNull($this->service->status($this->at)['limit']);
    }

    public function test_a_response_without_the_headers_changes_nothing(): void
    {
        $this->record(self::GROQ_TRANSCRIPTIONS, 200, $this->budget(2000, 1500));
        $this->record(self::GROQ_TRANSCRIPTIONS, 200, []);

        $this->assertSame(1500, $this->service->status($this->at)['remaining']);
    }

    public function test_a_429_blocks_until_retry_after_has_passed(): void
    {
        $this->record(self::GROQ_TRANSCRIPTIONS, 429, ['retry-after' => '30'] + $this->budget(2000, 5));

        $blocked = $this->service->status($this->at->copy()->addSeconds(29));
        $this->assertFalse($blocked['available']);
        $this->assertSame('2026-12-13T10:00:30+00:00', $blocked['blocked_until']);

        $after = $this->service->status($this->at->copy()->addSeconds(30));
        $this->assertTrue($after['available']);
        $this->assertNull($after['blocked_until']);
    }

    public function test_a_429_without_counts_keeps_the_counts_already_seen(): void
    {
        $this->record(self::GROQ_TRANSCRIPTIONS, 200, $this->budget(2000, 400));
        $this->record(self::GROQ_TRANSCRIPTIONS, 429, ['retry-after' => '10']);

        $status = $this->service->status($this->at);

        $this->assertFalse($status['available']);
        $this->assertSame(400, $status['remaining']);
        $this->assertSame(20, $status['percent']);
    }

    public function test_no_requests_left_blocks_until_the_reset(): void
    {
        $this->record(self::GROQ_TRANSCRIPTIONS, 200, $this->budget(2000, 0, '2m59.56s'));

        $this->assertFalse($this->service->status($this->at->copy()->addMinutes(2))['available']);
        $this->assertTrue($this->service->status($this->at->copy()->addMinutes(3))['available']);
    }

    public function test_there_is_no_status_when_transcription_is_not_on_groq(): void
    {
        config(['ai.default_for_transcription' => 'whisper']);

        $this->assertNull($this->service->status($this->at));
    }

    public function test_reset_durations_are_read_as_go_durations(): void
    {
        $this->assertEqualsWithDelta(179.56, GroqRateLimitCacheService::durationSeconds('2m59.56s'), 0.0001);
        $this->assertSame(7.66, GroqRateLimitCacheService::durationSeconds('7.66s'));
        $this->assertSame(0.5, GroqRateLimitCacheService::durationSeconds('500ms'));
        $this->assertSame(3723.0, GroqRateLimitCacheService::durationSeconds('1h2m3s'));
        $this->assertSame(0.0, GroqRateLimitCacheService::durationSeconds('soon'));
    }
}
